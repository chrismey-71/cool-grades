<?php
require_once __DIR__.'/../lib/layout.php';
require_once __DIR__.'/../lib/events.php';
require_once __DIR__.'/../lib/school_years.php';
require_once __DIR__.'/../lib/schools.php';
require_once __DIR__.'/../lib/lesson_unit_times.php';

$u=require_role('teacher');
$pdo=db();
$bp=cfg()['base_path'];

$class_id=(int)($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
$subject_id=(int)($_GET['subject_id'] ?? $_POST['subject_id'] ?? 0);
$lesson_id=(int)($_GET['lesson_id'] ?? 0);
$sort_default=(string)($u['pref_lesson_sort_default'] ?? 'date_asc');
$sort=(string)($_GET['sort'] ?? $_POST['sort'] ?? $sort_default);

$sort_options = [
  'date_desc' => ['label'=>'Datum neu zuerst', 'sql'=>"ls.lesson_date DESC, CAST(COALESCE(NULLIF(ls.lesson_unit,''),'0') AS UNSIGNED) DESC, ls.id DESC"],
  'date_asc' => ['label'=>'Datum alt zuerst', 'sql'=>"ls.lesson_date ASC, CAST(COALESCE(NULLIF(ls.lesson_unit,''),'0') AS UNSIGNED) ASC, ls.id ASC"],
  'unit_asc' => ['label'=>'UE aufsteigend', 'sql'=>"CAST(COALESCE(NULLIF(ls.lesson_unit,''),'0') AS UNSIGNED) ASC, ls.lesson_date DESC, ls.id DESC"],
  'unit_desc' => ['label'=>'UE absteigend', 'sql'=>"CAST(COALESCE(NULLIF(ls.lesson_unit,''),'0') AS UNSIGNED) DESC, ls.lesson_date DESC, ls.id DESC"],
  'topic_asc' => ['label'=>'Thema A-Z', 'sql'=>"COALESCE(ls.topic,'') ASC, ls.lesson_date DESC, ls.id DESC"],
];
if(!isset($sort_options[$sort])) $sort=$sort_default;
if(!isset($sort_options[$sort])) $sort='date_asc';

// Save the current sort as this teacher's personal default (GET request from
// the "Sortierung" form, not a full page action - just persist and redirect
// back without the flag so reloading/bookmarking behaves normally).
if($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['save_sort_default'] ?? '')==='1' && isset($sort_options[$sort])){
  $pdo->prepare("UPDATE users SET pref_lesson_sort_default=? WHERE id=?")->execute([$sort,(int)$u['id']]);
  $u['pref_lesson_sort_default']=$sort;
  $redirect_params=$_GET;
  unset($redirect_params['save_sort_default']);
  header('Location: '.$bp.'/teacher/lesson.php?'.http_build_query($redirect_params));
  exit;
}

// Assignable classes/subjects
$selectedSchoolId=teacher_school_context_id($pdo,(int)$u['id']);
$currentSchoolYearId=school_year_current_id($pdo,$selectedSchoolId);
$classes=load_teacher_classes($pdo,(int)$u['id'],$currentSchoolYearId,false,false,false,$selectedSchoolId);

$subjectSql="SELECT DISTINCT s.id,s.code,s.name
             FROM teacher_assignments ta
             JOIN classes c ON c.id=ta.class_id
             JOIN school_forms sf ON sf.id=c.school_form_id
             JOIN subjects s ON s.id=ta.subject_id
             WHERE ta.teacher_id=? AND ta.status='active' AND c.school_period_set_id=?";
$subjectParams=[(int)$u['id'],$currentSchoolYearId];
if($selectedSchoolId>0){ $subjectSql.=" AND sf.school_id=?"; $subjectParams[]=$selectedSchoolId; }
$subjectSql.=" ORDER BY s.code";
$st=$pdo->prepare($subjectSql);
$st->execute($subjectParams);
$subjects=$st->fetchAll();

// "Bestehende Stunden anzeigen und bearbeiten" can additionally look at a
// previous (now archived) school year - e.g. to look up last year's
// Stundenthemen for a class that has since been promoted to a new
// database row/id (see admin/school_year_transition.php). $classes above
// stays limited to the current year (and excludes archived classes) since
// that's the "Stunde anlegen" form's list, and you can't create new
// lessons for a past year; $browseClasses is scoped to the selected
// "Zeitraum" and includes archived/departed classes.
$schoolYears=load_school_years($pdo,true,$selectedSchoolId,true);
$period=(string)($_GET['period'] ?? 'current');
$browseSchoolYearId=$currentSchoolYearId;
if($period!=='current' && ctype_digit($period)){
  $candidateYearId=(int)$period;
  foreach($schoolYears as $sy){ if((int)$sy['id']===$candidateYearId){ $browseSchoolYearId=$candidateYearId; break; } }
}
$browseClasses=load_teacher_classes($pdo,(int)$u['id'],$browseSchoolYearId,true,true,true,$selectedSchoolId);

$browseSubjectSql="SELECT DISTINCT s.id,s.code,s.name
             FROM teacher_assignments ta
             JOIN classes c ON c.id=ta.class_id
             JOIN school_forms sf ON sf.id=c.school_form_id
             JOIN subjects s ON s.id=ta.subject_id
             WHERE ta.teacher_id=? AND c.school_period_set_id=?";
$browseSubjectParams=[(int)$u['id'],$browseSchoolYearId];
if($selectedSchoolId>0){ $browseSubjectSql.=" AND sf.school_id=?"; $browseSubjectParams[]=$selectedSchoolId; }
$browseSubjectSql.=" ORDER BY s.code";
$st=$pdo->prepare($browseSubjectSql);
$st->execute($browseSubjectParams);
$browseSubjects=$st->fetchAll();

// Parse slot map for quick navigation (format: "UE:ID,UE:ID")
$slot_map_str=(string)($_GET['slot_map'] ?? '');
$slot_links=[];
if($slot_map_str!==''){
  foreach(explode(',',$slot_map_str) as $pair){
    if(preg_match('/^(\d{1,2}):(\d+)$/',trim($pair),$m)){
      $slot_links[(int)$m[1]]=(int)$m[2];
    }
  }
  if($slot_links) ksort($slot_links);
}

$msg=(string)($_GET['msg'] ?? '');
$err=(string)($_GET['err'] ?? '');
$bulk_msg=(string)($_GET['bulk_msg'] ?? '');

if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf();
  $action=(string)($_POST['action'] ?? '');

  if($action==='update_lesson'){
    $lesson_id=(int)($_POST['lesson_id'] ?? 0);
    $sort=(string)($_POST['sort'] ?? $sort);
    if(!isset($sort_options[$sort])) $sort='date_desc';

    if(!$lesson_id){
      $err='Stunde nicht gefunden.';
    } else {
      $st=$pdo->prepare("SELECT ls.*, c.name AS class_name, s.code AS subject_code, s.name AS subject_name
                         FROM lesson_sessions ls
                         JOIN classes c ON c.id=ls.class_id
                         JOIN subjects s ON s.id=ls.subject_id
                         WHERE ls.id=?");
      $st->execute([$lesson_id]);
      $ls_edit=$st->fetch();

      if(!$ls_edit){
        $err='Stunde nicht gefunden.';
      } else {
        $class_id=(int)$ls_edit['class_id'];
        $subject_id=(int)$ls_edit['subject_id'];
        require_teacher_active_assignment($u,$class_id,$subject_id);
        require_class_writable($pdo,$class_id);

        $date=(string)($_POST['lesson_date'] ?? '');
        $lesson_unit=trim((string)($_POST['lesson_unit'] ?? ''));
        $topic=trim((string)($_POST['topic'] ?? ''));
        // A row with a WebUntis clock time (start_time) documents itself via
        // that time; UE is a convenience label there, not required. A purely
        // manual row (no start_time) has nothing else to identify it by, so
        // UE stays required for those.
        $has_time=!empty($ls_edit['start_time']);
        $ue_invalid=false;
        if($lesson_unit!==''){
          if(!preg_match('/^\d{1,2}(,\d{1,2})*$/',$lesson_unit)){
            $ue_invalid=true;
          } else {
            foreach(explode(',',$lesson_unit) as $n){
              if((int)$n<1 || (int)$n>12){ $ue_invalid=true; break; }
            }
          }
        }

        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)){
          $err='Bitte ein gültiges Datum wählen.';
        } elseif($lesson_unit==='' && !$has_time){
          $err='Bitte eine Unterrichtsstunde/UE angeben.';
        } elseif($ue_invalid){
          $err='UE bitte als Zahl (z.B. 3) oder Liste (z.B. 1,2) angeben, jeweils zwischen 1 und 12.';
        } else {
          try{
            $st=$pdo->prepare("UPDATE lesson_sessions
                               SET lesson_date=?, lesson_unit=?, topic=?
                               WHERE id=?");
            $st->execute([$date,$lesson_unit!==''?$lesson_unit:null,$topic!==''?$topic:null,$lesson_id]);

            emit_event('lesson_updated',[
              'lesson_id'=>$lesson_id,
              'class_id'=>$class_id,
              'subject_id'=>$subject_id,
              'lesson_date'=>$date,
              'lesson_unit'=>$lesson_unit,
              'topic'=>$topic!=='' ? $topic : null,
            ]);

            header('Location: '.$bp.'/teacher/lesson.php?'.http_build_query([
              'class_id'=>$class_id,
              'subject_id'=>$subject_id,
              'lesson_id'=>$lesson_id,
              'sort'=>$sort,
              'msg'=>'updated',
            ]).'#lesson-'.$lesson_id);
            exit;
          }catch(PDOException $e){
            $err='Speichern nicht möglich: Für dieses Datum und diese UE gibt es in Klasse und Fach bereits eine Stunde.';
          }
        }
      }
    }

    header('Location: '.$bp.'/teacher/lesson.php?'.http_build_query([
      'class_id'=>$class_id,
      'subject_id'=>$subject_id,
      'lesson_id'=>$lesson_id,
      'sort'=>$sort,
      'err'=>$err ?: 'Speichern nicht möglich.',
    ]).($lesson_id ? '#lesson-'.$lesson_id : ''));
    exit;
  }

  if($action==='create_lesson'){
    $class_id=(int)($_POST['class_id'] ?? 0);
    $subject_id=(int)($_POST['subject_id'] ?? 0);
    $sort=(string)($_POST['sort'] ?? $sort);
    if(!isset($sort_options[$sort])) $sort='date_desc';

    if(!$class_id||!$subject_id){
      $err='Bitte Klasse und Fach wählen.';
    } else {
      require_teacher_active_assignment($u,$class_id,$subject_id);
      require_class_writable($pdo,$class_id);

      $date=$_POST['lesson_date'] ?? date('Y-m-d');
      $unit_raw=trim($_POST['lesson_unit'] ?? '');
      $topic=trim($_POST['topic'] ?? '');

      // Accept single UE ("3"), list ("3,4,6"), or range ("3-4").
      $units=[];
      if($unit_raw===''){
        $err='Bitte eine Unterrichtsstunde/UE angeben (z.B. 3, 3-4 oder 3,4).';
      } else {
        $clean=preg_replace('/\s+/','',$unit_raw);
        $parts=array_filter(explode(',',$clean), fn($p)=>$p!=='');
        foreach($parts as $p){
          if(preg_match('/^(\d{1,2})-(\d{1,2})$/',$p,$m)){
            $a=(int)$m[1]; $b=(int)$m[2];
            if($a<1||$b<1){ $err='UE muss >= 1 sein.'; break; }
            if($a>$b){ [$a,$b]=[$b,$a]; }
            for($i=$a;$i<=$b;$i++) $units[]=$i;
          } elseif(preg_match('/^\d{1,2}$/',$p)){
            $units[]=(int)$p;
          } else {
            $err='Bitte UE als Zahl (z.B. 3), Liste (3,4) oder Bereich (3-4) eingeben.';
            break;
          }
        }
      }

      if(!$err){
        $units=array_values(array_unique(array_filter($units, fn($n)=>$n>0)));
        sort($units);
        foreach($units as $n){
          if($n<1 || $n>12){ $err='UE muss zwischen 1 und 12 liegen.'; break; }
        }
      }

      if(!$err){
        $slot_map=[]; // unit => lesson_id
        $any_existing=false;

        foreach($units as $unit){
          // Re-use existing slot if already created (class+subject+date+unit)
          $st=$pdo->prepare("SELECT id FROM lesson_sessions WHERE class_id=? AND subject_id=? AND lesson_date=? AND lesson_unit=? LIMIT 1");
          $st->execute([$class_id,$subject_id,$date,(string)$unit]);
          $existing=(int)($st->fetchColumn() ?: 0);
          if($existing){
            $slot_map[$unit]=$existing;
            $any_existing=true;
            continue;
          }

          try{
            $st=$pdo->prepare("INSERT INTO lesson_sessions (teacher_id,class_id,subject_id,lesson_date,lesson_unit,topic,created_at) VALUES (?,?,?,?,?,?,?)");
            $st->execute([(int)$u['id'],$class_id,$subject_id,$date,(string)$unit,$topic?:null,now_iso()]);
            $slot_map[$unit]=(int)$pdo->lastInsertId();
          }catch(PDOException $e){
            // In case a UNIQUE constraint exists and another request inserted the slot concurrently
            $st=$pdo->prepare("SELECT id FROM lesson_sessions WHERE class_id=? AND subject_id=? AND lesson_date=? AND lesson_unit=? LIMIT 1");
            $st->execute([$class_id,$subject_id,$date,(string)$unit]);
            $id=(int)($st->fetchColumn() ?: 0);
            if(!$id) throw $e;
            $slot_map[$unit]=$id;
          }
        }

        if(!$slot_map){
          $err='Es konnte keine Stunde angelegt/gefunden werden.';
        } else {
          ksort($slot_map);
          $first_unit=array_key_first($slot_map);
          $lesson_id=(int)$slot_map[$first_unit];

          // Encode slot map as "UE:ID,UE:ID" so participation_new can offer quick switching.
          $pairs=[];
          foreach($slot_map as $ue=>$id){ $pairs[]=$ue.':'.$id; }

          $q=[
            'class_id'=>$class_id,
            'subject_id'=>$subject_id,
            'lesson_id'=>$lesson_id,
            'msg'=>count($slot_map)>1 ? 'multi' : ($any_existing ? 'exists' : ''),
          ];
          if(count($slot_map)>1) $q['slot_map']=implode(',',$pairs);

          header('Location: '.$bp.'/teacher/participation_new.php?'.http_build_query($q));
          exit;
        }
      }
    }

    // If we reach here, show the form again with an error.
    header('Location: '.$bp.'/teacher/lesson.php?'.http_build_query([
      'class_id'=>$class_id,
      'subject_id'=>$subject_id,
      'sort'=>$sort,
      'err'=>$err
    ]));
    exit;
  }
}

// A class_id left over from a different "Zeitraum" (the teacher only
// changed the period selector without re-picking "Klasse", so the browser
// still submits the previously selected school year's class id) can
// silently point at a class that isn't part of the newly selected school
// year - see the matching guard in reports.php for the full explanation.
$classPeriodMismatch=false;
if($class_id>0 && !$lesson_id){
  $classStillValidForPeriod=false;
  foreach($browseClasses as $c){ if((int)$c['id']===$class_id){ $classStillValidForPeriod=true; break; } }
  if(!$classStillValidForPeriod){
    $classPeriodMismatch=true;
    $class_id=0;
  }
}

// Optional selected slot from direct navigation (e.g. from participation page)
$ls=null;
if($lesson_id){
  $st=$pdo->prepare("SELECT ls.*, c.name AS class_name, s.code AS subject_code, s.name AS subject_name
                     FROM lesson_sessions ls
                     JOIN classes c ON c.id=ls.class_id
                     JOIN subjects s ON s.id=ls.subject_id
                     WHERE ls.id=?");
  $st->execute([$lesson_id]);
  $ls=$st->fetch();
  if(!$ls){ http_response_code(404); exit('Stunde nicht gefunden.'); }
  $class_id=(int)$ls['class_id'];
  $subject_id=(int)$ls['subject_id'];
  require_teacher_assignment($u,$class_id,$subject_id);
}

if($class_id && $subject_id){
  require_teacher_assignment($u,$class_id,$subject_id);
}

// The UE grid is per school: once a class is fully resolved (directly, or
// via a lesson_id/GET override above), prefer ITS school over the
// teacher's general "current" school context, which only matters before a
// class is picked at all.
$ue_school_id = $class_id ? class_school_id($pdo,$class_id) : 0;
if(!$ue_school_id) $ue_school_id = $selectedSchoolId;
$ue_legend=lesson_unit_legend_label($pdo,$ue_school_id);

$class_name='';
foreach($classes as $c){ if((int)$c['id']===$class_id){ $class_name=(string)$c['name']; break; } }
if($class_name===''){
  foreach($browseClasses as $c){ if((int)$c['id']===$class_id){ $class_name=(string)$c['name']; break; } }
}
$subject_code=''; $subject_name='';
foreach($subjects as $s){
  if((int)$s['id']===$subject_id){
    $subject_code=(string)$s['code'];
    $subject_name=(string)$s['name'];
    break;
  }
}
if($subject_code===''){
  foreach($browseSubjects as $s){
    if((int)$s['id']===$subject_id){
      $subject_code=(string)$s['code'];
      $subject_name=(string)$s['name'];
      break;
    }
  }
}

// Editing/deleting existing lessons for an archived or departed class is
// blocked server-side (require_class_writable / require_teacher_active_
// assignment) - resolve that once here so the "Bisherige Stunden" table can
// show a notice and grey out those actions instead of letting the teacher
// hit a hard error after filling in a change.
$selectedClassReadonly=false;
if($class_id>0){
  $selectedClassCtx=class_context($pdo,$class_id);
  if($selectedClassCtx) $selectedClassReadonly=class_is_readonly($selectedClassCtx);
}
if($ls){
  $class_name=(string)($ls['class_name'] ?? $class_name);
  $subject_code=(string)($ls['subject_code'] ?? $subject_code);
  $subject_name=(string)($ls['subject_name'] ?? $subject_name);
}

$lessons=[];
if($class_id && $subject_id){
  $order_by = $sort_options[$sort]['sql'];
  $st=$pdo->prepare("SELECT ls.*, COUNT(pe.id) AS usage_count
                     FROM lesson_sessions ls
                     LEFT JOIN participation_events pe ON pe.lesson_id=ls.id
                     WHERE ls.class_id=? AND ls.subject_id=?
                     GROUP BY ls.id
                     ORDER BY $order_by
                     LIMIT 300");
  $st->execute([$class_id,$subject_id]);
  $lessons=$st->fetchAll();
}

$compact_forms = compact_entry_forms_enabled($u);

// "Bisherige Stunden" can hold a whole school year (WebUntis imports), so
// with "Datum alt zuerst" the current week ended up far down the list and
// had to be scrolled to again after every "Speichern" (2026-10 teacher
// feedback). Lessons older than the teacher's own look-back window
// (pref_lesson_lookback_days, Kontoeinstellungen - the same window
// participation_new.php uses for picking up an existing lesson) are
// therefore collapsed by default and can be shown again with one click.
// Exception: if the row just saved/selected is itself older, everything is
// shown so the teacher lands on exactly that row.
$lesson_lookback_days=(int)($u['pref_lesson_lookback_days'] ?? 14);
if($lesson_lookback_days<1 || $lesson_lookback_days>60) $lesson_lookback_days=14;
$today_iso=date('Y-m-d');
$older_cutoff=date('Y-m-d', strtotime('-'.$lesson_lookback_days.' days'));
$older_count=0;
$anchor_date='';
foreach($lessons as $row){
  $d=(string)$row['lesson_date'];
  if($d<$older_cutoff) $older_count++;
  // "Heute"-anchor: today, else the next upcoming lesson, else the latest one.
  if($d>=$today_iso){
    if($anchor_date==='' || $anchor_date<$today_iso || $d<$anchor_date) $anchor_date=$d;
  } elseif($anchor_date==='' || ($anchor_date<$today_iso && $d>$anchor_date)){
    $anchor_date=$d;
  }
}
$today_anchor_id=0;
foreach($lessons as $row){
  if((string)$row['lesson_date']===$anchor_date){ $today_anchor_id=(int)$row['id']; break; }
}
$show_older = ($_GET['show_older'] ?? '')==='1'
  || ($ls && (string)$ls['lesson_date']<$older_cutoff);

render_header('Stundenerfassung',$u);
?>
<div class="grid"><div class="col-12"><div class="card">
  <h1>Stundenerfassung</h1>

  <?php if($err): ?><div class="flash error"><?php echo h($err); ?></div><?php endif; ?>
  <?php if($msg==='deleted'): ?><div class="flash success">Stunde wurde gelöscht.</div><?php endif; ?>
  <?php if($msg==='updated'): ?><div class="flash success">Stunde wurde gespeichert.</div><?php endif; ?>
  <?php if($bulk_msg): ?><div class="flash success"><?php echo h($bulk_msg); ?></div><?php endif; ?>

  <?php
    // Closed by default (2026-09 teacher feedback) - except when it was this
    // very form's own validation error that brought us back here, so the
    // error and the values the teacher already typed stay visible instead of
    // hiding behind a collapsed section. Both create_lesson and
    // update_lesson errors redirect back here with "err" set, but only
    // update_lesson's redirect also carries "lesson_id" - that's the
    // reliable way to tell them apart from this fresh GET render.
    $entry_section_open = ($err !== '' && !$lesson_id);
  ?>
  <?php if(!$compact_forms): ?><div class="muted">Lege zuerst eine Stunde an. Darunter kannst du bestehende – auch aus WebUntis importierte – Stunden anzeigen und bearbeiten.</div><?php endif; ?>
  <?php accordion_section_start($compact_forms, 'Stunde anlegen', $entry_section_open, 'margin-top:0', '', 'contrast-panel section-entry'); ?>
  <?php if($compact_forms): ?><div class="muted">Lege eine Stunde an. Nach dem Speichern wirst du direkt zur Mitarbeit-Erfassung weitergeleitet.</div><div style="height:12px"></div><?php endif; ?>
  <form method="post" class="row contrast-form section-entry" style="align-items:end;<?php echo $compact_forms?'':'margin-top:12px'; ?>" <?php echo dirty_form_attrs(); ?> <?php echo teacher_assignment_guard_attrs($u); ?>>
      <?php echo csrf_input(); ?>
      <input type="hidden" name="action" value="create_lesson">
      <input type="hidden" name="sort" value="<?php echo h($sort); ?>">

      <div>
        <label class="muted">Klasse</label>
        <select class="input" name="class_id" required>
          <option value="">Bitte wählen…</option>
          <?php foreach($classes as $c): ?>
            <option value="<?php echo (int)$c['id']; ?>" <?php echo ($class_id===(int)$c['id'])?'selected':''; ?>><?php echo h($c['name']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label class="muted">Fach</label>
        <select class="input" name="subject_id" required>
          <option value="">Bitte wählen…</option>
          <?php foreach($subjects as $s): ?>
            <option value="<?php echo (int)$s['id']; ?>" <?php echo ($subject_id===(int)$s['id'])?'selected':''; ?>><?php echo h($s['code']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label class="muted">Datum</label>
        <input class="input" type="date" name="lesson_date" value="<?php echo h($_GET['lesson_date'] ?? date('Y-m-d')); ?>">
      </div>

      <div style="flex:0 0 150px;min-width:150px">
        <label class="muted">UE/Stunde</label>
        <input class="input" type="text" name="lesson_unit" placeholder="z.B. 3-4" inputmode="numeric" maxlength="16" required>
        <div class="muted" style="font-size:.85em;margin-top:4px">Format: <b>3</b> · <b>3-4</b> · <b>3,4,6</b><?php if($ue_legend): ?><br><?php echo h($ue_legend); ?><?php endif; ?></div>
      </div>

      <div style="flex:1 1 100%;min-width:260px">
        <label class="muted">Thema (optional)</label>
        <textarea class="input lesson-topic-input" name="topic" rows="2" placeholder="z.B. Gesellschafterversammlung beendet. Reflexion des Rollenspiels. Hausübung …"></textarea>
      </div>

      <div style="flex:0 0 auto">
        <label class="muted">&nbsp;</label>
        <button class="btn">Weiter zur Mitarbeit</button>
      </div>
  </form>
  <?php accordion_section_end($compact_forms); ?>

  <?php if(!$compact_forms): ?><div style="height:14px"></div><h2>Bestehende Stunden anzeigen und bearbeiten</h2><?php endif; ?>
  <?php accordion_section_start($compact_forms, 'Bestehende Stunden anzeigen und bearbeiten', false, 'margin-top:12px', '', 'contrast-panel section-selection'); ?>
  <?php if($compact_forms): ?><div class="muted">Wähle Zeitraum, Klasse und Fach. Darunter kannst du bestehende – auch aus WebUntis importierte – Stunden sortiert bearbeiten und filtern.</div><div style="height:12px"></div><?php endif; ?>
  <?php if($classPeriodMismatch): ?>
    <div class="flash info">Die zuvor gewählte Klasse gehört nicht zum gewählten Zeitraum (z. B. weil daraus inzwischen eine Nachfolgeklasse im neuen Schuljahr wurde). Bitte unten die passende Klasse für diesen Zeitraum neu auswählen.</div>
  <?php endif; ?>
  <form method="get" class="row contrast-form section-selection" style="align-items:end" <?php echo teacher_assignment_guard_attrs($u); ?>>
    <div>
      <label class="muted">Zeitraum</label>
      <select class="input" name="period" id="lessonPeriodSelect">
        <option value="current" <?php echo $period==='current'?'selected':''; ?>>Aktuelles Schuljahr</option>
        <?php foreach($schoolYears as $sy): ?>
          <option value="<?php echo (int)$sy['id']; ?>" <?php echo ($period===(string)(int)$sy['id'])?'selected':''; ?>><?php echo h((string)$sy['label']).((int)($sy['archived'] ?? 0)===1?' · Archiv':''); ?></option>
        <?php endforeach; ?>
      </select>
      <div class="muted" style="margin-top:4px;font-size:12px">Bitte zuerst den Zeitraum wählen – die Klassenliste passt sich danach automatisch an.</div>
    </div>

    <div>
      <label class="muted">Klasse</label>
      <select class="input" name="class_id">
        <option value="">Bitte wählen…</option>
        <?php foreach($browseClasses as $c): ?>
          <option value="<?php echo (int)$c['id']; ?>" <?php echo ($class_id===(int)$c['id'])?'selected':''; ?>><?php echo h($c['name'].(class_is_readonly($c)?' · Archiv':'')); ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div>
      <label class="muted">Fach</label>
      <select class="input" name="subject_id">
        <option value="">Bitte wählen…</option>
        <?php foreach($browseSubjects as $s): ?>
          <option value="<?php echo (int)$s['id']; ?>" <?php echo ($subject_id===(int)$s['id'])?'selected':''; ?>><?php echo h($s['code']); ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div>
      <label class="muted">Sortierung</label>
      <select class="input" name="sort">
        <?php foreach($sort_options as $key=>$opt): ?>
          <option value="<?php echo h($key); ?>" <?php echo $sort===$key?'selected':''; ?>><?php echo h($opt['label']); ?></option>
        <?php endforeach; ?>
      </select>
      <label class="small muted" style="display:flex;gap:6px;align-items:center;margin-top:6px;min-width:auto">
        <input type="checkbox" name="save_sort_default" value="1" style="width:auto">
        <span>Als Standard speichern<?php if(($u['pref_lesson_sort_default'] ?? '')===$sort): ?> (aktuell: <?php echo h($sort_options[$sort]['label']); ?>)<?php endif; ?></span>
      </label>
    </div>

    <div style="flex:0 0 auto">
      <label class="muted">&nbsp;</label>
      <button class="btn secondary">Anzeigen</button>
    </div>
  </form>
  <?php accordion_section_end($compact_forms); ?>

  <?php if(!($class_id && $subject_id)): ?>
    <div style="height:10px" class="muted">Bitte Klasse und Fach wählen.</div>
  <?php endif; ?>

  <?php if($class_id && $subject_id): ?>
    <?php if(!$compact_forms): ?><div style="height:14px"></div><h2>Bisherige Stunden</h2><?php endif; ?>
    <?php accordion_section_start($compact_forms, 'Bisherige Stunden', true, 'margin-top:12px', '', 'contrast-panel section-overview'); ?>
    <div class="contrast-block section-overview">
    <div class="muted">
      Angezeigt für Klasse <b><?php echo h($class_name ?: ('#'.$class_id)); ?></b>
      · Fach <b><?php echo h($subject_code ?: ('#'.$subject_id)); ?></b>
      <?php if($subject_name): ?> (<?php echo h($subject_name); ?>)<?php endif; ?>
    </div>
    <?php if($selectedClassReadonly): ?>
      <div class="flash info" style="margin-top:6px">Diese Klasse gehört zu einem archivierten oder ausgeschiedenen Schuljahr und ist nur lesbar. Die Stundenthemen können hier eingesehen, aber nicht mehr geändert werden.</div>
    <?php else: ?>
      <div class="small muted" style="margin-top:6px">Löschen ist nur möglich, wenn noch keine Mitarbeitseinträge mit dieser Stunde verknüpft sind.</div>
    <?php endif; ?>
    <?php if($ue_legend): ?><div class="small muted" style="margin-top:4px">UE-Zeiten: <?php echo h($ue_legend); ?></div><?php endif; ?>

    <div style="height:10px"></div>
    <?php if($lessons): ?>
      <?php
        $bulk_delete_return=$bp.'/teacher/lesson.php?'.http_build_query([
          'class_id'=>$class_id,
          'subject_id'=>$subject_id,
          'sort'=>$sort,
        ]);
      ?>
      <form method="post" id="lessonsBulkDeleteForm" action="<?php echo h($bp); ?>/teacher/lesson_bulk_delete.php">
        <?php echo csrf_input(); ?>
        <input type="hidden" name="return" value="<?php echo h($bulk_delete_return); ?>">
      </form>
      <?php if($today_anchor_id || $older_count>0): ?>
        <div class="row" style="align-items:center;gap:10px;margin-bottom:8px">
          <?php if($today_anchor_id): ?>
            <button type="button" class="btn small secondary" id="lessonsJumpToday" data-target="lesson-<?php echo (int)$today_anchor_id; ?>" style="flex:0 0 auto;min-width:0;width:auto">Zu heute springen</button>
          <?php endif; ?>
          <?php if($older_count>0): ?>
            <button type="button" class="btn small secondary" id="lessonsToggleOlder" data-count="<?php echo (int)$older_count; ?>" aria-expanded="<?php echo $show_older?'true':'false'; ?>" style="flex:0 0 auto;min-width:0;width:auto"><?php echo $show_older ? 'Ältere Stunden ausblenden' : 'Ältere Stunden einblenden ('.(int)$older_count.')'; ?></button>
            <span class="small muted" id="lessonsOlderHint" style="flex:1 1 auto;min-width:0"<?php echo $show_older?' hidden':''; ?>>Stunden vor dem <?php echo h(date('d.m.Y', strtotime($older_cutoff))); ?> sind ausgeblendet (Zeitraum: <?php echo (int)$lesson_lookback_days; ?> Tage, änderbar in den <a href="<?php echo h($bp); ?>/account.php#account-pref-lesson-lookback">Kontoeinstellungen</a> unter „Stundenkontext: rückwirkende Erfassung“).</span>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <div class="row" style="align-items:center;gap:10px;margin-bottom:8px">
        <label class="small muted" style="display:flex;gap:6px;align-items:center;min-width:auto">
          <input type="checkbox" id="lessonsSelectAll" style="width:auto">
          <span>Alle markieren</span>
        </label>
        <button form="lessonsBulkDeleteForm" type="submit" id="lessonsBulkDeleteBtn" class="btn small danger" disabled>Markierte löschen (<span id="lessonsBulkCount">0</span>)</button>
      </div>
      <style>
        .lessons-table.hide-older tr.lesson-row-older{display:none}
        .lessons-table tbody tr{scroll-margin-top:96px}
        .lessons-table tr.lesson-row-today td:first-child{box-shadow:inset 4px 0 0 var(--ok,#12b76a)}
        .lessons-table .lesson-ue-input{width:4.5em;min-width:0;text-align:center}
        .lessons-table .lesson-topic-input{min-height:2.6em;resize:vertical}
        @media (min-width:721px){
          .lessons-table th.lesson-ue-col{width:80px}
          .lessons-table td.lesson-topic-cell{min-width:320px;width:45%}
        }
        .lessons-table tr.lesson-row-flash{animation:lessonRowFlash 1.6s ease-out}
        @keyframes lessonRowFlash{from{background:rgba(18,183,106,.22)}to{background:transparent}}
        @media (prefers-reduced-motion: reduce){.lessons-table tr.lesson-row-flash{animation:none}}
      </style>
      <table class="table lessons-table<?php echo $show_older?'':' hide-older'; ?>" id="lessonsTable">
        <thead>
          <tr>
            <th>Markieren</th>
            <th>Datum</th>
            <th>Zeit</th>
            <th class="lesson-ue-col">UE</th>
            <th>Thema</th>
            <th>Einträge</th>
            <th>Aktion</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach($lessons as $row): ?>
            <?php
              $row_lesson_id=(int)$row['id'];
              $row_usage=(int)($row['usage_count'] ?? 0);
              $row_form_id='lessonRow'.$row_lesson_id;
              $row_selected=($lesson_id===$row_lesson_id);
              $row_has_time=!empty($row['start_time']);
              $row_is_older=((string)$row['lesson_date']<$older_cutoff);
              $row_is_today=((string)$row['lesson_date']===$today_iso);
              $row_classes=trim(($row_is_older?'lesson-row-older':'').' '.($row_is_today?'lesson-row-today':''));
              $row_time_label=$row_has_time
                ? substr((string)$row['start_time'],0,5).($row['end_time'] ? '–'.substr((string)$row['end_time'],0,5) : '')
                : '';
              $delete_return=$bp.'/teacher/lesson.php?'.http_build_query([
                'class_id'=>$class_id,
                'subject_id'=>$subject_id,
                'sort'=>$sort,
                'msg'=>'deleted',
              ]);
            ?>
            <tr id="lesson-<?php echo (int)$row_lesson_id; ?>"<?php echo $row_classes!==''?' class="'.h($row_classes).'"':''; ?><?php echo $row_selected?' style="background:var(--brand-primary-soft-alt)"':''; ?>>
              <td data-label="Markieren">
                <?php if($row_usage===0 && !$selectedClassReadonly): ?>
                  <input type="checkbox" class="lesson-bulk-checkbox" name="lesson_ids[]" value="<?php echo (int)$row_lesson_id; ?>" form="lessonsBulkDeleteForm">
                <?php else: ?>
                  <input type="checkbox" disabled title="<?php echo $selectedClassReadonly?'Archiv: nur lesbar.':'Löschen gesperrt: Es gibt bereits Einträge zu dieser Stunde.'; ?>">
                <?php endif; ?>
              </td>
              <td data-label="Datum">
                <input form="<?php echo h($row_form_id); ?>" class="input" type="date" name="lesson_date" value="<?php echo h((string)$row['lesson_date']); ?>" required <?php echo $selectedClassReadonly?'disabled':''; ?>>
                <?php if($row_is_today): ?><span class="badge ok" style="margin-top:4px">heute</span><?php endif; ?>
              </td>
              <td data-label="Zeit" style="white-space:nowrap">
                <?php if($row_time_label): ?>
                  <?php echo h($row_time_label); ?>
                  <?php if(($row['source'] ?? 'manual')==='webuntis'): ?><div class="small muted">WebUntis</div><?php endif; ?>
                <?php else: ?>
                  <span class="muted">–</span>
                <?php endif; ?>
              </td>
              <td data-label="UE">
                <input form="<?php echo h($row_form_id); ?>" class="input lesson-ue-input" type="text" name="lesson_unit" maxlength="16" value="<?php echo h((string)$row['lesson_unit']); ?>" inputmode="numeric" placeholder="<?php echo $row_has_time?'optional':''; ?>" <?php echo $row_has_time?'':'required'; ?> <?php echo $selectedClassReadonly?'disabled':''; ?>>
              </td>
              <td data-label="Thema" class="lesson-topic-cell">
                <textarea form="<?php echo h($row_form_id); ?>" class="input lesson-topic-input" name="topic" rows="2" placeholder="Thema" <?php echo $selectedClassReadonly?'disabled':''; ?>><?php echo h((string)($row['topic'] ?? '')); ?></textarea>
              </td>
              <td data-label="Einträge">
                <?php if($row_usage>0): ?>
                  <span class="badge good"><?php echo (int)$row_usage; ?></span>
                <?php else: ?>
                  <span class="muted">0</span>
                <?php endif; ?>
              </td>
              <td data-label="Aktion" class="actions">
                <form method="post" id="<?php echo h($row_form_id); ?>" class="inline-form">
                  <?php echo csrf_input(); ?>
                  <input type="hidden" name="action" value="update_lesson">
                  <input type="hidden" name="lesson_id" value="<?php echo (int)$row_lesson_id; ?>">
                  <input type="hidden" name="sort" value="<?php echo h($sort); ?>">
                </form>
                <?php if($selectedClassReadonly): ?>
                  <button class="btn small secondary" disabled title="Archiv: nur lesbar.">Speichern</button>
                <?php else: ?>
                  <button form="<?php echo h($row_form_id); ?>" class="btn small secondary">Speichern</button>
                  <?php if($row_selected && $msg==='updated'): ?><span class="badge ok">gespeichert</span><?php endif; ?>
                  <a class="btn small secondary" href="<?php echo h($bp); ?>/teacher/participation_new.php?<?php echo h(http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id,'lesson_id'=>$row_lesson_id])); ?>">Zur Mitarbeit</a>
                <?php endif; ?>
                <?php if($row_usage===0 && !$selectedClassReadonly): ?>
                  <form method="post" action="<?php echo h($bp); ?>/teacher/lesson_delete.php" class="inline-form" onsubmit="return confirm('Diese Stunde wirklich löschen?');">
                    <?php echo csrf_input(); ?>
                    <input type="hidden" name="lesson_id" value="<?php echo (int)$row_lesson_id; ?>">
                    <input type="hidden" name="return" value="<?php echo h($delete_return); ?>">
                    <button class="btn small danger">Löschen</button>
                  </form>
                <?php else: ?>
                  <span class="small muted"><?php echo $selectedClassReadonly?'Archiv':'Löschen gesperrt'; ?></span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php else: ?>
      <div class="muted">Für diese Klasse und dieses Fach sind noch keine Stunden angelegt.</div>
    <?php endif; ?>
    </div>
    <?php accordion_section_end($compact_forms); ?>
  <?php endif; ?>

  <div style="height:12px"></div>
  <a class="btn secondary" href="<?php echo h($bp); ?>/teacher/index.php">Zurück</a>
</div></div></div>

<script>
  (function(){
    // Reload as soon as "Zeitraum" changes, instead of waiting for "Anzeigen":
    // a class gets a new database row each school year (see the class/period-
    // mismatch guard above), so Klasse/Fach only make sense for the
    // just-chosen Zeitraum. Without this, the Klasse dropdown would still
    // list the *previous* Zeitraum's classes while trying to pick from it.
    const lessonPeriodSelect=document.getElementById('lessonPeriodSelect');
    if(lessonPeriodSelect){
      lessonPeriodSelect.addEventListener('change', function(){
        if(lessonPeriodSelect.form) lessonPeriodSelect.form.submit();
      });
    }
  })();
  function lessonRowVisible(el){
    const tr=el.closest('tr');
    return !tr || tr.offsetParent!==null;
  }
  function lessonAutoGrow(t){
    t.style.height='auto';
    t.style.height=(t.scrollHeight+2)+'px';
  }
  function lessonScrollTo(id){
    const tr=document.getElementById(id);
    if(!tr) return;
    const reduce=window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    tr.scrollIntoView({behavior:reduce?'auto':'smooth',block:'center'});
    tr.classList.remove('lesson-row-flash');
    void tr.offsetWidth;
    tr.classList.add('lesson-row-flash');
  }
  function lessonBulkCheckboxes(){
    return Array.prototype.slice.call(document.querySelectorAll('.lesson-bulk-checkbox'));
  }
  function lessonBulkUpdateState(){
    const boxes=lessonBulkCheckboxes();
    const checked=boxes.filter(cb=>cb.checked);
    const counter=document.getElementById('lessonsBulkCount');
    if(counter) counter.textContent=checked.length;
    const btn=document.getElementById('lessonsBulkDeleteBtn');
    if(btn) btn.disabled=(checked.length===0);
    const selectAll=document.getElementById('lessonsSelectAll');
    // Compare against the visible rows only - collapsed (older) lessons
    // are never part of "Alle markieren".
    const visibleBoxes=boxes.filter(lessonRowVisible);
    if(selectAll) selectAll.checked=(visibleBoxes.length>0 && visibleBoxes.every(cb=>cb.checked));
  }
  document.addEventListener('DOMContentLoaded',()=>{
    lessonBulkCheckboxes().forEach(cb=>cb.addEventListener('change',lessonBulkUpdateState));
    const selectAll=document.getElementById('lessonsSelectAll');
    if(selectAll){
      selectAll.addEventListener('change',()=>{
        // Only rows that are actually visible - never silently mark
        // collapsed (older) lessons for deletion.
        lessonBulkCheckboxes().forEach(cb=>{ cb.checked=selectAll.checked && lessonRowVisible(cb); });
        lessonBulkUpdateState();
      });
    }
    // Thema: grows with its text; Enter saves (like the former one-line
    // field), Shift+Enter inserts a line break.
    document.querySelectorAll('.lesson-topic-input').forEach(t=>{
      lessonAutoGrow(t);
      t.addEventListener('input',()=>lessonAutoGrow(t));
      t.addEventListener('keydown',e=>{
        if(e.key==='Enter' && !e.shiftKey && !e.isComposing){
          e.preventDefault();
          const f=t.form;
          if(f){ if(f.requestSubmit) f.requestSubmit(); else f.submit(); }
        }
      });
    });
    const table=document.getElementById('lessonsTable');
    const toggleOlder=document.getElementById('lessonsToggleOlder');
    if(table && toggleOlder){
      toggleOlder.addEventListener('click',()=>{
        const hide=!table.classList.contains('hide-older');
        table.classList.toggle('hide-older',hide);
        toggleOlder.setAttribute('aria-expanded',hide?'false':'true');
        toggleOlder.textContent=hide ? ('Ältere Stunden einblenden ('+toggleOlder.dataset.count+')') : 'Ältere Stunden ausblenden';
        const hint=document.getElementById('lessonsOlderHint');
        if(hint) hint.hidden=!hide;
        if(hide){
          lessonBulkCheckboxes().forEach(cb=>{ if(!lessonRowVisible(cb)) cb.checked=false; });
          lessonBulkUpdateState();
        } else {
          table.querySelectorAll('.lesson-topic-input').forEach(lessonAutoGrow);
        }
        try{
          const url=new URL(window.location.href);
          if(hide) url.searchParams.delete('show_older'); else url.searchParams.set('show_older','1');
          history.replaceState(null,'',url.toString());
        }catch(err){}
      });
    }
    const jumpToday=document.getElementById('lessonsJumpToday');
    if(jumpToday){
      jumpToday.addEventListener('click',()=>{
        const target=document.getElementById(jumpToday.dataset.target);
        if(target && table && target.offsetParent===null && toggleOlder) toggleOlder.click();
        lessonScrollTo(jumpToday.dataset.target);
      });
    }
    // After "Speichern" the redirect carries #lesson-<id>; centre that row.
    if(location.hash && /^#lesson-\d+$/.test(location.hash)){
      setTimeout(()=>lessonScrollTo(location.hash.slice(1)),60);
    }
    const bulkForm=document.getElementById('lessonsBulkDeleteForm');
    if(bulkForm){
      bulkForm.addEventListener('submit',e=>{
        const n=lessonBulkCheckboxes().filter(cb=>cb.checked).length;
        if(n===0 || !confirm('Wirklich '+n+' markierte Stunde(n) löschen? Stunden mit vorhandenen Mitarbeit-Einträgen werden dabei übersprungen.')){
          e.preventDefault();
        }
      });
    }
    lessonBulkUpdateState();
  });
</script>
<?php render_footer(); ?>
