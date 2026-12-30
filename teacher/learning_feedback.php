<?php
require_once __DIR__.'/../lib/layout.php';
require_once __DIR__.'/../lib/events.php';
require_once __DIR__.'/../lib/school_years.php';
require_once __DIR__.'/../lib/schools.php';
require_once __DIR__.'/../lib/seating_plans.php';
require_once __DIR__.'/../lib/learning_feedback.php';
require_once __DIR__.'/../lib/entry_ui.php';

// Lernrückmeldung erfassen (Issue #4, Schritt 2): eigenes, von der
// Mitarbeitserfassung getrenntes Fenster für formative Rückmeldungen. Es gibt
// hier bewusst kein Bewertungsfeld - nichts davon fließt in Notenvorschläge
// ein. Aufbau nach dem Muster der Kompetenz-Beobachtung
// (teacher/competence_quick.php): Klasse/Fach wählen, Schüler:in im
// Sitzplan oder in der Liste antippen, kurz erfassen, speichern per AJAX.
// Für das Smartphone optimiert: Schnellweg = Lernziel (vorausgewählt) +
// Lernstand + nächster Schritt; weitere Felder sind eingeklappt.

$u=require_role('teacher');
$pdo=db();
$bp=cfg()['base_path'];
$teacherId=(int)$u['id'];

$class_id=(int)($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
$subject_id=(int)($_GET['subject_id'] ?? $_POST['subject_id'] ?? 0);
$lesson_id=(int)($_GET['lesson_id'] ?? $_POST['lesson_id'] ?? 0);
$today=date('Y-m-d');

/** Datum aus der Anfrage: gültiges Datum, nicht in der Zukunft, sonst heute. */
function lf_request_date(string $raw, string $today): string {
  if(!preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) return $today;
  [$y,$m,$d]=array_map('intval', explode('-', $raw));
  if(!checkdate($m,$d,$y)) return $today;
  return $raw > $today ? $today : $raw;
}

/** Stunde der Lehrkraft für Klasse/Fach oder null. */
function lf_load_lesson(PDO $pdo, int $teacherId, int $classId, int $subjectId, int $lessonId): ?array {
  if($lessonId<=0) return null;
  $st=$pdo->prepare("SELECT id, lesson_date, lesson_unit, topic FROM lesson_sessions WHERE id=? AND class_id=? AND subject_id=? AND teacher_id=?");
  $st->execute([$lessonId,$classId,$subjectId,$teacherId]);
  $row=$st->fetch();
  return $row ?: null;
}

/* ---------------------------- AJAX ---------------------------- */
if($_SERVER['REQUEST_METHOD']==='POST'){
  header('Content-Type: application/json; charset=utf-8');
  try{
    if(!csrf_valid()) throw new RuntimeException('Die Seite war zu lange geöffnet. Bitte neu laden.');
    if($class_id<=0 || $subject_id<=0) throw new RuntimeException('Bitte zuerst Klasse und Fach wählen.');
    require_teacher_active_assignment($u,$class_id,$subject_id);
    $classRow=class_context($pdo,$class_id);
    if($classRow && class_is_readonly($classRow)) throw new RuntimeException('Diese Klasse ist im Lesemodus (archiviertes Schuljahr).');

    $action=(string)($_POST['action'] ?? '');
    $input=[
      'goal_title'=>(string)($_POST['goal_title'] ?? ''),
      'success_criterion'=>(string)($_POST['success_criterion'] ?? ''),
      'level'=>(string)($_POST['level'] ?? ''),
      'observed_text'=>(string)($_POST['observed_text'] ?? ''),
      'next_step'=>(string)($_POST['next_step'] ?? ''),
      'comment'=>(string)($_POST['comment'] ?? ''),
    ];
    $touched=[];

    if($action==='save'){
      $feedbackId=(int)($_POST['feedback_id'] ?? 0);
      if($feedbackId>0){
        $row=learning_feedback_find($pdo,$teacherId,$feedbackId);
        if(!$row || (int)$row['class_id']!==$class_id || (int)$row['subject_id']!==$subject_id) throw new RuntimeException('Diese Rückmeldung wurde nicht gefunden.');
        learning_feedback_update($pdo,$teacherId,$feedbackId,$input);
        $touched=[(int)$row['student_id']];
        emit_event('teacher_learning_feedback_updated',['class_id'=>$class_id,'subject_id'=>$subject_id,'feedback_id'=>$feedbackId]);
      } else {
        $studentIds=json_decode((string)($_POST['student_ids'] ?? '[]'),true);
        if(!is_array($studentIds)) $studentIds=[];
        $studentIds=array_values(array_unique(array_filter(array_map('intval',$studentIds),fn($v)=>$v>0)));
        if($studentIds){
          if(!class_has_all_students($pdo,$class_id,$studentIds)) throw new RuntimeException('Mindestens eine Person gehört nicht zu dieser Klasse.');
        }
        $lesson=lf_load_lesson($pdo,$teacherId,$class_id,$subject_id,$lesson_id);
        $date=$lesson ? (string)$lesson['lesson_date'] : lf_request_date((string)($_POST['feedback_date'] ?? ''),$today);
        $pdo->beginTransaction();
        try{
          $ids=learning_feedback_create($pdo,$teacherId,$class_id,$subject_id,$studentIds,$date,$lesson ? (int)$lesson['id'] : null,$input);
          $pdo->commit();
        }catch(Throwable $e){ $pdo->rollBack(); throw $e; }
        $touched=$studentIds;
        emit_event('teacher_learning_feedback_saved',['class_id'=>$class_id,'subject_id'=>$subject_id,'count'=>count($ids),'feedback_date'=>$date]);
      }
    } elseif($action==='delete'){
      $feedbackId=(int)($_POST['feedback_id'] ?? 0);
      $row=learning_feedback_find($pdo,$teacherId,$feedbackId);
      if(!$row || (int)$row['class_id']!==$class_id || (int)$row['subject_id']!==$subject_id) throw new RuntimeException('Diese Rückmeldung wurde nicht gefunden.');
      learning_feedback_delete($pdo,$teacherId,$feedbackId);
      $touched=[(int)$row['student_id']];
      emit_event('teacher_learning_feedback_deleted',['class_id'=>$class_id,'subject_id'=>$subject_id,'feedback_id'=>$feedbackId]);
    } elseif($action==='archive_goal'){
      learning_goal_archive($pdo,$teacherId,(int)($_POST['goal_id'] ?? 0));
    } else {
      throw new RuntimeException('Unbekannte Aktion.');
    }

    $recent=learning_feedback_recent_by_student($pdo,$teacherId,$class_id,$subject_id);
    $students=[];
    foreach($touched as $sid){ $students[(string)$sid]=$recent[$sid] ?? []; }
    echo json_encode([
      'ok'=>true,
      'goals'=>learning_goals_recent($pdo,$teacherId,$class_id,$subject_id),
      'students'=>(object)$students,
    ], JSON_UNESCAPED_UNICODE);
  }catch(InvalidArgumentException $e){
    http_response_code(422);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
  }catch(Throwable $e){
    http_response_code(400);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
  }
  exit;
}

/* --------------------------- Seite ---------------------------- */
// Aufbau identisch mit Mitarbeit und Kompetenz (lib/entry_ui.php).
$choices=entry_class_subject_choices($pdo,$teacherId);

$class=null; $subject=null; $err=''; $lesson=null;
if($class_id>0 && $subject_id>0){
  $st=$pdo->prepare("SELECT * FROM classes WHERE id=?"); $st->execute([$class_id]); $class=$st->fetch();
  $st=$pdo->prepare("SELECT * FROM subjects WHERE id=?"); $st->execute([$subject_id]); $subject=$st->fetch();
  if(!$class || !$subject){
    $err='Klasse/Fach ungültig.'; $class=null; $subject=null; $class_id=0; $subject_id=0;
  } else {
    require_teacher_active_assignment($u,$class_id,$subject_id);
    $lesson=lf_load_lesson($pdo,$teacherId,$class_id,$subject_id,$lesson_id);
    if(!$lesson) $lesson_id=0;
  }
}
$feedbackDate=$lesson ? (string)$lesson['lesson_date'] : lf_request_date((string)($_GET['date'] ?? ''),$today);

$students=[]; $plan=null; $studentsData=[]; $goals=[];
if($class && $subject){
  $students=load_class_students($pdo,$class_id,false);
  $plans=load_teacher_seating_plans($pdo,$teacherId,$class_id,$subject_id);
  $plan=$plans[0] ?? null;
  $recent=learning_feedback_recent_by_student($pdo,$teacherId,$class_id,$subject_id);
  $goals=learning_goals_recent($pdo,$teacherId,$class_id,$subject_id);
  foreach($students as $stu){
    $sid=(int)$stu['id'];
    $studentsData[]=[
      'id'=>$sid,
      'name'=>$stu['last_name'].', '.$stu['first_name'],
      'first'=>(string)$stu['first_name'],
      'recent'=>$recent[$sid] ?? [],
    ];
  }
}
$levelShort=learning_feedback_level_short_choices();
$levelLong=learning_feedback_level_choices();
$hasContext=$class && $subject;
$sub=$lesson
  ? ('Stunde '.date('d.m.', strtotime($lesson['lesson_date'])).($lesson['lesson_unit'] ? ' · UE '.$lesson['lesson_unit'] : '').(!empty($lesson['room']) ? ' · '.$lesson['room'] : ''))
  : ($feedbackDate===$today ? 'Heute, '.date('d.m.Y') : date('d.m.Y', strtotime($feedbackDate)));

render_header('Lernrückmeldung',$u);
?>
<div class="grid"><div class="col-12"><div class="card pn-page pn-mode-feedback">
  <?php echo entry_mode_tabs('feedback', $bp, (int)$class_id, (int)$subject_id, (int)$lesson_id); ?>
  <?php
    $links=[];
    if($hasContext) $links[]=['Alle Lernrückmeldungen',$bp.'/reports.php?'.http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id]).'#formative-feedback'];
    echo entry_context_header([
      'action'=>$bp.'/teacher/learning_feedback.php',
      'class'=>$class,'subject'=>$subject,
      'sub'=>$sub,
      'links'=>$links,
      'choices'=>$choices,
      'date'=>$lesson ? null : $feedbackDate,
      'dateMax'=>$today,
      'guardAttrs'=>teacher_assignment_guard_attrs($u),
    ]);
  ?>
  <?php if($err): ?><div class="flash error"><?php echo h($err); ?></div><?php endif; ?>

  <?php if($hasContext): ?>
  <div class="pn-layout">
    <section class="pn-students" aria-labelledby="pnStudentsTitle">
      <?php echo entry_picker_head((bool)$plan); ?>
      <?php echo entry_done_legend($feedbackDate===$today ? 'heute' : 'an diesem Tag'); ?>

      <div id="studentListView"<?php echo $plan?' style="display:none"':''; ?>>
        <input class="input pn-search" id="studentSearch" placeholder="Name suchen …" aria-label="Schüler:in suchen">
        <div class="pn-student-grid">
          <?php foreach($studentsData as $sd): ?>
            <button type="button" class="pn-student seatBox studentItem" data-student-id="<?php echo (int)$sd['id']; ?>" data-name="<?php echo h(strtolower($sd['name'])); ?>" onclick="lfPick(<?php echo (int)$sd['id']; ?>)">
              <span class="pn-fake-check" aria-hidden="true"></span>
              <span class="student-name-text"><?php echo h($sd['name']); ?></span>
              <span class="pn-seat-count"></span>
            </button>
          <?php endforeach; ?>
        </div>
      </div>

      <div id="studentSeatView"<?php echo $plan?'':' style="display:none"'; ?>>
        <?php if($plan && ($plan['layout_type'] ?? 'grid')==='free'): ?>
          <link rel="stylesheet" href="<?php echo h($bp); ?>/assets/seating.css?v=<?php echo h(_asset_v('assets/seating.css')); ?>">
          <div class="cs-viewwrap" id="lfSeatingView"></div>
          <script src="<?php echo h($bp); ?>/assets/seating_layout.js?v=<?php echo h(_asset_v('assets/seating_layout.js')); ?>"></script>
          <script>
          (function(){
            var d=<?php echo json_encode(seating_plan_client_data($plan), JSON_HEX_TAG|JSON_HEX_AMP); ?>;
            window.CoolSeating.mountView(document.getElementById('lfSeatingView'),{
              layout:d.layout, seats:d.seats,
              students:<?php echo json_encode(seating_plan_client_students($students), JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP); ?>,
              onSeatClick:function(id){ window.lfPick && window.lfPick(id); }
            });
          })();
          </script>
        <?php elseif($plan): ?>
          <?php echo entry_seat_grid($plan,'lfPick'); ?>
        <?php endif; ?>
      </div>

      <div class="pn-student-foot">
        <button type="button" class="pn-chip pn-chip-quiet" onclick="lfClear()">Auswahl leeren</button>
        <span class="pn-foot-links">
          <a href="<?php echo h($bp); ?>/teacher/seating_plan.php?<?php echo h(http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id])); ?>"><?php echo $plan?'Sitzpläne':'Sitzplan anlegen'; ?></a>
        </span>
      </div>
    </section>

    <div class="pn-sheet-backdrop" id="pnBackdrop" hidden></div>
    <form class="pn-entry" id="pnEntry" aria-labelledby="pnEntryTitle" novalidate>
      <div class="pn-entry-head">
        <div class="pn-entry-head-text">
          <div class="pn-kicker" id="pnEntryTitle">Lernrückmeldung · ohne Note</div>
          <div class="pn-selected" id="pnSelected" aria-live="polite">Noch niemand ausgewählt</div>
        </div>
        <button type="button" class="pn-sheet-close" id="pnSheetClose" aria-label="Schließen">&times;</button>
      </div>

      <div class="pn-entry-body">
        <div class="pn-field" id="lfFieldGoal" data-tone="teal">
          <div class="pn-label">Lernziel
            <button type="button" class="linklike small" id="lfGoalEdit" hidden style="margin-left:auto">Liste bearbeiten</button>
          </div>
          <div class="pn-chiprow" id="lfGoalChips"></div>
          <input class="input lf-goal-input" id="lfGoalInput" name="goal_title" maxlength="190" autocomplete="off" placeholder="Neues Lernziel, z. B. Bezugskalkulation durchführen" hidden style="margin-top:6px">
        </div>

        <div class="pn-field" id="lfFieldLevel" data-tone="green">
          <div class="pn-label">Lernstand <span class="pn-optional">keine Note</span></div>
          <div class="pn-impacts" role="radiogroup" aria-label="Lernstand" style="--pn-n:4">
            <?php $li=0; foreach($levelShort as $lv=>$lbl): $li++; ?>
              <button type="button" class="pn-impact lf-level" data-level="<?php echo h($lv); ?>" role="radio" aria-checked="false" title="<?php echo h($levelLong[$lv]); ?>">
                <span class="lf-level-bar" aria-hidden="true"><?php for($b=1;$b<=4;$b++): ?><i class="<?php echo $b<=$li?'on':''; ?>"></i><?php endfor; ?></span>
                <span class="pn-impact-text"><?php echo h($lbl); ?></span>
              </button>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="pn-field" data-tone="slate">
          <label class="pn-label" for="lfNext">Nächster Lernschritt</label>
          <textarea class="input pn-textarea" id="lfNext" name="next_step" rows="2" maxlength="1000" placeholder="z. B. Rabatt vor Skonto abziehen"></textarea>
        </div>

        <details class="pn-details" id="lfMore" data-tone="amber">
          <summary>
            <span class="pn-details-title">Details</span>
            <span class="pn-details-summary">Erfolgskriterium, Beobachtung, Kommentar</span>
          </summary>
          <div class="pn-details-body">
            <div class="pn-dgroup">
              <label class="pn-dlabel" for="lfCriterion">Erfolgskriterium</label>
              <div class="pn-small">Woran erkennst du, dass das Ziel erreicht ist? Wird je Lernziel vorgeschlagen.</div>
              <input class="input" id="lfCriterion" name="success_criterion" maxlength="500" placeholder="z. B. Einstandspreis ohne Hilfe richtig berechnet">
            </div>
            <div class="pn-dgroup">
              <label class="pn-dlabel" for="lfObserved">Beobachteter Lernstand</label>
              <textarea class="input" id="lfObserved" name="observed_text" rows="2" maxlength="2000"></textarea>
            </div>
            <div class="pn-dgroup">
              <label class="pn-dlabel" for="lfComment">Kommentar</label>
              <textarea class="input" id="lfComment" name="comment" rows="2" maxlength="2000"></textarea>
            </div>
          </div>
        </details>

        <div class="lf-recent" id="lfRecent" hidden>
          <div class="pn-label">Zuletzt</div>
          <div id="lfRecentList"></div>
        </div>
      </div>

      <div class="pn-error" id="pnError" role="alert" hidden></div>
      <div class="participation-save-bar pn-savebar">
        <div class="participation-save-actions">
          <button type="submit" class="btn main" id="lfSaveBtn">Speichern</button>
        </div>
      </div>
    </form>

    <div class="pn-mobilebar" id="pnMobileBar" hidden>
      <span class="pn-mobilebar-text" id="pnMobileBarText">0 ausgewählt</span>
      <button type="button" class="btn pn-mobilebar-go" id="pnMobileBarGo">Erfassen</button>
    </div>
  </div>
  <?php endif; ?>
</div></div></div>

<?php if($hasContext): ?>
<script src="<?php echo h($bp); ?>/assets/entry_ui.js?v=<?php echo h(_asset_v('assets/entry_ui.js')); ?>"></script>
<script>
(function(){
  var UI=window.EntryUI;
  var bp=<?php echo json_encode($bp); ?>;
  var ctx={class_id:<?php echo (int)$class_id; ?>, subject_id:<?php echo (int)$subject_id; ?>, lesson_id:<?php echo (int)$lesson_id; ?>, feedback_date:<?php echo json_encode($feedbackDate); ?>};
  var levelLabels=<?php echo json_encode($levelLong, JSON_UNESCAPED_UNICODE); ?>;
  var goals=<?php echo json_encode($goals, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP); ?>;
  var students=<?php echo json_encode($studentsData, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP); ?>;
  var byId={}; students.forEach(function(s){ byId[String(s.id)]=s; });

  var picked=new Set(), editingId=0, goalEditMode=false, newGoalMode=false, level='', dirty=false;
  var $=function(id){ return document.getElementById(id); };
  function esc(t){ var d=document.createElement('div'); d.textContent=t==null?'':String(t); return d.innerHTML; }
  function fmtDate(iso){ var p=String(iso||'').split('-'); return p.length===3 ? (p[2]+'.'+p[1]+'.') : iso; }

  function post(action, extra){
    var fd=new FormData();
    fd.append('action', action);
    fd.append('class_id', ctx.class_id); fd.append('subject_id', ctx.subject_id); fd.append('lesson_id', ctx.lesson_id);
    var t=document.querySelector('meta[name="csrf-token"]'); fd.append('_csrf', t ? t.getAttribute('content') : '');
    Object.keys(extra||{}).forEach(function(k){ fd.append(k, extra[k]); });
    return fetch(bp+'/teacher/learning_feedback.php', {method:'POST', body:fd, credentials:'same-origin'})
      .then(function(r){ return r.json().catch(function(){ return {ok:false,error:'Unerwartete Antwort vom Server. Bitte Seite neu laden.'}; }); })
      .catch(function(){ return {ok:false,error:'Keine Verbindung. Bitte erneut versuchen.'}; });
  }

  /* ---------- Plätze ---------- */
  function renderSeat(id){
    var s=byId[String(id)]; if(!s) return;
    var n=(s.recent||[]).filter(function(r){ return r.date===ctx.feedback_date; }).length;
    var sel=picked.has(String(id));
    document.querySelectorAll('.seatBox[data-student-id="'+id+'"]').forEach(function(el){
      el.classList.toggle('is-selected', sel);
      el.classList.toggle('is-rated', !sel && n>0);
      el.setAttribute('aria-pressed', sel?'true':'false');
      var c=el.querySelector('.pn-seat-count'); if(c) c.textContent = n>0 ? (n===1?'✓ heute':'✓ '+n+'× heute') : '';
    });
    document.querySelectorAll('.cs-seat[data-student-id="'+id+'"]').forEach(function(el){
      el.classList.toggle('cs-on', sel); el.classList.toggle('cs-rated', !sel && n>0);
    });
  }
  function renderAll(){ students.forEach(function(s){ renderSeat(s.id); }); }

  /* ---------- Auswahl ---------- */
  window.lfPick=function(id){
    if(!byId[String(id)]) return;
    var before=Array.from(picked);
    var added=UI.pick(picked, id);
    editingId=0;
    before.concat([String(id)]).forEach(renderSeat);
    onSelection();
    UI.changed(added);
  };
  window.lfClear=function(){ var b=Array.from(picked); picked.clear(); b.forEach(renderSeat); onSelection(); UI.changed('', true); };
  function onSelection(){
    var ids=Array.from(picked);
    $('pnSelected').textContent = ids.length===0 ? 'Noch niemand ausgewählt'
      : (ids.length<=3 ? ids.map(function(i){ return byId[i].name; }).join(' · ') : ids.length+' Personen ausgewählt');
    $('lfSaveBtn').textContent = editingId ? 'Änderung speichern' : (ids.length>1 ? 'Für '+ids.length+' speichern' : 'Speichern');
    if(!dirty) applyDefaults();
    renderRecent();
    if(!$('pnError').hidden) validate(true);
  }

  /* ---------- Lernziele ---------- */
  function goalByTitle(t){ for(var i=0;i<goals.length;i++){ if(goals[i].title===t) return goals[i]; } return null; }
  function renderGoals(){
    var box=$('lfGoalChips'), cur=$('lfGoalInput').value.trim(), matched=false;
    box.innerHTML='';
    goals.forEach(function(g){
      var on=g.title===cur && !newGoalMode; if(on) matched=true;
      var b=document.createElement('button');
      b.type='button'; b.className='pn-chip'+(on?' is-on':''); b.setAttribute('aria-pressed', on?'true':'false');
      b.innerHTML='<span>'+esc(g.title)+'</span>'+(goalEditMode?'<span class="lf-goal-x" aria-label="Aus der Liste entfernen">×</span>':'');
      b.addEventListener('click', function(){
        if(goalEditMode){ archiveGoal(g); return; }
        dirty=true; selectGoal(on ? '' : g.title);
      });
      box.appendChild(b);
    });
    if(!goalEditMode){
      var n=document.createElement('button');
      n.type='button'; n.className='pn-chip pn-chip-more'+((newGoalMode || (cur && !matched))?' is-on':'');
      n.textContent='+ Neues Lernziel';
      n.addEventListener('click', function(){ newGoalMode=true; dirty=true; if(goalByTitle($('lfGoalInput').value)) $('lfGoalInput').value=''; renderGoals(); $('lfGoalInput').focus(); });
      box.appendChild(n);
    }
    $('lfGoalInput').hidden=!(newGoalMode || goals.length===0 || (cur && !matched));
    $('lfGoalEdit').hidden=goals.length===0;
    $('lfGoalEdit').textContent=goalEditMode ? 'Fertig' : 'Liste bearbeiten';
  }
  function selectGoal(title){
    newGoalMode=false;
    $('lfGoalInput').value=title;
    var g=goalByTitle(title);
    if(g && g.success_criterion && !$('lfCriterion').value) $('lfCriterion').value=g.success_criterion;
    renderGoals();
    if(!$('pnError').hidden) validate(true);
  }
  $('lfGoalInput').addEventListener('input', function(){ dirty=true; });
  $('lfGoalEdit').addEventListener('click', function(){ goalEditMode=!goalEditMode; renderGoals(); });
  function archiveGoal(g){
    post('archive_goal',{goal_id:g.id}).then(function(res){
      if(!res.ok){ showError(res.error); return; }
      goals=res.goals||[]; if(!goals.length) goalEditMode=false; renderGoals();
    });
  }

  /* ---------- Lernstand ---------- */
  function setLevel(v){
    level=v||'';
    document.querySelectorAll('.lf-level').forEach(function(b){
      var on=b.getAttribute('data-level')===level;
      b.classList.toggle('is-on', on); b.setAttribute('aria-checked', on?'true':'false');
    });
  }
  document.querySelectorAll('.lf-level').forEach(function(b){
    b.addEventListener('click', function(){ dirty=true; var v=b.getAttribute('data-level'); setLevel(level===v?'':v); if(!$('pnError').hidden) validate(true); });
  });
  ['lfNext','lfCriterion','lfObserved','lfComment'].forEach(function(id){ $(id).addEventListener('input', function(){ dirty=true; if(!$('pnError').hidden) validate(true); }); });

  /* ---------- Formular ---------- */
  function resetForm(){
    ['lfNext','lfCriterion','lfObserved','lfComment','lfGoalInput'].forEach(function(id){ $(id).value=''; });
    setLevel(''); $('pnError').hidden=true; $('lfMore').open=false; goalEditMode=false; newGoalMode=false; editingId=0; dirty=false;
    applyDefaults();
  }
  function applyDefaults(){
    // Lernziel vorauswählen: bei einer Person deren zuletzt bearbeitetes, sonst das zuletzt verwendete.
    var preset=goals.length ? goals[0].title : '';
    if(picked.size===1){
      var own=(byId[Array.from(picked)[0]].recent||[])[0];
      if(own && goalByTitle(own.goal)) preset=own.goal;
    }
    $('lfCriterion').value='';
    selectGoal(preset);
  }
  function showError(msg){ var e=$('pnError'); e.textContent=msg||'Speichern fehlgeschlagen.'; e.hidden=false; }
  function validate(show){
    var missing=[];
    if(!picked.size && !editingId) missing.push('Person');
    if(!$('lfGoalInput').value.trim()) missing.push('Lernziel');
    if(!level && !$('lfNext').value.trim() && !$('lfObserved').value.trim() && !$('lfComment').value.trim()) missing.push('Lernstand oder nächster Schritt');
    if(show){ if(missing.length) showError('Noch offen: '+missing.join(', ')+'.'); else $('pnError').hidden=true; }
    $('lfFieldGoal').classList.toggle('has-error', show && missing.indexOf('Lernziel')!==-1);
    $('lfFieldLevel').classList.toggle('has-error', show && missing.indexOf('Lernstand oder nächster Schritt')!==-1);
    document.querySelector('.pn-students').classList.toggle('has-error', show && missing.indexOf('Person')!==-1);
    return missing;
  }
  function renderRecent(){
    var box=$('lfRecent'), list=$('lfRecentList');
    if(picked.size!==1 || editingId){ box.hidden=true; return; }
    var s=byId[Array.from(picked)[0]], rows=(s && s.recent) || [];
    if(!rows.length){ box.hidden=true; return; }
    list.innerHTML='';
    rows.forEach(function(r){
      var bits=[];
      if(r.level) bits.push('<span class="lf-recent-level">'+esc(levelLabels[r.level]||'')+'</span>');
      if(r.next) bits.push('Nächster Schritt: '+esc(r.next)); else if(r.observed) bits.push(esc(r.observed));
      var div=document.createElement('div'); div.className='lf-recent-item';
      div.innerHTML='<div class="lf-recent-top"><b>'+esc(fmtDate(r.date))+'</b> · '+esc(r.goal)+'</div>'+(bits.length?'<div class="lf-recent-bits">'+bits.join(' · ')+'</div>':'')+
        '<div class="lf-recent-actions"><button type="button" class="linklike" data-edit="'+r.id+'">bearbeiten</button><button type="button" class="linklike lf-del" data-del="'+r.id+'">löschen</button></div>';
      list.appendChild(div);
    });
    box.hidden=false;
  }
  $('lfRecentList').addEventListener('click', function(ev){
    var e=ev.target.closest('[data-edit]'), d=ev.target.closest('[data-del]');
    var s=byId[Array.from(picked)[0]]; if(!s) return;
    if(e){
      var id=parseInt(e.getAttribute('data-edit'),10);
      var r=(s.recent||[]).filter(function(x){ return x.id===id; })[0]; if(!r) return;
      editingId=id; dirty=true;
      selectGoal(r.goal);
      $('lfCriterion').value=r.criterion||''; $('lfNext').value=r.next||''; $('lfObserved').value=r.observed||''; $('lfComment').value=r.comment||'';
      setLevel(r.level); if(r.criterion||r.observed||r.comment) $('lfMore').open=true;
      $('pnSelected').textContent=s.name+' · Rückmeldung vom '+fmtDate(r.date);
      $('lfSaveBtn').textContent='Änderung speichern';
      renderRecent();
    }
    if(d){
      if(!confirm('Diese Lernrückmeldung löschen?')) return;
      post('delete',{feedback_id:d.getAttribute('data-del')}).then(applyResult('Gelöscht.'));
    }
  });

  function applyResult(okMsg){
    return function(res){
      $('lfSaveBtn').disabled=false;
      if(!res.ok){ showError(res.error); return; }
      goals=res.goals||goals;
      Object.keys(res.students||{}).forEach(function(k){ if(byId[k]) byId[k].recent=res.students[k]; });
      var before=Array.from(picked);
      picked.clear(); resetForm();
      before.concat(Object.keys(res.students||{})).forEach(renderSeat);
      onSelection();
      UI.close(false); if(UI.multi) UI.setMulti(false);
      UI.toast(okMsg);
    };
  }
  $('pnEntry').addEventListener('submit', function(ev){
    ev.preventDefault();
    if(validate(true).length){ if(!picked.size){ UI.close(); } return; }
    var data={ goal_title:$('lfGoalInput').value.trim(), success_criterion:$('lfCriterion').value, level:level,
      observed_text:$('lfObserved').value, next_step:$('lfNext').value, comment:$('lfComment').value, feedback_date:ctx.feedback_date };
    var msg;
    if(editingId){ data.feedback_id=editingId; msg='Änderung gespeichert.'; }
    else { var ids=Array.from(picked); data.student_ids=JSON.stringify(ids.map(Number)); msg=ids.length===1 ? 'Gespeichert für '+byId[ids[0]].first+'.' : 'Gespeichert für '+ids.length+' Personen.'; }
    $('lfSaveBtn').disabled=true;
    post('save', data).then(applyResult(msg));
  });

  var search=$('studentSearch');
  if(search) search.addEventListener('input', function(){
    var q=search.value.toLowerCase().trim();
    document.querySelectorAll('#studentListView .studentItem').forEach(function(el){ el.style.display=(!q || (el.getAttribute('data-name')||'').indexOf(q)!==-1)?'':'none'; });
  });

  UI.init({ count: function(){ return picked.size; }, names: function(){ return Array.from(picked).map(function(i){ var s=byId[i]; return s ? String(s.name).split(',').reverse().join(' ').trim() : ''; }); }, clear: function(){ lfClear(); }, only: function(id){ var b=Array.from(picked); picked.clear(); picked.add(String(id)); editingId=0; b.concat([String(id)]).forEach(renderSeat); onSelection(); }, onView: renderAll });
  resetForm(); renderAll(); onSelection();
})();
</script>
<?php endif; ?>

<?php render_footer(); ?>
