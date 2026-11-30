<?php
require_once __DIR__.'/../lib/layout.php';
require_once __DIR__.'/../lib/assessment_summaries.php';
require_once __DIR__.'/../lib/school_years.php';
require_once __DIR__.'/../lib/schools.php';
$u=require_role('teacher'); $pdo=db(); $bp=cfg()['base_path'];

$teacherId=(int)$u['id'];
$assignedSchoolIds=teacher_school_ids($pdo,$teacherId);
if(!$assignedSchoolIds){
  // Safe fallback for legacy installations before teacher_schools was populated.
  $st=$pdo->prepare("SELECT DISTINCT sf.school_id
                     FROM teacher_assignments ta
                     JOIN classes c ON c.id=ta.class_id
                     JOIN school_forms sf ON sf.id=c.school_form_id
                     WHERE ta.teacher_id=? AND sf.school_id IS NOT NULL
                     ORDER BY sf.school_id");
  $st->execute([$teacherId]);
  $assignedSchoolIds=array_map('intval',array_column($st->fetchAll(),'school_id'));
}

$teacherSchools=[];
if($assignedSchoolIds){
  $in=implode(',',array_fill(0,count($assignedSchoolIds),'?'));
  $st=$pdo->prepare("SELECT id,name FROM schools WHERE active=1 AND id IN ($in) ORDER BY name");
  $st->execute($assignedSchoolIds);
  $teacherSchools=$st->fetchAll();
}

$allowedSchoolIds=array_map('intval',array_column($teacherSchools,'id'));
$requestedSchoolId=(int)($_GET['school_id'] ?? 0);
$storedSchoolId=(int)($_SESSION['teacher_school_context_id'] ?? 0);
if($requestedSchoolId>0 && in_array($requestedSchoolId,$allowedSchoolIds,true)){
  // A direct choice in the dashboard deliberately changes the working context.
  $selectedSchoolId=$requestedSchoolId;
} elseif(in_array($storedSchoolId,$allowedSchoolIds,true)){
  // Navigation back to the dashboard must keep the teacher's last choice.
  $selectedSchoolId=$storedSchoolId;
} else {
  $selectedSchoolId=count($teacherSchools) ? (int)$teacherSchools[0]['id'] : 0;
}
$selectedSchoolName='';
foreach($teacherSchools as $school){
  if((int)$school['id']===$selectedSchoolId){
    $selectedSchoolName=(string)$school['name'];
    break;
  }
}

// The selected school is a personal, temporary working context for the header
// and subsequent teacher pages. It is always validated again before display.
if($selectedSchoolId>0){
  $_SESSION['teacher_school_context_id']=$selectedSchoolId;
} else {
  unset($_SESSION['teacher_school_context_id']);
}

$currentSchoolYearId=school_year_current_id($pdo,$selectedSchoolId);
$classes=load_teacher_classes($pdo,$teacherId,$currentSchoolYearId,false,false,false,$selectedSchoolId);

$subjectSql="SELECT DISTINCT s.id,s.code,s.name
             FROM teacher_assignments ta
             JOIN classes c ON c.id=ta.class_id
             JOIN school_forms sf ON sf.id=c.school_form_id
             JOIN subjects s ON s.id=ta.subject_id
             WHERE ta.teacher_id=? AND ta.status='active' AND c.school_period_set_id=? AND c.is_archived=0 AND c.is_departed=0";
$subjectParams=[$teacherId,$currentSchoolYearId];
if($selectedSchoolId>0){ $subjectSql.=" AND sf.school_id=?"; $subjectParams[]=$selectedSchoolId; }
$subjectSql.=" ORDER BY s.code";
$st=$pdo->prepare($subjectSql);
$st->execute($subjectParams);
$subjects=$st->fetchAll();

// Class+Subject combinations for quick-entry buttons
$st=$pdo->prepare("SELECT c.id AS class_id,c.name AS class_name,s.id AS subject_id,s.code AS subject_code,s.name AS subject_name
  FROM teacher_assignments ta
  JOIN classes c ON c.id=ta.class_id
  JOIN school_forms sf ON sf.id=c.school_form_id
  JOIN subjects s ON s.id=ta.subject_id
  WHERE ta.teacher_id=? AND ta.status='active' AND c.school_period_set_id=? AND c.is_archived=0 AND c.is_departed=0".
  ($selectedSchoolId>0 ? " AND sf.school_id=?" : '')."
  ORDER BY c.name,s.code");
$comboParams=[$teacherId,$currentSchoolYearId];
if($selectedSchoolId>0) $comboParams[]=$selectedSchoolId;
$st->execute($comboParams);
$combos=$st->fetchAll();
$comboCount=count($combos);
$written_type_options = written_assessment_types();

$prefMode=(string)($u['pref_quick_entry_ui'] ?? '');
if(in_array($prefMode,['buttons','dropdown','timetable'],true)) $quickMode=$prefMode;
else $quickMode = ($comboCount<=12 ? 'buttons' : 'dropdown');

// Weekly timetable quick-entry mode: Monday-Friday of the selected week,
// built from the teacher's own lesson_sessions (manually created or
// WebUntis-imported), restricted to combos still actively assigned (same
// scope as $combos above). $qweek is a small signed offset in weeks from
// the current week, carried via a GET param so the prev/next arrows just
// reload this page.
$qweek=(int)($_GET['qweek'] ?? 0);
if($qweek < -26 || $qweek > 26) $qweek=0;
$weekDays=[];
$weekLessonsByDate=[];
if($quickMode==='timetable'){
  $todayDow=(int)(new DateTimeImmutable('today'))->format('N'); // 1=Mo..7=So
  $monday=(new DateTimeImmutable('today'))->modify('-'.($todayDow-1).' days')->modify(($qweek*7).' days');
  for($i=0;$i<5;$i++) $weekDays[]=$monday->modify("+$i days");
  $weekStart=$weekDays[0]->format('Y-m-d');
  $weekEnd=$weekDays[4]->format('Y-m-d');

  $comboKeys=[];
  foreach($combos as $cs) $comboKeys[$cs['class_id'].':'.$cs['subject_id']]=true;

  if($comboKeys){
    $st=$pdo->prepare("SELECT ls.id, ls.class_id, ls.subject_id, ls.lesson_date, ls.lesson_unit, ls.start_time, ls.room,
                               c.name AS class_name, s.code AS subject_code
                        FROM lesson_sessions ls
                        JOIN classes c ON c.id=ls.class_id
                        JOIN subjects s ON s.id=ls.subject_id
                        WHERE ls.teacher_id=? AND ls.lesson_date BETWEEN ? AND ?
                        ORDER BY ls.lesson_date, (ls.start_time IS NULL), ls.start_time, ls.lesson_unit");
    $st->execute([$teacherId,$weekStart,$weekEnd]);
    foreach($st->fetchAll() as $row){
      if(!isset($comboKeys[$row['class_id'].':'.$row['subject_id']])) continue;
      $weekLessonsByDate[$row['lesson_date']][]=$row;
    }
  }
}

/**
 * Anzahl der UE, die ein lesson_sessions.lesson_unit-Wert abdeckt - z. B.
 * "3" -> 1, "3,4" -> 2 (Doppelstunde, siehe lib/lesson_unit_times.php).
 * Nur ein sauberes, rein numerisches Komma-Format wird gezählt; alles
 * andere (leer, Freitext) liefert null, damit nichts Falsches angezeigt wird.
 */
function teacher_timetable_ue_count(?string $lessonUnit): ?int {
  $v=trim((string)$lessonUnit);
  if($v==='' || !preg_match('/^\d+(,\d+)*$/',$v)) return null;
  return count(explode(',',$v));
}

// Begrüßung und Datum für den Kopf
$dbHour=(int)date('G');
$dbGreeting=$dbHour<11 ? 'Guten Morgen' : ($dbHour<17 ? 'Guten Tag' : 'Guten Abend');
$dbFirstName=trim((string)($u['first_name'] ?? ''));
$dbWeekdays=['Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'];
$dbMonths=['Jänner','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
$dbToday=new DateTimeImmutable('today');
$dbDateLabel=$dbWeekdays[(int)$dbToday->format('N')-1].', '.$dbToday->format('j').'. '.$dbMonths[(int)$dbToday->format('n')-1].' '.$dbToday->format('Y');
$dbAccountHref=$bp.'/account.php#account-pref-quick-entry-ui';

// Klasse+Fach als eine Auswahl für mündliche/schriftliche Leistungen:
// nur gültige Kombinationen, ein Feld statt zwei.
$dbFirstCombo=$combos[0] ?? null;
function dashboard_combo_select(array $combos, string $id): string {
  $html='<select class="input db-combo-select" id="'.h($id).'" data-combo-select required>';
  foreach($combos as $cs){
    $html.='<option value="'.(int)$cs['class_id'].':'.(int)$cs['subject_id'].'">'.h($cs['class_name'].' · '.$cs['subject_code'].' – '.$cs['subject_name']).'</option>';
  }
  return $html.'</select>';
}

render_header('Dashboard',$u);
?>
<div class="db-page">
  <header class="db-hero">
    <div class="db-hero-text">
      <div class="db-date"><?php echo h($dbDateLabel); ?></div>
      <h1><?php echo h($dbGreeting.($dbFirstName!=='' ? ', '.$dbFirstName : '')); ?></h1>
    </div>
    <?php if(count($teacherSchools)>1): ?>
      <form method="get" class="db-school" data-school-selection>
        <label class="db-school-label" for="dashboard-school-id">Schule</label>
        <select class="input school-select" id="dashboard-school-id" name="school_id" onchange="this.form.submit()" title="Klassen, Fächer und Stundenplan dieses Dashboards gelten für die gewählte Schule.">
          <?php foreach($teacherSchools as $school): ?>
            <option value="<?php echo (int)$school['id']; ?>" data-school-tone="<?php echo h(school_tone_class((int)$school['id'])); ?>" <?php echo $selectedSchoolId===(int)$school['id']?'selected':''; ?>><?php echo h($school['name']); ?></option>
          <?php endforeach; ?>
        </select>
      </form>
    <?php endif; /* Bei nur einer Schule steht sie bereits in der Kopfzeile. */ ?>
  </header>

  <?php if(!$combos): ?>
    <div class="flash error">Keine Zuordnungen gefunden. Bitte im Admin unter „Lehrerzuordnung“ Klasse/Fach zuweisen.</div>
  <?php endif; ?>

  <section class="card db-main" aria-labelledby="dbMainTitle">
    <div class="db-main-head">
      <div>
        <h2 id="dbMainTitle">Mitarbeit erfassen</h2>
        <p class="db-sub"><?php
          if($quickMode==='timetable') echo 'Stunde antippen – Lernrückmeldung und Kompetenz erreichst du dort über die Reiter.';
          elseif($quickMode==='buttons') echo 'Klasse und Fach antippen.';
          else echo 'Klasse und Fach wählen.';
        ?></p>
      </div>
      <?php if($quickMode==='timetable' && $combos):
        $ttQs=[]; if($selectedSchoolId>0) $ttQs['school_id']=$selectedSchoolId;
        $ttPrevQs=$ttQs; $ttPrevQs['qweek']=$qweek-1;
        $ttNextQs=$ttQs; $ttNextQs['qweek']=$qweek+1;
        $ttTodayQs=$ttQs; $ttTodayQs['qweek']=0;
      ?>
        <nav class="db-week" aria-label="Woche wählen">
          <a class="db-week-btn" href="?<?php echo h(http_build_query($ttPrevQs)); ?>#dashboard-timetable" aria-label="Vorherige Woche">&#8249;</a>
          <span class="db-week-range"><?php echo h($weekDays[0]->format('d.m.').' – '.$weekDays[4]->format('d.m.Y')); ?></span>
          <a class="db-week-btn" href="?<?php echo h(http_build_query($ttNextQs)); ?>#dashboard-timetable" aria-label="Nächste Woche">&#8250;</a>
          <?php if($qweek!==0): ?><a class="db-week-today" href="?<?php echo h(http_build_query($ttTodayQs)); ?>#dashboard-timetable">Heute</a><?php endif; ?>
        </nav>
      <?php endif; ?>
    </div>

    <?php if($combos && $quickMode==='timetable'):
      $ttWeekdayLabels=['Mo','Di','Mi','Do','Fr'];
      $ttToday=$dbToday->format('Y-m-d');
      // Auf dem Smartphone zeigt der Plan einen Tag: heute, sonst den ersten Tag mit Stunden.
      $ttActive=0; $ttFound=false;
      foreach($weekDays as $wi=>$day){ if($day->format('Y-m-d')===$ttToday){ $ttActive=$wi; $ttFound=true; } }
      if(!$ttFound){ foreach($weekDays as $wi=>$day){ if(!empty($weekLessonsByDate[$day->format('Y-m-d')])){ $ttActive=$wi; break; } } }
    ?>
      <div class="db-daytabs" role="tablist" aria-label="Wochentag" hidden>
        <?php foreach($weekDays as $wi=>$day): $n=count($weekLessonsByDate[$day->format('Y-m-d')] ?? []); ?>
          <button type="button" class="db-daytab<?php echo $day->format('Y-m-d')===$ttToday?' is-today':''; ?>" role="tab" data-day="<?php echo (int)$wi; ?>" aria-selected="<?php echo $wi===$ttActive?'true':'false'; ?>">
            <span class="db-daytab-name"><?php echo h($ttWeekdayLabels[$wi]); ?></span>
            <span class="db-daytab-date"><?php echo h($day->format('d.')); ?></span>
            <span class="db-daytab-dots" aria-label="<?php echo (int)$n; ?> Stunden"><?php echo str_repeat('<i></i>', min($n,4)); ?></span>
          </button>
        <?php endforeach; ?>
      </div>
      <div class="timetable-week" id="dashboard-timetable" data-active-day="<?php echo (int)$ttActive; ?>">
        <?php foreach($weekDays as $wi => $day):
          $dateKey=$day->format('Y-m-d');
          $dayLessons=$weekLessonsByDate[$dateKey] ?? [];
        ?>
          <div class="timetable-day<?php echo ($dateKey===$ttToday)?' is-today':''; ?>" data-day="<?php echo (int)$wi; ?>">
            <div class="timetable-day-head"><span><?php echo h($ttWeekdayLabels[$wi]); ?><?php if($dateKey===$ttToday): ?> <em class="db-today-tag">heute</em><?php endif; ?></span><span class="timetable-day-date"><?php echo h($day->format('d.m.')); ?></span></div>
            <?php if(!$dayLessons): ?>
              <div class="timetable-empty small muted">keine Stunden</div>
            <?php else: foreach($dayLessons as $ls):
              $ttLabel=trim($ls['class_name'].' '.$ls['subject_code']);
              $ttTime=!empty($ls['start_time']) ? substr((string)$ls['start_time'],0,5) : (!empty($ls['lesson_unit']) ? 'UE '.$ls['lesson_unit'] : '');
              $ttUeCount=teacher_timetable_ue_count($ls['lesson_unit'] ?? null);
            ?>
              <a class="timetable-lesson" href="<?php echo h($bp); ?>/teacher/participation_new.php?class_id=<?php echo (int)$ls['class_id']; ?>&subject_id=<?php echo (int)$ls['subject_id']; ?>&lesson_id=<?php echo (int)$ls['id']; ?>">
                <?php if($ttTime!==''): ?><span class="timetable-lesson-time"><?php echo h($ttTime); ?><?php if($ttUeCount!==null): ?><span class="timetable-lesson-ue"><?php echo (int)$ttUeCount; ?> UE</span><?php endif; ?></span><?php endif; ?>
                <span class="timetable-lesson-label"><?php echo h($ttLabel); ?></span>
                <?php if(!empty($ls['room'])): ?><span class="timetable-lesson-room"><?php echo h((string)$ls['room']); ?></span><?php endif; ?>
              </a>
            <?php endforeach; endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php elseif($combos && $quickMode==='buttons'): ?>
      <div class="quick-combos">
        <?php foreach($combos as $cs):
          $label = trim($cs['class_name'].' '.$cs['subject_code']);
          $title = trim($cs['subject_code'].' – '.$cs['subject_name']);
        ?>
          <a class="btn secondary quick-combo" title="<?php echo h($title); ?>" href="<?php echo h($bp); ?>/teacher/participation_new.php?class_id=<?php echo (int)$cs['class_id']; ?>&subject_id=<?php echo (int)$cs['subject_id']; ?>"><?php echo h($label); ?></a>
        <?php endforeach; ?>
      </div>
    <?php elseif($combos): ?>
      <form class="db-inline-form" method="get" action="<?php echo h($bp); ?>/teacher/participation_new.php" data-combo-form <?php echo teacher_assignment_guard_attrs($u); ?>>
        <input type="hidden" name="class_id" value="<?php echo (int)($dbFirstCombo['class_id'] ?? 0); ?>">
        <input type="hidden" name="subject_id" value="<?php echo (int)($dbFirstCombo['subject_id'] ?? 0); ?>">
        <label class="db-field"><span>Klasse · Fach</span><?php echo dashboard_combo_select($combos,'dbParticipationCombo'); ?></label>
        <button class="btn">Mitarbeit erfassen</button>
      </form>
    <?php endif; ?>

    <div class="db-main-foot">
      <a class="db-link" href="<?php echo h($bp); ?>/teacher/lesson.php"><span aria-hidden="true">＋</span> Stunde anlegen</a>
      <a class="db-link" href="<?php echo h($bp); ?>/teacher/participation_list.php">Einträge bearbeiten</a>
      <a class="db-link db-link-quiet" href="<?php echo h($dbAccountHref); ?>">Ansicht: <?php echo $quickMode==='timetable'?'Stundenplan':($quickMode==='buttons'?'Schaltflächen':'Auswahlliste'); ?></a>
    </div>
  </section>

  <section class="db-group" aria-labelledby="dbFormativeTitle">
    <h2 class="db-group-title" id="dbFormativeTitle">Beobachten ohne Note</h2>
    <div class="db-tiles">
      <a class="db-tile db-tile-feedback" href="<?php echo h($bp); ?>/teacher/learning_feedback.php">
        <span class="db-tile-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 5h16v10H9l-5 4z"/><path d="M8 9h8M8 12h5"/></svg></span>
        <span class="db-tile-text"><b>Lernrückmeldung <em class="db-new">neu</em></b><span>Lernstand zu einem Lernziel festhalten</span></span>
        <span class="db-tile-arrow" aria-hidden="true">&#8250;</span>
      </a>
      <a class="db-tile db-tile-competence" href="<?php echo h($bp); ?>/teacher/competence_quick.php">
        <span class="db-tile-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="8"/><path d="M8.5 12.5l2.3 2.3 4.7-5"/></svg></span>
        <span class="db-tile-text"><b>Kompetenz-Beobachtung</b><span>Methoden-, Sozial- und Selbstkompetenz antippen</span></span>
        <span class="db-tile-arrow" aria-hidden="true">&#8250;</span>
      </a>
    </div>
  </section>

  <?php if($combos): ?>
  <section class="db-group" aria-labelledby="dbAssessTitle">
    <h2 class="db-group-title" id="dbAssessTitle">Besondere Leistungsfeststellung</h2>
    <div class="db-assess">
      <div class="card db-assess-card db-assess-oral">
        <div class="db-assess-head">
          <h3>Mündlich</h3>
          <a class="db-link" href="<?php echo h($bp); ?>/teacher/orals.php">Alle anzeigen &#8250;</a>
        </div>
        <p class="db-sub">Prüfung oder Übung, getrennt von der laufenden Mitarbeit.</p>
        <form class="db-assess-form" method="get" action="<?php echo h($bp); ?>/teacher/oral_new.php" data-combo-form <?php echo teacher_assignment_guard_attrs($u); ?>>
          <input type="hidden" name="class_id" value="<?php echo (int)($dbFirstCombo['class_id'] ?? 0); ?>">
          <input type="hidden" name="subject_id" value="<?php echo (int)($dbFirstCombo['subject_id'] ?? 0); ?>">
          <label class="db-field db-field-wide"><span>Klasse · Fach</span><?php echo dashboard_combo_select($combos,'dbOralCombo'); ?></label>
          <label class="db-field"><span>Art</span>
            <select class="input" name="oral_type" required>
              <option value="ORAL_EXAM">mündliche Prüfung</option>
              <option value="ORAL_EXERCISE">mündliche Übung</option>
            </select>
          </label>
          <button class="btn">Anlegen</button>
        </form>
      </div>
      <div class="card db-assess-card db-assess-written">
        <div class="db-assess-head">
          <h3>Schriftlich</h3>
          <a class="db-link" href="<?php echo h($bp); ?>/teacher/exams.php">Alle anzeigen &#8250;</a>
        </div>
        <p class="db-sub">Schularbeit, Test, Diktat oder andere schriftliche Leistung.</p>
        <form class="db-assess-form" method="get" action="<?php echo h($bp); ?>/teacher/exam_new.php" data-combo-form <?php echo teacher_assignment_guard_attrs($u); ?>>
          <input type="hidden" name="class_id" value="<?php echo (int)($dbFirstCombo['class_id'] ?? 0); ?>">
          <input type="hidden" name="subject_id" value="<?php echo (int)($dbFirstCombo['subject_id'] ?? 0); ?>">
          <label class="db-field db-field-wide"><span>Klasse · Fach</span><?php echo dashboard_combo_select($combos,'dbWrittenCombo'); ?></label>
          <label class="db-field"><span>Art</span>
            <select class="input" name="exam_type" required>
              <?php foreach($written_type_options as $typeValue => $typeLabel): ?>
                <option value="<?php echo h($typeValue); ?>"><?php echo h($typeLabel); ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button class="btn">Anlegen</button>
        </form>
      </div>
    </div>
  </section>
  <?php endif; ?>
</div>

<script>
(function(){
  // Klasse·Fach-Auswahl in die beiden Formularfelder übertragen.
  document.querySelectorAll('form[data-combo-form]').forEach(function(form){
    var sel=form.querySelector('[data-combo-select]'); if(!sel) return;
    function sync(){ var v=(sel.value||'').split(':'); form.elements.class_id.value=v[0]||''; form.elements.subject_id.value=v[1]||''; }
    sel.addEventListener('change', sync); form.addEventListener('submit', sync); sync();
  });
  // Stundenplan: auf dem Smartphone einen Tag mit Reitern zeigen.
  var week=document.getElementById('dashboard-timetable');
  var tabs=document.querySelector('.db-daytabs');
  if(week && tabs){
    tabs.hidden=false; week.classList.add('db-has-tabs');
    function show(i){
      week.setAttribute('data-active-day', i);
      week.querySelectorAll('.timetable-day').forEach(function(d){ d.classList.toggle('is-active', d.getAttribute('data-day')===String(i)); });
      tabs.querySelectorAll('.db-daytab').forEach(function(t){ t.setAttribute('aria-selected', t.getAttribute('data-day')===String(i) ? 'true':'false'); });
    }
    tabs.addEventListener('click', function(e){ var t=e.target.closest('.db-daytab'); if(t) show(t.getAttribute('data-day')); });
    show(week.getAttribute('data-active-day')||'0');
  }
})();
</script>
<?php render_footer(); ?>
