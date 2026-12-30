<?php
require_once __DIR__.'/../lib/layout.php';
require_once __DIR__.'/../lib/events.php';
require_once __DIR__.'/../lib/lbvo.php';
require_once __DIR__.'/../lib/logger.php';
require_once __DIR__.'/../lib/participation_presets.php';
require_once __DIR__.'/../lib/participation_observation_groups.php';
require_once __DIR__.'/../lib/participation_pedagogical_mode.php';
require_once __DIR__.'/../lib/student_groups.php';
require_once __DIR__.'/../lib/assessment_summaries.php';
require_once __DIR__.'/../lib/school_years.php';
require_once __DIR__.'/../lib/schools.php';
require_once __DIR__.'/../lib/lesson_unit_times.php';
require_once __DIR__.'/../lib/seating_plans.php';
require_once __DIR__.'/../lib/learning_feedback.php';
require_once __DIR__.'/../lib/entry_ui.php';

$u=require_role('teacher');
$pdo=db();
$bp=cfg()['base_path'];

$class_id=(int)($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
$subject_id=(int)($_GET['subject_id'] ?? $_POST['subject_id'] ?? 0);
// Prefer the actually-selected class's school (more precise); fall back to
// the teacher's current school context before a class is chosen.
$ue_school_id = $class_id ? class_school_id($pdo,$class_id) : 0;
if(!$ue_school_id) $ue_school_id = teacher_school_context_id($pdo,(int)$u['id']);
$ue_legend=lesson_unit_legend_label($pdo,$ue_school_id);

// Lesson context can be passed from Stundenerfassung or chosen here
$lesson_id=(int)($_GET['lesson_id'] ?? $_POST['fixed_lesson_id'] ?? 0);

// Optional: slot map for quick switching between multiple UEs (format: "UE:ID,UE:ID")
$slot_map_str=(string)($_GET['slot_map'] ?? '');
$slot_links=[];
if($slot_map_str!==''){
  foreach(explode(',', $slot_map_str) as $pair){
    if(preg_match('/^(\d{1,2}):(\d+)$/',trim($pair),$m)){
      $slot_links[(int)$m[1]]=(int)$m[2];
    }
  }
  if($slot_links) ksort($slot_links);
}

$pre_student_id=(int)($_GET['student_id'] ?? 0);
$pre_student_ids=[];
if(isset($_GET['student_ids'])){
  foreach(explode(',', (string)$_GET['student_ids']) as $x){
    $x=trim($x);
    if($x!=='' && ctype_digit($x)) $pre_student_ids[]=(int)$x;
  }
}
$selected_student_group_id=(int)($_GET['student_group_id'] ?? 0);

if($class_id<=0 || $subject_id<=0){
  // Ohne Klasse/Fach: dieselbe Auswahl wie in den anderen Erfassungsfenstern.
  render_header('Mitarbeit',$u);
  echo '<div class="grid"><div class="col-12"><div class="card pn-page">';
  echo entry_mode_tabs('participation', $bp, 0, 0, 0);
  echo entry_context_header([
    'action'=>$bp.'/teacher/participation_new.php',
    'choices'=>entry_class_subject_choices($pdo,(int)$u['id']),
    'guardAttrs'=>teacher_assignment_guard_attrs($u),
  ]);
  echo '</div></div></div>';
  render_footer();
  exit;
}
$st=$pdo->prepare("SELECT * FROM classes WHERE id=?");
$st->execute([$class_id]);
$class=$st->fetch();
$st=$pdo->prepare("SELECT * FROM subjects WHERE id=?");
$st->execute([$subject_id]);
$subject=$st->fetch();
if(!$class||!$subject){
  http_response_code(400);
  exit('Klasse/Fach ungültig.');
}
require_teacher_active_assignment($u,$class_id,$subject_id);
require_class_writable($pdo,$class_id);

// Stundeninhalt schnell speichern (AJAX), ohne einen Eintrag anzulegen.
// Nur für Stunden dieser Klasse und dieses Fachs.
function participation_lesson_topic_clean(string $topic): string {
  $topic=trim(str_replace("\r\n","\n",$topic));
  return mb_strlen($topic)>2000 ? mb_substr($topic,0,2000) : $topic;
}
if($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['action'] ?? '')==='save_lesson_topic'){
  header('Content-Type: application/json; charset=utf-8');
  if(!csrf_valid()){ http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Sitzung abgelaufen. Bitte Seite neu laden.']); exit; }
  $topicLessonId=(int)($_POST['topic_lesson_id'] ?? 0);
  $st=$pdo->prepare("SELECT id FROM lesson_sessions WHERE id=? AND class_id=? AND subject_id=?");
  $st->execute([$topicLessonId,$class_id,$subject_id]);
  if(!$st->fetchColumn()){ http_response_code(404); echo json_encode(['ok'=>false,'error'=>'Stunde nicht gefunden.']); exit; }
  $topic=participation_lesson_topic_clean((string)($_POST['lesson_topic'] ?? ''));
  $pdo->prepare("UPDATE lesson_sessions SET topic=? WHERE id=? AND class_id=? AND subject_id=?")->execute([$topic!==''?$topic:null,$topicLessonId,$class_id,$subject_id]);
  app_log('info','participation_new lesson topic saved',['teacher_id'=>(int)$u['id'],'lesson_id'=>$topicLessonId]);
  echo json_encode(['ok'=>true,'topic'=>$topic]);
  exit;
}

// Recent lessons for this teacher+class+subject, for the "Stundenkontext"
// dropdown below. Explicitly windowed by date (rather than just "closest N
// rows") so that entries made after the fact - sometimes a couple of weeks
// later - can still find their lesson: how many days back is a per-teacher
// setting (account.php), because a WebUntis import can pre-create lesson
// slots for the whole school year, which would otherwise bury older-but-
// still-relevant lessons under a wall of far-future dates if we only took
// the closest N rows. The forward side stays a fixed, short window - this
// list is for logging lessons that already happened (or are happening
// today), not for browsing the whole future schedule.
$lesson_lookback_days=(int)($u['pref_lesson_lookback_days'] ?? 14);
if($lesson_lookback_days<1 || $lesson_lookback_days>60) $lesson_lookback_days=14;
$lesson_lookahead_days=14;
$st=$pdo->prepare("SELECT id, lesson_date, lesson_unit, start_time, end_time, room, source, webuntis_subgroup, topic FROM lesson_sessions
                   WHERE class_id=? AND subject_id=?
                     AND lesson_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
                     AND lesson_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
                   ORDER BY (lesson_date = CURDATE()) DESC, ABS(DATEDIFF(lesson_date, CURDATE())) ASC, lesson_date DESC, start_time IS NULL, start_time ASC, id DESC
                   LIMIT 200");
$st->execute([$class_id,$subject_id,$lesson_lookback_days,$lesson_lookahead_days]);
$recent_lessons=$st->fetchAll();

// Suggest today's matching WebUntis lesson (by current clock time) as the
// pre-selected option in "Bestehende Stunde auswählen" – but only as a
// suggestion, never locking the field: the teacher can still pick another
// lesson or "– keine Verknüpfung –". Only applies on a fresh GET view;
// a fixed $lesson_id (via GET) or a resubmitted form keep their own value.
$suggested_lesson_id=0;
if(!$lesson_id && $_SERVER['REQUEST_METHOD']!=='POST'){
  $st=$pdo->prepare("SELECT id, start_time, end_time FROM lesson_sessions
                     WHERE class_id=? AND subject_id=? AND lesson_date=CURDATE() AND source='webuntis'
                     ORDER BY start_time ASC");
  $st->execute([$class_id,$subject_id]);
  $todays_webuntis_lessons=$st->fetchAll();
  $nowTime=date('H:i:s');
  $fallback_upcoming=null;
  $fallback_past=null;
  foreach($todays_webuntis_lessons as $tw){
    $start=(string)($tw['start_time'] ?? '');
    $end=(string)($tw['end_time'] ?? '');
    if($start!=='' && $end!=='' && $nowTime>=$start && $nowTime<=$end){
      $suggested_lesson_id=(int)$tw['id'];
      break;
    }
    if($start!=='' && $start>$nowTime && $fallback_upcoming===null){
      $fallback_upcoming=(int)$tw['id'];
    }
    if($start!=='' && $start<=$nowTime){
      $fallback_past=(int)$tw['id'];
    }
  }
  if(!$suggested_lesson_id){
    $suggested_lesson_id=(int)($fallback_upcoming ?? $fallback_past ?? 0);
  }
}

// Shared label for a lesson_sessions row: UE number (manual lessons) or
// start–end time + room (WebUntis-imported lessons), plus topic.
$lesson_label=function(array $ls): string {
  $txt=(string)($ls['lesson_date'] ?? '');
  if(!empty($ls['lesson_unit'])){
    $txt.=' · UE '.$ls['lesson_unit'];
  } elseif(!empty($ls['start_time'])){
    $txt.=' · '.substr((string)$ls['start_time'],0,5);
    if(!empty($ls['end_time'])) $txt.='–'.substr((string)$ls['end_time'],0,5);
  }
  if(!empty($ls['room'])) $txt.=' · Raum '.$ls['room'];
  if(!empty($ls['topic'])) $txt.=' · '.$ls['topic'];
  return $txt;
};

// Fixed lesson context (optional)
$lesson=null;
if($lesson_id){
  $st=$pdo->prepare("SELECT * FROM lesson_sessions WHERE id=? AND class_id=? AND subject_id=?");
  $st->execute([$lesson_id,$class_id,$subject_id]);
  $lesson=$st->fetch();
  if(!$lesson){ http_response_code(404); exit('Stunde nicht gefunden.'); }
}

// Students
$students=load_class_students($pdo,$class_id,false);
$studentGroups=load_teacher_student_groups($pdo,(int)$u['id'],$class_id,$subject_id);
// Mehrere benannte Sitzpläne möglich (z.B. verschiedene Räume oder eine
// abweichende Sitzordnung für Gruppenstunden); nach zuletzt verwendet
// sortiert, sodass [0] eine sinnvolle Vorauswahl ist.
$seatingPlans=load_teacher_seating_plans($pdo,(int)$u['id'],$class_id,$subject_id);
$unplacedStudentsByPlan=[];
foreach($seatingPlans as $planRow){
  $unplaced=[];
  foreach($students as $studentRow){
    if(!isset($planRow['seats_by_student'][(int)$studentRow['id']])) $unplaced[]=$studentRow;
  }
  $unplacedStudentsByPlan[(int)$planRow['id']]=$unplaced;
}

// Maps WebUntis subgroup letters ('a'/'b') onto this teacher's own
// same-named groups (if any), so a lesson imported for a single subgroup
// can auto-check the matching students instead of the whole class.
$subgroup_member_ids=[];
foreach($studentGroups as $studentGroupRow){
  $groupNameKey=strtolower(trim((string)($studentGroupRow['name'] ?? '')));
  if($groupNameKey==='a' || $groupNameKey==='b'){
    $subgroup_member_ids[$groupNameKey]=array_map('intval',(array)($studentGroupRow['member_ids'] ?? []));
  }
}

$selectedStudentGroup=null;
if($selected_student_group_id>0){
  foreach($studentGroups as $studentGroupRow){
    if((int)$studentGroupRow['id']===$selected_student_group_id){
      $selectedStudentGroup=$studentGroupRow;
      break;
    }
  }
  if($selectedStudentGroup){
    $pre_student_ids=array_values(array_unique(array_merge($pre_student_ids,array_map('intval',(array)($selectedStudentGroup['member_ids'] ?? [])))));
  }
}

$criteria=load_participation_criteria($pdo,(int)$u['id'],$subject_id);

// Kriterien-Chips (siehe teacher/participation_new.php "Kriterien"-Tile
// weiter unten): nach bisheriger Gesamt-Nutzung (dieses Fach/diese
// Lehrkraft) absteigend sortiert, damit die meistgenutzten direkt als Chips
// sichtbar sind und seltene hinter "+ weitere Kriterien" verschwinden -
// Feedback vom 2026-10-02: die alte, nach Kategorie verschachtelte
// Checkbox-Liste fuehlte sich wie ein Pflichtschritt an, obwohl Kriterien
// rein optional/ergaenzend sind.
$criteriaUsageCounts=participation_criteria_usage_counts($pdo,(int)$u['id'],$subject_id);
$criteriaSorted=$criteria;
usort($criteriaSorted, function($a,$b) use ($criteriaUsageCounts){
  $ca=$criteriaUsageCounts[(int)$a['id']] ?? 0;
  $cb=$criteriaUsageCounts[(int)$b['id']] ?? 0;
  if($ca===$cb) return strcasecmp((string)$a['label'],(string)$b['label']);
  return $cb<=>$ca;
});
$criteriaQuick=array_slice($criteriaSorted,0,6);
$criteriaMore=array_slice($criteriaSorted,6);

// Je Kriterium, wie oft es bei genau der/dem aktuell ausgewaehlten
// Schueler:in bereits verwendet wurde (nicht die Gesamtzahl ueber alle
// Schueler:innen - das wirkte irrefuehrend). Fuer die ganze Klasse
// vorberechnet, damit die Chip-Anzahl beim Umschalten der Auswahl rein
// clientseitig (ohne Nachladen) aktualisiert werden kann.
$criteriaCountsByStudent=participation_criteria_counts_by_student($pdo,(int)$u['id'],$class_id,$subject_id,array_column($students,'id'));

// Editable picklists
$reasons=load_participation_options($pdo,(int)$u['id'],$subject_id,'reason');
$impacts=load_participation_options($pdo,(int)$u['id'],$subject_id,'impact');
$perfs=load_participation_options($pdo,(int)$u['id'],$subject_id,'performance');
$groups=load_participation_options($pdo,(int)$u['id'],$subject_id,'observation_group');
$groupsByAxis=participation_observation_group_split_by_axis($groups);
$groupsAxis1=$groupsByAxis[1];
$groupsAxis2=$groupsByAxis[2];
$socials=load_participation_options($pdo,(int)$u['id'],$subject_id,'social_form');
$phases=load_participation_options($pdo,(int)$u['id'],$subject_id,'phase');
$homeworks=load_participation_options($pdo,(int)$u['id'],$subject_id,'homework');

$quick_enabled = ((string)($u['pref_participation_quick_pick_enabled'] ?? '1') !== '0');

// Quick-Pick als Farbskala (wie eine bedingte Formatierung in Excel): Jede
// Person wird in Liste und Sitzplan dezent eingefärbt – von Rot (selten dran)
// über Gelb bis Grün (oft dran), gemessen an der Zahl ihrer Einträge in dieser
// Klasse und diesem Fach im Verhältnis zum Klassendurchschnitt.
//   Verhältnis ≤ 40 % → rot, ≈ 75 % → gelb, ≥ 110 % → grün (stufenlos dazwischen)
//   letzter Eintrag älter als 4 Wochen → Wert × 0,7 (rückt Richtung Gelb/Rot)
// Ersetzt die frühere Liste „Länger nicht dran“ mit begrenzter Anzahl
// (pref_participation_quick_pick_limit wird nicht mehr verwendet).
$pick_levels=[];
if($quick_enabled && $students){
  try{
    $statsByStudent=[];
    $st=$pdo->prepare("SELECT student_id, COUNT(*) AS participation_count, MAX(event_date) AS last_event_date
                       FROM participation_events
                       WHERE teacher_id=? AND class_id=? AND subject_id=?
                       GROUP BY student_id");
    $st->execute([(int)$u['id'],$class_id,$subject_id]);
    foreach($st->fetchAll() as $statRow){
      $statsByStudent[(int)$statRow['student_id']]=[
        'count'=>(int)($statRow['participation_count'] ?? 0),
        'last'=>(string)($statRow['last_event_date'] ?? ''),
      ];
    }
    $pick_total=0;
    foreach($students as $studentRow){ $pick_total += (int)($statsByStudent[(int)$studentRow['id']]['count'] ?? 0); }
    $pick_avg = $pick_total / max(1, count($students));
    $pick_stale_before = date('Y-m-d', strtotime('-28 days'));
    foreach($students as $studentRow){
      $sid=(int)$studentRow['id'];
      $cnt=(int)($statsByStudent[$sid]['count'] ?? 0);
      $last=(string)($statsByStudent[$sid]['last'] ?? '');
      $ratio = $pick_avg > 0 ? $cnt / $pick_avg : 0.0;
      $t = $cnt===0 ? 0.0 : max(0.0, min(1.0, ($ratio - 0.4) / 0.7));
      if($last!=='' && $last < $pick_stale_before) $t *= 0.7;
      $text = $cnt===0 ? 'noch kein Eintrag' : ($cnt.' '.($cnt===1?'Eintrag':'Einträge').($last!=='' ? ', zuletzt '.date('d.m.', strtotime($last)) : ''));
      $pick_levels[$sid]=['h'=>(int)round($t*120),'text'=>$text];
    }
  }catch(Exception $quickEx){
    $pick_levels=[];
    app_log('warn','participation_new quick pick failed',[
      'teacher_id'=>(int)$u['id'],
      'class_id'=>$class_id,
      'subject_id'=>$subject_id,
      'msg'=>$quickEx->getMessage(),
    ]);
  }
}

$presets=load_participation_presets($pdo,(int)$u['id'],$subject_id);
$selected_preset_id=(int)($_GET['preset_id'] ?? $_POST['preset_id'] ?? 0);
$preset_name_input=trim((string)($_POST['preset_name'] ?? ''));
$simple_entry_mode = simplified_participation_entry_enabled($u);

$msg='';
$err='';
$errors=[];

// Notice codes from redirects (e.g., from lesson.php)
$notice_code=(string)($_GET['msg'] ?? '');
$saved_count=(int)($_GET['saved_count'] ?? 0);
$saved_relevance=assessment_relevance_normalize((string)($_GET['saved_relevance'] ?? 'graded'));
$assessment_relevance='graded';
if(isset($_GET['err']) && $_GET['err']!=='') $err=(string)$_GET['err'];
if($saved_count>0){
  $msg='Gespeichert für '.$saved_count.' Schüler:in(nen).';
  if($saved_relevance==='formative') $msg='Als Lernrückmeldung gespeichert für '.$saved_count.' Schüler:in(nen) – zählt nicht für die Note.';
  elseif($saved_relevance==='private') $msg='Als private Notiz gespeichert für '.$saved_count.' Schüler:in(nen) – nur für dich sichtbar.';
}
elseif($notice_code==='lesson_deleted') $msg='Stunde gelöscht. Du kannst nun eine andere Stunde auswählen oder eine neue Stunde anlegen.';
elseif($selectedStudentGroup) $msg='Gruppe vorausgewählt: '.$selectedStudentGroup['name'];

// keep selections on validation errors
$sel_student_ids = [];
$sel_criteria_ids = [];
$sel_perf_ids = [];
$sel_group_ids = [];

if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf();
  $form_action=trim((string)($_POST['auto_action'] ?? ''));
  if($form_action==='') $form_action=(string)($_POST['action'] ?? 'save_entry');
  if($simple_entry_mode && in_array($form_action, ['apply_preset','save_preset','update_preset'], true)) $form_action='save_entry';
  // If the browser blocks submission (HTML required fields etc.), this code won't run.
  // We log each POST to help diagnose silent issues.
  app_log('info','participation_new POST',[
    'teacher_id'=>(int)$u['id'],
    'class_id'=>$class_id,
    'subject_id'=>$subject_id,
    'lesson_id'=>$lesson_id,
    'action'=>$form_action,
    'ip'=>($_SERVER['REMOTE_ADDR'] ?? null),
  ]);
  // Optional: choose or create a lesson here (only if not fixed via GET)
  $chosen_lesson_id=(int)($_POST['lesson_id'] ?? 0);
  $create_lesson = (string)($_POST['create_lesson'] ?? '')==='1';

  if(!$lesson_id){
    if($create_lesson){
      $lesson_date = $_POST['lesson_date'] ?? date('Y-m-d');
      $lesson_unit = trim($_POST['lesson_unit'] ?? '');
      $topic      = trim($_POST['topic'] ?? '');

      if($lesson_unit==='' || !preg_match('/^\d{1,2}$/',$lesson_unit)){
        $errors[]='Bitte eine einzelne Unterrichtsstunde/UE als Zahl eingeben (z.B. 3).';
      } else {
        // Re-use existing slot if already created (class+subject+date+unit)
        $st=$pdo->prepare("SELECT id FROM lesson_sessions WHERE class_id=? AND subject_id=? AND lesson_date=? AND lesson_unit=? LIMIT 1");
        $st->execute([$class_id,$subject_id,$lesson_date,$lesson_unit]);
        $lesson_id=(int)($st->fetchColumn() ?: 0);

        if(!$lesson_id){
          try{
            $st=$pdo->prepare("INSERT INTO lesson_sessions (teacher_id,class_id,subject_id,lesson_date,lesson_unit,topic,created_at) VALUES (?,?,?,?,?,?,?)");
            $st->execute([(int)$u['id'],$class_id,$subject_id,$lesson_date,$lesson_unit,$topic?:null,now_iso()]);
            $lesson_id=(int)$pdo->lastInsertId();
          }catch(PDOException $e){
            $st=$pdo->prepare("SELECT id FROM lesson_sessions WHERE class_id=? AND subject_id=? AND lesson_date=? AND lesson_unit=? LIMIT 1");
            $st->execute([$class_id,$subject_id,$lesson_date,$lesson_unit]);
            $lesson_id=(int)($st->fetchColumn() ?: 0);
            if(!$lesson_id) throw $e;
          }
        }

        $st=$pdo->prepare("SELECT * FROM lesson_sessions WHERE id=?");
        $st->execute([$lesson_id]);
        $lesson=$st->fetch();
      }
    } elseif($chosen_lesson_id){
      $st=$pdo->prepare("SELECT * FROM lesson_sessions WHERE id=? AND class_id=? AND subject_id=?");
      $st->execute([$chosen_lesson_id,$class_id,$subject_id]);
      $lesson=$st->fetch();
      if(!$lesson){ $err='Ausgewählte Stunde ist ungültig.'; }
      else $lesson_id=(int)$lesson['id'];
    }
  }

  $date=($lesson && !empty($lesson['lesson_date'])) ? (string)$lesson['lesson_date'] : ($_POST['event_date'] ?? date('Y-m-d'));
  $reason_id=(int)($_POST['reason_option_id'] ?? 0);
  $impact_id=(int)($_POST['impact_option_id'] ?? 0);

  $social_id=(int)($_POST['social_form_option_id'] ?? 0);
  $phase_id=(int)($_POST['phase_option_id'] ?? 0);
  $hw_id=(int)($_POST['homework_option_id'] ?? 0);

  $reason_text=trim($_POST['reason_text'] ?? '');
  // Bewertungsrelevanz (Issue #4): Voreinstellung "zählt für die Note".
  $assessment_relevance=assessment_relevance_normalize((string)($_POST['assessment_relevance'] ?? 'graded'));

  $sel_student_ids=$_POST['student_ids'] ?? [];
  $sel_criteria_ids=$_POST['criteria_ids'] ?? [];
  $sel_perf_ids=$_POST['performance_option_ids'] ?? [];
  // Kognitiver Fokus (Achse 1) ist eine Pflicht-Einfachauswahl. Die frühere
  // optionale Achse 2 (Arbeits-/Sozialform) wurde entfernt (siehe
  // migrations/2026-10-01_retire_observation_axis2.sql) - sie ist durch die
  // eigenständige "Kompetenz-Beobachtung" abgelöst. Intern wird aus der
  // Einfachauswahl weiterhin die aus group_option_ids[] bekannte Liste
  // zusammengesetzt, damit Presets, Auto-Vorschlag und Speicherung
  // unverändert bleiben - siehe lib/participation_observation_groups.php.
  $sel_axis1_id=(int)($_POST['group_axis1_id'] ?? 0);
  $sel_group_ids=array_values(array_filter([$sel_axis1_id], fn($v)=>$v>0));
  $_POST['group_option_ids']=$sel_group_ids;
  $selected_preset_id=(int)($_POST['preset_id'] ?? 0);
  $preset_name_input=trim((string)($_POST['preset_name'] ?? ''));

  if($simple_entry_mode){
    // Unterrichtskontext (Sozialform/Phase/Hausübung) is shown and saved in
    // simple mode too - only the fachspezifische Detailkriterien stay hidden.
    $sel_criteria_ids = [];
  }

  if($form_action==='apply_preset'){
    $preset=$selected_preset_id>0 ? find_participation_preset($pdo,(int)$u['id'],$selected_preset_id) : null;
    if($preset && (int)$preset['subject_id']!==$subject_id) $preset=null;
    if($selected_preset_id>0 && !$preset){
      $err='Die ausgewählte Vorlage wurde nicht gefunden.';
    } else {
      apply_participation_preset_to_request($preset['payload'] ?? []);
      $reason_id=(int)($_POST['reason_option_id'] ?? 0);
      $impact_id=(int)($_POST['impact_option_id'] ?? 0);
      $social_id=(int)($_POST['social_form_option_id'] ?? 0);
      $phase_id=(int)($_POST['phase_option_id'] ?? 0);
      $hw_id=(int)($_POST['homework_option_id'] ?? 0);
      $reason_text=trim($_POST['reason_text'] ?? '');
      $sel_student_ids=$_POST['student_ids'] ?? [];
      $sel_criteria_ids=$_POST['criteria_ids'] ?? [];
      $sel_perf_ids=$_POST['performance_option_ids'] ?? [];
      $sel_group_ids=$_POST['group_option_ids'] ?? [];
      if(!$sel_group_ids && $preset){
        $preset_reason_label='';
        foreach($reasons as $r){ if((int)$r['id']===$reason_id){ $preset_reason_label=(string)$r['label']; break; } }
        $sel_group_ids=participation_observation_group_ids_from_payload(
          $groups,
          $criteria,
          (array)($preset['payload'] ?? []),
          $preset_reason_label
        );
        $_POST['group_option_ids']=$sel_group_ids;
      }
      $preset_name_input=$preset ? (string)$preset['name'] : '';
      if($preset) $msg='Vorlage angewendet: '.$preset_name_input;
    }
  }

  if($form_action==='save_preset' || $form_action==='update_preset'){
    $update_preset_id=0;
    if($form_action==='update_preset'){
      $existing_preset=$selected_preset_id>0 ? find_participation_preset($pdo,(int)$u['id'],$selected_preset_id) : null;
      if($existing_preset && (int)$existing_preset['subject_id']!==$subject_id) $existing_preset=null;
      if(!$existing_preset){
        $err='Bitte zuerst eine vorhandene Vorlage auswählen.';
      } else {
        $update_preset_id=(int)$existing_preset['id'];
        if($preset_name_input==='') $preset_name_input=(string)$existing_preset['name'];
      }
    }
    if($err===''){
      if($preset_name_input===''){
        $err='Bitte einen Namen für die Vorlage eingeben.';
      } else {
        $payload=participation_preset_payload_from_request($_POST);
        $preset_name_input=participation_preset_name($preset_name_input);
        $selected_preset_id=save_participation_preset($pdo,(int)$u['id'],$subject_id,$preset_name_input,$payload,$update_preset_id);
        $presets=load_participation_presets($pdo,(int)$u['id'],$subject_id);
        $msg=($form_action==='update_preset') ? 'Vorlage aktualisiert: '.$preset_name_input : 'Vorlage gespeichert: '.$preset_name_input;
        app_log('info',($form_action==='update_preset') ? 'participation preset updated' : 'participation preset saved',[
          'teacher_id'=>(int)$u['id'],
          'subject_id'=>$subject_id,
          'preset_id'=>$selected_preset_id,
          'preset_name'=>$preset_name_input,
        ]);
      }
    }
  }

  // resolve labels (snapshot)
  $reason_label='';
  foreach($reasons as $r){ if((int)$r['id']===$reason_id){$reason_label=$r['label'];break;} }
  $impact_label='';
  $impact_kind='';
  foreach($impacts as $r){
    if((int)$r['id']===$impact_id){
      $impact_label=(string)$r['label'];
      // Save the explicitly maintained direction, not a later label interpretation.
      $impact_kind=participation_impact_kind_from_option($r);
      break;
    }
  }
  $sel_group_ids=array_values(array_unique(array_filter(array_map('intval',(array)$sel_group_ids), fn($v)=>$v>0)));

  // Nur Werte übernehmen, die zu dieser Klasse bzw. zu den eigenen/zulässigen
  // Auswahllisten gehören (Schutz gegen manipulierte Formulardaten).
  $sel_student_ids=array_values(array_unique(array_filter(array_map('intval',(array)$sel_student_ids), fn($v)=>$v>0)));
  $allowedOptionIds=static fn(array $rows): array => array_map('intval', array_column($rows,'id'));
  $sel_criteria_ids=array_values(array_intersect(array_map('intval',(array)$sel_criteria_ids), $allowedOptionIds($criteria)));
  $sel_perf_ids=array_values(array_intersect(array_map('intval',(array)$sel_perf_ids), $allowedOptionIds($perfs)));
  $sel_group_ids=array_values(array_intersect($sel_group_ids, $allowedOptionIds($groups)));
  if($social_id && !in_array((int)$social_id, $allowedOptionIds($socials), true)) $social_id=0;
  if($phase_id && !in_array((int)$phase_id, $allowedOptionIds($phases), true)) $phase_id=0;
  if($hw_id && !in_array((int)$hw_id, $allowedOptionIds($homeworks), true)) $hw_id=0;

  if($form_action==='save_entry' && $err===''){
    if(!$sel_student_ids) $err='Bitte mindestens eine/n Schüler:in auswählen.';
    elseif(!class_has_all_students($pdo,$class_id,$sel_student_ids)) $err='Die Auswahl enthält Personen, die nicht zu dieser Klasse gehören. Bitte Seite neu laden.';
    elseif($reason_id && $reason_label==='') $err='Der gewählte Grund ist nicht verfügbar. Bitte neu wählen.';
    elseif($impact_id && $impact_label==='') $err='Der gewählte Eindruck ist nicht verfügbar. Bitte neu wählen.';
    elseif(!$reason_id) $err='Bitte Grund wählen.';
    elseif(!$impact_id) $err='Bitte Eindruck/Relevanz wählen.';
    elseif(!$sel_group_ids) $err='Bitte einen Beobachtungsbereich (kognitiver Fokus) wählen.';
    elseif(!participation_observation_group_selection_conforms($groups,$sel_group_ids)) $err='Bitte genau einen Beobachtungsbereich wählen.';
    elseif($simple_entry_mode && $reason_text==='') $err='Bitte eine kurze Beobachtung eingeben.';
  }

  if($form_action==='save_entry' && $err!==''){
    app_log('warn','participation_new validation failed',[
      'teacher_id'=>(int)$u['id'],
      'class_id'=>$class_id,
      'subject_id'=>$subject_id,
      'lesson_id'=>$lesson_id,
      'err'=>$err,
    ]);
  }

  if($form_action==='save_entry' && $err===''){
    $pdo->beginTransaction();
    try{
      $ins=$pdo->prepare("INSERT INTO participation_events
        (student_id,teacher_id,class_id,subject_id,lesson_id,event_date,reason_option_id,reason_label,impact_option_id,rating,impact_kind,
         social_form_option_id,phase_option_id,homework_option_id,reason_text,assessment_relevance,created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
      $linkC=$pdo->prepare("INSERT IGNORE INTO participation_event_criteria (event_id,criteria_id) VALUES (?,?)");
      $linkO=$pdo->prepare("INSERT IGNORE INTO participation_event_options (event_id,option_id) VALUES (?,?)");

      foreach($sel_student_ids as $sid){
        $ins->execute([
          (int)$sid,(int)$u['id'],$class_id,$subject_id,$lesson_id?:null,$date,
          $reason_id,$reason_label,$impact_id,$impact_label,$impact_kind,
          $social_id?:null,$phase_id?:null,$hw_id?:null,
          $reason_text?:null,$assessment_relevance,now_iso()
        ]);
        $eid=(int)$pdo->lastInsertId();
        foreach($sel_criteria_ids as $cid){ $linkC->execute([$eid,(int)$cid]); }
        foreach($sel_group_ids as $oid){ $linkO->execute([$eid,(int)$oid]); }
        foreach($sel_perf_ids as $oid){ $linkO->execute([$eid,(int)$oid]); }

        // LBV auto-tags (a-e) based on context; editable later in participation_edit.php
        $phase_label=''; foreach($phases as $p){ if((int)$p['id']===$phase_id){$phase_label=$p['label'];break;} }
        $hw_label=''; foreach($homeworks as $hwo){ if((int)$hwo['id']===$hw_id){$hw_label=$hwo['label'];break;} }

        // criteria labels
        $crit_labels=[];
        if($sel_criteria_ids){
          $in='('.implode(',',array_fill(0,count($sel_criteria_ids),'?')).')';
          $stc=$pdo->prepare("SELECT label FROM criteria WHERE id IN $in");
          $stc->execute(array_map('intval',$sel_criteria_ids));
          foreach($stc->fetchAll() as $rr){ $crit_labels[]=$rr['label']; }
        }
        foreach(participation_option_labels_by_ids($groups,$sel_group_ids) as $group_label){ $crit_labels[]=$group_label; }

        $perf_labels=[];
        if($sel_perf_ids){
          $in='('.implode(',',array_fill(0,count($sel_perf_ids),'?')).')';
          $stp=$pdo->prepare("SELECT label FROM participation_options WHERE id IN $in");
          $stp->execute(array_map('intval',$sel_perf_ids));
          foreach($stp->fetchAll() as $rr){ $perf_labels[]=$rr['label']; }
        }

        $tags=lbvo_auto_tags($reason_label,$phase_label,$hw_label,$crit_labels,$perf_labels,'',$reason_text);
        $insT=$pdo->prepare("INSERT IGNORE INTO participation_event_lbvo (event_id,tag,source,created_at) VALUES (?,?, 'auto', ?)");
        foreach($tags as $t){ $insT->execute([$eid,$t,now_iso()]); }
      }

      // Stundeninhalt aus dem Feld „Stunde“ mitspeichern (falls geändert).
      if($lesson_id && array_key_exists('lesson_topic',$_POST)){
        $newTopic=participation_lesson_topic_clean((string)$_POST['lesson_topic']);
        if($newTopic!==trim((string)($lesson['topic'] ?? ''))){
          $pdo->prepare("UPDATE lesson_sessions SET topic=? WHERE id=? AND class_id=? AND subject_id=?")->execute([$newTopic!==''?$newTopic:null,(int)$lesson_id,$class_id,$subject_id]);
        }
      }

      $pdo->commit();
      emit_event('participation_recorded',[
        'class_id'=>$class_id,'subject_id'=>$subject_id,'count'=>count($sel_student_ids),
        'reason'=>$reason_label,'impact'=>$impact_label,'lesson_id'=>$lesson_id?:null
      ]);
      app_log('info','participation_new saved',[
        'teacher_id'=>(int)$u['id'],
        'class_id'=>$class_id,
        'subject_id'=>$subject_id,
        'lesson_id'=>$lesson_id?:null,
        'count'=>count($sel_student_ids),
        'assessment_relevance'=>$assessment_relevance,
      ]);
      $return_query=[
        'class_id'=>$class_id,
        'subject_id'=>$subject_id,
        'saved_count'=>count($sel_student_ids),
      ];
      if($assessment_relevance!=='graded') $return_query['saved_relevance']=$assessment_relevance;
      // Für die nächste Person bleiben Anlass, Beobachtungsbereich,
      // Leistungsart und Unterrichtskontext vorbelegt (gleiche Klasse, gleiches
      // Fach, gleiche Stunde; höchstens 4 Stunden). Eindruck, Beobachtungstext,
      // Kriterien und Schüler:innen werden bewusst nicht übernommen.
      $_SESSION['pn_sticky'][$class_id.':'.$subject_id.':'.(int)$lesson_id]=[
        't'=>time(),
        'reason'=>(int)$reason_id,
        'groups'=>array_values(array_map('intval',(array)$sel_group_ids)),
        'perf'=>array_values(array_map('intval',(array)$sel_perf_ids)),
        'social'=>(int)$social_id,
        'phase'=>(int)$phase_id,
        'homework'=>(int)$hw_id,
      ];
      if($lesson_id) $return_query['lesson_id']=$lesson_id;
      if($slot_map_str!=='') $return_query['slot_map']=$slot_map_str;
      if($notice_code!=='') $return_query['msg']=$notice_code;
      header('Location: '.$bp.'/teacher/participation_new.php?'.http_build_query($return_query));
      exit;
    }catch(Exception $e){
      $pdo->rollBack();
      $err='Fehler beim Speichern: '.$e->getMessage();
      app_log('error','participation_new save failed',[
        'teacher_id'=>(int)$u['id'],
        'class_id'=>$class_id,
        'subject_id'=>$subject_id,
        'lesson_id'=>$lesson_id?:null,
        'ex'=>get_class($e),
        'msg'=>$e->getMessage(),
      ]);
    }
  }
}

// Default checked values (GET prefill OR POST)
$prefill_student_ids = [];
if($pre_student_id) $prefill_student_ids[]=$pre_student_id;
foreach($pre_student_ids as $x){ $prefill_student_ids[]=$x; }
$checked_students = ($_SERVER['REQUEST_METHOD']==='POST') ? array_map('intval',(array)$sel_student_ids) : $prefill_student_ids;
$checked_criteria = ($_SERVER['REQUEST_METHOD']==='POST') ? array_map('intval',(array)$sel_criteria_ids) : [];
$checked_perf     = ($_SERVER['REQUEST_METHOD']==='POST') ? array_map('intval',(array)$sel_perf_ids) : [];
$checked_groups   = ($_SERVER['REQUEST_METHOD']==='POST') ? array_map('intval',(array)$sel_group_ids) : [];
$participation_form_dirty_initial = ($_SERVER['REQUEST_METHOD']==='POST');

// Vorbelegung aus dem letzten gespeicherten Eintrag (siehe Speichern oben).
$pn_sticky_key=$class_id.':'.$subject_id.':'.(int)$lesson_id;
if(isset($_GET['fresh'])) unset($_SESSION['pn_sticky'][$pn_sticky_key]);
$pn_sticky=null;
if($_SERVER['REQUEST_METHOD']!=='POST' && !empty($_SESSION['pn_sticky'][$pn_sticky_key]) && is_array($_SESSION['pn_sticky'][$pn_sticky_key])){
  $pn_candidate=$_SESSION['pn_sticky'][$pn_sticky_key];
  if(time()-(int)($pn_candidate['t'] ?? 0) < 4*3600) $pn_sticky=$pn_candidate;
}
if($pn_sticky){
  $checked_groups=array_map('intval',(array)($pn_sticky['groups'] ?? []));
  $checked_perf=array_map('intval',(array)($pn_sticky['perf'] ?? []));
}
$sel_reason   = $pn_sticky ? (int)($pn_sticky['reason'] ?? 0)   : (int)($_POST['reason_option_id'] ?? 0);
$sel_social   = $pn_sticky ? (int)($pn_sticky['social'] ?? 0)   : (int)($_POST['social_form_option_id'] ?? 0);
$sel_phase    = $pn_sticky ? (int)($pn_sticky['phase'] ?? 0)    : (int)($_POST['phase_option_id'] ?? 0);
$sel_homework = $pn_sticky ? (int)($pn_sticky['homework'] ?? 0) : (int)($_POST['homework_option_id'] ?? 0);
$sel_impact   = (int)($_POST['impact_option_id'] ?? 0);
$lesson_entry_counts_by_lesson = [];
$lesson_ids_for_entry_counts = [];
foreach($recent_lessons as $recent_lesson){
  $recent_lesson_id=(int)($recent_lesson['id'] ?? 0);
  if($recent_lesson_id>0) $lesson_ids_for_entry_counts[$recent_lesson_id]=$recent_lesson_id;
}
if($lesson_id>0) $lesson_ids_for_entry_counts[$lesson_id]=$lesson_id;

if($lesson_ids_for_entry_counts){
  try{
    $placeholders=implode(',', array_fill(0,count($lesson_ids_for_entry_counts),'?'));
    $params=array_values($lesson_ids_for_entry_counts);
    $params[]=$class_id;
    $params[]=$subject_id;
    $params[]=(int)$u['id'];
    $st=$pdo->prepare("SELECT lesson_id, student_id, COUNT(*) AS entry_count
                       FROM participation_events
                       WHERE lesson_id IN ($placeholders) AND class_id=? AND subject_id=? AND teacher_id=?
                       GROUP BY lesson_id, student_id");
    $st->execute($params);
    foreach($st->fetchAll() as $row){
      $row_lesson_id=(int)$row['lesson_id'];
      $row_student_id=(int)$row['student_id'];
      if(!isset($lesson_entry_counts_by_lesson[$row_lesson_id])) $lesson_entry_counts_by_lesson[$row_lesson_id]=[];
      $lesson_entry_counts_by_lesson[$row_lesson_id][$row_student_id]=(int)$row['entry_count'];
    }
  }catch(Throwable $e){
    app_log('warn','participation_new lesson entry count failed',[
      'teacher_id'=>(int)$u['id'],
      'class_id'=>$class_id,
      'subject_id'=>$subject_id,
      'lesson_id'=>$lesson_id,
      'msg'=>$e->getMessage(),
    ]);
    $lesson_entry_counts_by_lesson = [];
  }
}
$lesson_entry_counts_by_student = $lesson_id>0 ? ($lesson_entry_counts_by_lesson[$lesson_id] ?? []) : [];
$has_lesson_entry_counts = count($lesson_entry_counts_by_student)>0;
$compact_forms = compact_entry_forms_enabled($u);
$hours_section_open = $lesson_id>0 || ((string)($_POST['create_lesson'] ?? '') === '1') || (isset($_POST['lesson_id']) && (int)$_POST['lesson_id']>0);
$preset_section_open = $selected_preset_id>0 || $preset_name_input!=='';
$performance_section_open = !empty($checked_perf);
$context_section_open = (int)($_POST['social_form_option_id'] ?? 0)>0
  || (int)($_POST['phase_option_id'] ?? 0)>0
  || (int)($_POST['homework_option_id'] ?? 0)>0
  || trim((string)($_POST['reason_text'] ?? ''))!=='';
$group_section_open = !empty($checked_groups) || $_SERVER['REQUEST_METHOD']==='POST';
$details_section_open = !empty($checked_criteria);
$students_section_open = !empty($checked_students);
$current_reason_id=$sel_reason;
$current_phase_id=$sel_phase;
$current_impact_id=(int)($_POST['impact_option_id'] ?? 0);
$current_suggested_mode=participation_pedagogical_mode_suggestion($reasons,$phases,$current_reason_id,$current_phase_id);
$current_impact_label='';
$current_impact_kind='';
foreach($impacts as $impactOption){
  if((int)($impactOption['id'] ?? 0)===$current_impact_id){
    $current_impact_label=(string)($impactOption['label'] ?? '');
    $current_impact_kind=participation_impact_kind_from_option($impactOption);
    break;
  }
}
$current_hint=participation_pedagogical_hint($current_suggested_mode, $current_impact_kind);
$create_lesson_active = (string)($_POST['create_lesson'] ?? '') === '1';
$event_date_value = (string)($_POST['event_date'] ?? ($lesson['lesson_date'] ?? date('Y-m-d')));
if($lesson && !empty($lesson['lesson_date'])){
  $event_date_value = (string)$lesson['lesson_date'];
} elseif($create_lesson_active && isset($_POST['lesson_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_POST['lesson_date'])){
  $event_date_value = (string)$_POST['lesson_date'];
}
$event_date_locked = ($lesson && !empty($lesson['lesson_date'])) || $create_lesson_active;

render_header('Mitarbeit',$u);

// Neuer Aufbau (Usability-Überarbeitung): zuerst die Person, dann Eindruck,
// Anlass und Beobachtungsbereich als große Antipp-Flächen; alles Seltene
// liegt eingeklappt unter "Details". Am Desktop stehen Sitzplan und Eintrag
// nebeneinander, am Smartphone öffnet sich der Eintrag als Fenster von unten.
// Feldnamen, IDs und die Server-Logik sind unverändert.
$pn_reason_usage=[];
try{
  $st=$pdo->prepare("SELECT reason_option_id, COUNT(*) AS c FROM participation_events WHERE teacher_id=? AND subject_id=? AND reason_option_id IS NOT NULL GROUP BY reason_option_id");
  $st->execute([(int)$u['id'],$subject_id]);
  foreach($st->fetchAll() as $row) $pn_reason_usage[(int)$row['reason_option_id']]=(int)$row['c'];
}catch(Throwable $e){ $pn_reason_usage=[]; }
$pn_reasons=array_values($reasons);
$pn_reason_pos=[]; foreach($pn_reasons as $i=>$o) $pn_reason_pos[(int)$o['id']]=$i;
usort($pn_reasons,function($a,$b) use($pn_reason_usage,$pn_reason_pos){
  $ua=$pn_reason_usage[(int)$a['id']] ?? 0; $ub=$pn_reason_usage[(int)$b['id']] ?? 0;
  if($ua!==$ub) return $ub<=>$ua;
  return ($pn_reason_pos[(int)$a['id']] ?? 0) <=> ($pn_reason_pos[(int)$b['id']] ?? 0);
});
$pn_reason_top=6;
$pn_impact_parts=function(string $label): array {
  if(preg_match('/^(.*?)\s*\(([^()]{1,4})\)\s*$/u',$label,$m)) return [trim($m[2]), trim($m[1])];
  return ['', $label];
};
$pn_short_lesson=function(array $ls): string {
  $d=(string)($ls['lesson_date'] ?? '');
  $txt=$d!=='' ? date('d.m.', strtotime($d)) : '';
  if(!empty($ls['lesson_unit'])) $txt.=' · UE '.$ls['lesson_unit'];
  elseif(!empty($ls['start_time'])) $txt.=' · '.substr((string)$ls['start_time'],0,5);
  if(!empty($ls['room'])) $txt.=' · '.$ls['room'];
  $topic=trim(preg_replace('/\s+/u',' ',(string)($ls['topic'] ?? '')));
  if($topic!==''){
    if(function_exists('mb_strlen') && mb_strlen($topic,'UTF-8')>48) $topic=rtrim(mb_substr($topic,0,46,'UTF-8')).' …';
    $txt.=' · '.$topic;
  }
  return $txt;
};
// Kopfzeile des Felds „Stunde“: Wochentag, Datum, UE/Uhrzeit, Raum (ohne Thema).
$pn_lesson_when=function(array $ls): string {
  $d=(string)($ls['lesson_date'] ?? '');
  $wd=['Mo','Di','Mi','Do','Fr','Sa','So'];
  $txt=$d!=='' ? $wd[(int)date('N', strtotime($d))-1].', '.date('d.m.', strtotime($d)).(date('Y', strtotime($d))!==date('Y') ? date('Y', strtotime($d)) : '') : '';
  if(!empty($ls['lesson_unit'])) $txt.=' · UE '.$ls['lesson_unit'];
  if(!empty($ls['start_time'])){
    $txt.=' · '.substr((string)$ls['start_time'],0,5);
    if(!empty($ls['end_time'])) $txt.='–'.substr((string)$ls['end_time'],0,5);
  }
  if(!empty($ls['room'])) $txt.=' · '.$ls['room'];
  return $txt;
};
$can_delete_lesson=false;
if($lesson_id){
  $st=$pdo->prepare("SELECT COUNT(*) FROM participation_events WHERE lesson_id=?");
  $st->execute([(int)$lesson_id]);
  $can_delete_lesson=((int)$st->fetchColumn()===0);
}
$pn_details_open = $_SERVER['REQUEST_METHOD']==='POST' && ($checked_criteria || $checked_perf || $sel_social || $sel_phase || $sel_homework || $preset_name_input!=='' || ((string)($_POST['create_lesson'] ?? '')==='1'));
$pn_open_sheet = $_SERVER['REQUEST_METHOD']==='POST' && !empty($checked_students);
?>
<div class="grid"><div class="col-12"><div class="card pn-page">
  <?php echo entry_mode_tabs('participation', $bp, (int)$class_id, (int)$subject_id, (int)$lesson_id); ?>

  <?php
    $pn_lbv_html='';
    if(legal_hints_enabled($u)){
      $pn_lbv_html='<details class="pn-lbv"><summary title="'.h(participation_summary_tooltip()).'">'.h(participation_summary_ref()).'</summary><div class="pn-lbv-body">'.participation_summary().'</div></details>';
    }
    $pn_links=[];
    if($lesson_id) $pn_links[]=['Zur Stunde',$bp.'/teacher/lesson.php?lesson_id='.(int)$lesson_id];
    $pn_links[]=['Einträge',$bp.'/teacher/participation_list.php?'.http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id])];
    echo entry_context_header([
      'action'=>$bp.'/teacher/participation_new.php',
      'class'=>$class,'subject'=>$subject,
      'sub'=>$lesson ? $pn_short_lesson($lesson) : ('Ohne Stunde · '.date('d.m.Y', strtotime($event_date_value))),
      'subTitle'=>$lesson ? $lesson_label($lesson) : '',
      'links'=>$pn_links,
      'extraHtml'=>$pn_lbv_html,
      'choices'=>entry_class_subject_choices($pdo,(int)$u['id']),
      'guardAttrs'=>teacher_assignment_guard_attrs($u),
    ]);
  ?>

  <?php if($notice_code==='exists'): ?><div class="flash info">Diese Stunde existiert bereits – du bearbeitest den vorhandenen Slot.</div><?php endif; ?>
  <?php if($notice_code==='multi' && $slot_links): ?>
    <div class="flash info">
      Mehrfach-UE angelegt/gefunden. Schnell wechseln:
      <span style="display:inline-flex;gap:8px;flex-wrap:wrap;margin-left:8px;vertical-align:middle">
        <?php foreach($slot_links as $ue=>$id): ?>
          <a class="btn small <?php echo ((int)$lesson_id===(int)$id)?'':'secondary'; ?>" href="<?php echo h($bp); ?>/teacher/participation_new.php?<?php echo h(http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id,'lesson_id'=>$id,'slot_map'=>$slot_map_str,'msg'=>'multi'])); ?>">UE <?php echo (int)$ue; ?></a>
        <?php endforeach; ?>
      </span>
    </div>
  <?php endif; ?>
  <?php if($msg): ?><div data-entry-toast="<?php echo h($msg); ?>" hidden></div><?php endif; ?>
  <?php if($err): ?><div class="flash error"><?php echo h($err); ?></div><?php endif; ?>

  <form method="post" id="participationForm" class="pn-layout" novalidate data-open-sheet="<?php echo $pn_open_sheet?'1':'0'; ?>" <?php echo dirty_form_attrs($participation_form_dirty_initial); ?>>
    <?php echo csrf_input(); ?>
    <input type="hidden" name="auto_action" id="autoAction" value="">
    <input type="hidden" name="class_id" value="<?php echo (int)$class_id; ?>">
    <input type="hidden" name="subject_id" value="<?php echo (int)$subject_id; ?>">
    <?php if($lesson_id): ?><input type="hidden" name="fixed_lesson_id" value="<?php echo (int)$lesson_id; ?>"><?php endif; ?>

    <!-- ============ Wer? ============ -->
    <section class="pn-students" aria-labelledby="pnStudentsTitle">
      <?php echo entry_picker_head((bool)$seatingPlans); ?>
      <?php if($pick_levels): ?>
        <div class="pn-rated-hint" id="studentAlreadyRatedHint"><span class="pn-done-mark" aria-hidden="true"></span> = in dieser Stunde schon erfasst.</div>
      <?php else: ?>
        <?php echo entry_done_legend('in dieser Stunde'); ?>
      <?php endif; ?>
      <?php if($pick_levels): ?>
        <details class="pn-pick-legend" id="pnPickLegend">
          <summary>
            <span class="pn-pick-legend-title">Wie oft schon dran?</span>
            <span class="pn-pick-legend-scale"><span>selten</span><span class="pn-pick-gradient" aria-hidden="true"></span><span>oft</span></span>
            <span class="pn-pick-legend-more">Erklärung</span>
          </summary>
          <div class="pn-pick-legend-body">
            Die Farbe zeigt, wie oft jemand in dieser Klasse und diesem Fach schon erfasst wurde – verglichen mit dem Klassendurchschnitt, stufenlos von <b>Rot</b> (noch kein oder kaum ein Eintrag) über <b>Gelb</b> (etwa drei Viertel des Durchschnitts) bis <b>Grün</b> (Durchschnitt oder mehr). Liegt der letzte Eintrag mehr als 4 Wochen zurück, rückt die Farbe Richtung Gelb.
            In dieser Stunde schon Erfasste tragen ein <b>Häkchen</b>.
            Ein- und ausblenden unter <a href="<?php echo h($bp); ?>/account.php#account-pref-quick-pick">Einstellungen → Quick-Pick</a>.
          </div>
        </details>
        <script>window.pnPickLevels=<?php echo json_encode($pick_levels, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP); ?>;</script>
      <?php endif; ?>

      <div id="studentListView"<?php echo $seatingPlans?' style="display:none"':''; ?>>
        <input class="input pn-search" id="studentSearch" placeholder="Name suchen …" oninput="filterStudents()" aria-label="Schüler:in suchen">
        <div class="pn-student-grid" id="studentGrid">
          <?php foreach($students as $s): ?>
            <?php
              $sid=(int)$s['id'];
              $lesson_entry_count=(int)($lesson_entry_counts_by_student[$sid] ?? 0);
              $student_already_rated=$lesson_entry_count>0;
            ?>
            <label class="pn-student studentItem <?php echo $student_already_rated?'student-already-rated':''; ?>" data-student-id="<?php echo (int)$sid; ?>" data-name="<?php echo h(strtolower($s['last_name'].' '.$s['first_name'])); ?>">
              <input class="studentCb" id="stu_<?php echo (int)$sid; ?>" type="checkbox" name="student_ids[]" value="<?php echo (int)$sid; ?>" <?php echo in_array($sid,$checked_students,true)?'checked':''; ?>>
              <span class="student-name-label">
                <span class="student-name-text"><?php echo h($s['last_name'].', '.$s['first_name']); ?></span>
                <span class="student-entry-count" style="<?php echo $student_already_rated?'':'display:none'; ?>">(<?php echo $student_already_rated ? (int)$lesson_entry_count : 0; ?>)</span>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div id="studentSeatView"<?php echo $seatingPlans?'':' style="display:none"'; ?>>
        <?php if($seatingPlans): ?>
          <?php if(count($seatingPlans)>1): ?>
            <select class="input pn-plan-select" id="seatingPlanSelect" onchange="switchSeatingPlan(this.value)" aria-label="Sitzplan wählen">
              <?php foreach($seatingPlans as $planRow): ?>
                <option value="<?php echo (int)$planRow['id']; ?>"><?php echo h($planRow['name']); ?> (<?php echo h(seating_plan_size_label($planRow)); ?>)</option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
          <?php foreach($seatingPlans as $planIndex=>$planRow): ?>
            <div class="seatingPlanContainer" data-plan-id="<?php echo (int)$planRow['id']; ?>" style="<?php echo $planIndex===0?'':'display:none'; ?>">
              <?php if(($planRow['layout_type'] ?? 'grid')==='free'): ?>
                <?php $hasFreeSeatingPlan=true; ?>
                <div class="cs-viewwrap" data-cs-view="<?php echo h(json_encode(seating_plan_client_data($planRow))); ?>"></div>
              <?php else: ?>
                <?php echo entry_seat_grid($planRow,'toggleSeatStudent'); ?>
              <?php endif; ?>
              <?php $unplacedForPlan=$unplacedStudentsByPlan[(int)$planRow['id']] ?? []; ?>
              <?php if($unplacedForPlan): ?>
                <div class="pn-subhead">Nicht im Sitzplan</div>
                <div class="pn-chiprow">
                  <?php foreach($unplacedForPlan as $s): ?>
                    <?php $sid=(int)$s['id']; ?>
                    <button type="button" class="seatBox pn-chip" data-student-id="<?php echo (int)$sid; ?>" onclick="toggleSeatStudent(<?php echo (int)$sid; ?>)"><?php echo h($s['last_name'].', '.$s['first_name']); ?></button>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <?php if(!empty($hasFreeSeatingPlan)): ?>
            <link rel="stylesheet" href="<?php echo h($bp); ?>/assets/seating.css?v=<?php echo h(_asset_v('assets/seating.css')); ?>">
            <script src="<?php echo h($bp); ?>/assets/seating_layout.js?v=<?php echo h(_asset_v('assets/seating_layout.js')); ?>"></script>
            <script>
            (function(){
              // Freie Sitzpläne (Sitzplan-Editor) als Grafik aus Sicht des Lehrertischs.
              var csStudents=<?php echo json_encode(seating_plan_client_students($students), JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP); ?>;
              document.querySelectorAll('.cs-viewwrap[data-cs-view]').forEach(function(el){
                var d=JSON.parse(el.getAttribute('data-cs-view'));
                window.CoolSeating.mountView(el,{layout:d.layout,seats:d.seats,students:csStudents,onSeatClick:function(id){ toggleSeatStudent(id); }});
              });
            })();
            </script>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <div class="pn-student-foot">
        <?php if($studentGroups): ?>
          <span class="pn-foot-label">Gruppen:</span>
          <?php foreach($studentGroups as $studentGroup): ?>
            <button type="button" class="pn-chip" title="<?php echo h(trim((string)($studentGroup['note'] ?? '')) !== '' ? (string)$studentGroup['note'] : $studentGroup['name']); ?>" onclick='applyStudentGroup(<?php echo json_encode(array_map("intval",(array)($studentGroup["member_ids"] ?? []))); ?>)'><?php echo h($studentGroup['name']); ?> (<?php echo (int)($studentGroup['member_count'] ?? 0); ?>)</button>
          <?php endforeach; ?>
        <?php endif; ?>
        <button type="button" class="pn-chip pn-chip-quiet" onclick="clearStudentSelection()">Auswahl leeren</button>
        <span class="pn-foot-links">
          <a href="<?php echo h($bp); ?>/teacher/seating_plan.php?<?php echo h(http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id])); ?>"><?php echo $seatingPlans?'Sitzpläne':'Sitzplan anlegen'; ?></a>
          <a href="<?php echo h($bp); ?>/teacher/student_groups.php?<?php echo h(http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id])); ?>">Gruppen</a>
        </span>
      </div>
    </section>

    <!-- ============ Eintrag (Desktop: rechte Spalte, Smartphone: Fenster) ============ -->
    <div class="pn-sheet-backdrop" id="pnBackdrop" hidden></div>
    <section class="pn-entry" id="pnEntry" aria-labelledby="pnEntryTitle">
      <div class="pn-entry-head">
        <div class="pn-entry-head-text">
          <div class="pn-kicker" id="pnEntryTitle">Mitarbeit · zählt für die Note</div>
          <div class="pn-selected" id="pnSelected" aria-live="polite">Noch niemand ausgewählt</div>
        </div>
        <button type="button" class="pn-sheet-close" id="pnSheetClose" aria-label="Schließen">&times;</button>
      </div>

      <div class="pn-entry-body">
        <?php if($pn_sticky): ?>
          <div class="pn-sticky-note">Anlass, Bereich und Kontext wie beim letzten Eintrag. <a href="<?php echo h($bp.'/teacher/participation_new.php?'.http_build_query(array_filter(['class_id'=>$class_id,'subject_id'=>$subject_id,'lesson_id'=>$lesson_id?:null,'fresh'=>1]))); ?>">Zurücksetzen</a></div>
        <?php endif; ?>

        <?php if(!$simple_entry_mode && $presets): ?>
          <div class="pn-presets">
            <span class="pn-presets-label">Vorlage:</span>
            <?php foreach($presets as $preset): ?>
              <button type="button" class="pn-chip pn-chip-sm<?php echo $selected_preset_id===(int)$preset['id']?' is-on':''; ?>" data-preset-id="<?php echo (int)$preset['id']; ?>"><?php echo h($preset['name']); ?></button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <div class="pn-lesson" id="pnLesson" data-tone="blue">
          <?php if($lesson_id && $lesson): ?>
            <input type="hidden" name="event_date" id="eventDateHidden" value="<?php echo h($event_date_value); ?>">
            <div class="pn-lesson-head">
              <span class="pn-lesson-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3.5" y="5" width="17" height="15" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg></span>
              <div class="pn-lesson-when">
                <b><?php echo h($pn_lesson_when($lesson)); ?></b>
                <span><?php echo ($lesson['source'] ?? 'manual')==='webuntis' ? 'Stunde aus WebUntis' : 'Stunde'; ?></span>
              </div>
              <?php if($can_delete_lesson && !$simple_entry_mode): ?>
                <button type="submit" class="pn-lesson-delete" form="pnLessonDeleteForm" onclick="return confirm('Diese Stunde wirklich löschen? Es gibt noch keine Einträge dazu.');">Stunde löschen</button>
              <?php endif; ?>
            </div>
            <?php if(!$simple_entry_mode): ?>
              <div class="pn-lesson-topic">
                <label class="pn-lesson-label" for="pnLessonTopic">Stundeninhalt <span class="pn-optional">optional</span></label>
                <div class="pn-lesson-topic-row">
                  <textarea class="input pn-textarea pn-lesson-topic-input" id="pnLessonTopic" name="lesson_topic" rows="1" data-saved="<?php echo h((string)($lesson['topic'] ?? '')); ?>" placeholder="Was war heute Thema? z. B. Zahlungsverkehr: SEPA-Überweisung"><?php echo h(array_key_exists('lesson_topic',$_POST) ? (string)$_POST['lesson_topic'] : (string)($lesson['topic'] ?? '')); ?></textarea>
                  <button type="button" class="btn secondary small pn-lesson-topic-save" id="pnLessonTopicSave" data-lesson-id="<?php echo (int)$lesson_id; ?>" hidden>Speichern</button>
                </div>
                <div class="pn-small pn-lesson-topic-state" id="pnLessonTopicState" aria-live="polite"></div>
              </div>
            <?php endif; ?>
          <?php else: ?>
            <div class="pn-lesson-grid">
              <div class="pn-lesson-cell">
                <label class="pn-lesson-label" for="eventDate">Datum</label>
                <input class="input" type="date" <?php echo $event_date_locked?'':'name="event_date"'; ?> id="eventDate" value="<?php echo h($event_date_value); ?>" <?php echo $event_date_locked?'disabled aria-disabled="true" data-lesson-locked="1"':''; ?>>
                <input type="hidden" name="event_date" id="eventDateHidden" value="<?php echo h($event_date_value); ?>" <?php echo $event_date_locked?'':'disabled'; ?>>
                <div id="eventDateLockHint" class="pn-small" style="<?php echo $event_date_locked?'':'display:none'; ?>">Datum kommt aus der Stunde.</div>
              </div>
              <?php if(!$simple_entry_mode): ?>
                <div class="pn-lesson-cell pn-lesson-cell-wide">
                  <label class="pn-lesson-label" for="lessonSelect">Stunde</label>
                  <select class="input" name="lesson_id" id="lessonSelect">
                    <option value="0" data-topic="">– ohne Stunde –</option>
                    <?php foreach($recent_lessons as $ls): ?>
                      <?php
                        $txt=$lesson_label($ls);
                        $is_selected = isset($_POST['lesson_id'])
                          ? ((int)$_POST['lesson_id']===(int)$ls['id'])
                          : ($suggested_lesson_id>0 && $suggested_lesson_id===(int)$ls['id']);
                      ?>
                      <option value="<?php echo (int)$ls['id']; ?>" data-date="<?php echo h($ls['lesson_date']); ?>" data-topic="<?php echo h((string)($ls['topic'] ?? '')); ?>" data-subgroup="<?php echo h(strtolower((string)($ls['webuntis_subgroup'] ?? ''))); ?>" <?php echo $is_selected?'selected':''; ?>><?php echo h($txt); ?><?php echo ($ls['source'] ?? 'manual')==='webuntis' ? ' (WebUntis)' : ''; ?></option>
                    <?php endforeach; ?>
                  </select>
                  <?php if($suggested_lesson_id>0 && !isset($_POST['lesson_id'])): ?>
                    <div class="pn-small">Vorschlag: heutige WebUntis-Stunde.</div>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
            <?php if(!$simple_entry_mode): ?>
              <div class="pn-lesson-topic" id="pnLessonTopicWrap" hidden>
                <label class="pn-lesson-label" for="pnLessonTopic">Stundeninhalt <span class="pn-optional">optional</span></label>
                <div class="pn-lesson-topic-row">
                  <textarea class="input pn-textarea pn-lesson-topic-input" id="pnLessonTopic" name="lesson_topic" rows="1" data-saved="" disabled placeholder="Was war heute Thema? z. B. Zahlungsverkehr: SEPA-Überweisung"></textarea>
                  <button type="button" class="btn secondary small pn-lesson-topic-save" id="pnLessonTopicSave" data-lesson-id="0" hidden>Speichern</button>
                </div>
                <div class="pn-small pn-lesson-topic-state" id="pnLessonTopicState" aria-live="polite"></div>
              </div>
              <label class="pn-check pn-lesson-new">
                <input type="checkbox" name="create_lesson" value="1" id="createLessonToggle" <?php echo (isset($_POST['create_lesson']) && (string)$_POST['create_lesson']==='1')?'checked':''; ?>>
                <span>Neue Stunde anlegen</span>
              </label>
              <div id="createLessonFields" class="pn-row3" style="<?php echo (isset($_POST['create_lesson']) && (string)$_POST['create_lesson']==='1')?'':'display:none'; ?>">
                <div><label class="pn-small" for="pnNewLessonDate">Datum</label><input class="input" type="date" id="pnNewLessonDate" name="lesson_date" value="<?php echo h($_POST['lesson_date'] ?? date('Y-m-d')); ?>"></div>
                <div><label class="pn-small" for="lessonUnit">UE</label><input class="input" type="number" min="1" max="12" name="lesson_unit" id="lessonUnit" placeholder="z. B. 3" value="<?php echo h($_POST['lesson_unit'] ?? ''); ?>"><?php if($ue_legend): ?><div class="pn-small"><?php echo h($ue_legend); ?></div><?php endif; ?></div>
                <div><label class="pn-small" for="pnNewLessonTopic">Stundeninhalt</label><input class="input" id="pnNewLessonTopic" name="topic" placeholder="z. B. Arbeitsvertrag" value="<?php echo h($_POST['topic'] ?? ''); ?>"></div>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>

        <div class="pn-field" id="pnFieldImpact" data-tone="green">
          <div class="pn-label" id="pnImpactLabel">Eindruck</div>
          <select class="pn-native" name="impact_option_id" id="impactSelect" aria-labelledby="pnImpactLabel" tabindex="-1">
            <option value="0">Bitte wählen…</option>
            <?php foreach($impacts as $o): ?>
              <?php $impact_kind=participation_impact_kind_from_option($o); ?>
              <option value="<?php echo (int)$o['id']; ?>" data-impact-kind="<?php echo h($impact_kind); ?>" <?php echo $sel_impact===(int)$o['id']?'selected':''; ?>><?php echo h($o['label']); ?></option>
            <?php endforeach; ?>
          </select>
          <div class="pn-impacts" role="radiogroup" aria-labelledby="pnImpactLabel" style="--pn-n:<?php echo max(1,min(6,count($impacts))); ?>">
            <?php foreach($impacts as $o): ?>
              <?php [$sym,$txt]=$pn_impact_parts((string)$o['label']); $kind=participation_impact_kind_from_option($o); ?>
              <button type="button" class="pn-impact pn-choice pn-kind-<?php echo h($kind ?: 'neutral'); ?>" role="radio" aria-checked="<?php echo $sel_impact===(int)$o['id']?'true':'false'; ?>" data-target="impactSelect" data-value="<?php echo (int)$o['id']; ?>">
                <?php if($sym!==''): ?><span class="pn-impact-sym"><?php echo h($sym); ?></span><?php endif; ?>
                <span class="pn-impact-text"><?php echo h($txt); ?></span>
              </button>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="pn-field" id="pnFieldReason" data-tone="sand">
          <div class="pn-label" id="pnReasonLabel">Anlass</div>
          <select class="pn-native" name="reason_option_id" id="reasonSelect" aria-labelledby="pnReasonLabel" tabindex="-1">
            <option value="0">Bitte wählen…</option>
            <?php foreach($reasons as $o): ?>
              <?php
                $suggest_ids=participation_observation_group_ids_from_reason_and_criteria($groups,(string)$o['label'],[],[],2);
                $pedagogical_suggest=participation_reason_mode_normalize((string)($o['pedagogical_hint_mode'] ?? 'auto'));
                if($pedagogical_suggest==='auto'){
                  $pedagogical_suggest=participation_pedagogical_mode_suggestion_from_labels((string)$o['label'], '');
                }
              ?>
              <option value="<?php echo (int)$o['id']; ?>" data-auto-suggest="<?php echo h(implode(',',$suggest_ids)); ?>" data-suggest-mode="<?php echo h($pedagogical_suggest); ?>" <?php echo $sel_reason===(int)$o['id']?'selected':''; ?>><?php echo h($o['label']); ?></option>
            <?php endforeach; ?>
          </select>
          <div class="pn-chiprow pn-reasons" role="radiogroup" aria-labelledby="pnReasonLabel" id="pnReasons">
            <?php foreach($pn_reasons as $i=>$o): ?>
              <button type="button" class="pn-chip pn-choice<?php echo $i>=$pn_reason_top?' pn-extra':''; ?>" role="radio" aria-checked="<?php echo $sel_reason===(int)$o['id']?'true':'false'; ?>" data-target="reasonSelect" data-value="<?php echo (int)$o['id']; ?>"><?php echo h($o['label']); ?></button>
            <?php endforeach; ?>
            <?php if(count($pn_reasons)>$pn_reason_top): ?>
              <button type="button" class="pn-chip pn-chip-more" id="pnReasonsMore" aria-expanded="false">weitere …</button>
            <?php endif; ?>
          </div>
        </div>

        <div id="pedagogicalHintBox" class="pn-hint flash <?php echo $current_hint['level']==='error' ? 'error' : 'info'; ?>"><?php echo h($current_hint['text']); ?></div>

        <details class="pn-details pn-details-optional" id="pnDetails" data-tone="amber" <?php echo ($pn_details_open || $sel_reason>0)?'open':''; ?>>
          <summary>
            <span class="pn-details-title">Details <span class="pn-badge-optional">optional</span></span>
            <span class="pn-details-summary" id="pnDetailsSummary">Leistungsart, Unterricht<?php echo $simple_entry_mode?'':', Kriterien'; ?> – nur ausfüllen, wenn es hilft</span>
          </summary>
          <div class="pn-details-body">
            <div class="pn-dgroup">
              <div class="pn-dlabel">Leistungsart</div>
              <div class="pn-chiprow">
                <?php foreach($perfs as $o): ?>
                  <label class="pn-chip pn-chip-check">
                    <input type="checkbox" name="performance_option_ids[]" value="<?php echo (int)$o['id']; ?>" <?php echo in_array((int)$o['id'],$checked_perf,true)?'checked':''; ?>>
                    <span><?php echo h($o['label']); ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>

            <div class="pn-dgroup">
              <div class="pn-dlabel">Unterricht</div>
              <div class="pn-row3">
                <div>
                  <label class="pn-small" for="pnSocial">Sozialform</label>
                  <select class="input" name="social_form_option_id" id="pnSocial">
                    <option value="0">–</option>
                    <?php foreach($socials as $o): ?>
                      <option value="<?php echo (int)$o['id']; ?>" <?php echo $sel_social===(int)$o['id']?'selected':''; ?>><?php echo h($o['label']); ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <label class="pn-small" for="phaseSelect">Unterrichtsphase</label>
                  <select class="input" name="phase_option_id" id="phaseSelect">
                    <option value="0">–</option>
                    <?php foreach($phases as $o): ?>
                      <?php $phase_suggest=participation_pedagogical_mode_suggestion_from_labels('', (string)$o['label']); ?>
                      <option value="<?php echo (int)$o['id']; ?>" data-suggest-mode="<?php echo h($phase_suggest); ?>" <?php echo $sel_phase===(int)$o['id']?'selected':''; ?>><?php echo h($o['label']); ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <label class="pn-small" for="pnHomework">Hausübung</label>
                  <select class="input" name="homework_option_id" id="pnHomework">
                    <option value="0">–</option>
                    <?php foreach($homeworks as $o): ?>
                      <option value="<?php echo (int)$o['id']; ?>" <?php echo $sel_homework===(int)$o['id']?'selected':''; ?>><?php echo h($o['label']); ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
            </div>

            <?php if(!$simple_entry_mode): ?>
              <div class="pn-dgroup">
                <div class="pn-dlabel">Kriterien <span class="pn-optional">nur wenn dir konkret etwas aufgefallen ist</span></div>
                <?php if(!$criteria): ?>
                  <div class="pn-small">Noch keine Kriterien vorhanden. <a href="<?php echo h($bp); ?>/teacher/criteria.php">Kriterien anlegen</a></div>
                <?php else: ?>
                  <div class="criteria-chip-row" id="criteriaQuickChips">
                    <?php foreach($criteriaQuick as $c): ?>
                      <label class="criteria-chip">
                        <input class="criteria-chip-input" type="checkbox" name="criteria_ids[]" value="<?php echo (int)$c['id']; ?>" data-criteria-id="<?php echo (int)$c['id']; ?>" <?php echo in_array((int)$c['id'],$checked_criteria,true)?'checked':''; ?>>
                        <span class="criteria-chip-face"><?php echo h($c['label']); ?><span class="criteria-chip-count" data-criteria-count-for="<?php echo (int)$c['id']; ?>"></span></span>
                      </label>
                    <?php endforeach; ?>
                  </div>
                  <?php if($criteriaMore): ?>
                    <details class="more-criteria">
                      <summary>+ weitere Kriterien</summary>
                      <div class="criteria-chip-row" id="criteriaMoreChips" style="margin-top:8px">
                        <?php foreach($criteriaMore as $c): ?>
                          <label class="criteria-chip">
                            <input class="criteria-chip-input" type="checkbox" name="criteria_ids[]" value="<?php echo (int)$c['id']; ?>" data-criteria-id="<?php echo (int)$c['id']; ?>" <?php echo in_array((int)$c['id'],$checked_criteria,true)?'checked':''; ?>>
                            <span class="criteria-chip-face"><?php echo h($c['label']); ?><span class="criteria-chip-count" data-criteria-count-for="<?php echo (int)$c['id']; ?>"></span></span>
                          </label>
                        <?php endforeach; ?>
                      </div>
                    </details>
                  <?php endif; ?>
                  <div class="pn-small" id="criteriaCountHint"></div>
                <?php endif; ?>
              </div>

              <div class="pn-dgroup">
                <select class="pn-native" name="preset_id" id="presetSelect" tabindex="-1" aria-label="Vorlage">
                  <option value="0">– keine –</option>
                  <?php foreach($presets as $preset): ?>
                    <option value="<?php echo (int)$preset['id']; ?>" <?php echo $selected_preset_id===(int)$preset['id']?'selected':''; ?>><?php echo h($preset['name']); ?></option>
                  <?php endforeach; ?>
                </select>
                <details class="pn-subdetails"<?php echo $preset_name_input!==''?' open':''; ?>>
                  <summary>Aktuelle Auswahl als Vorlage speichern …</summary>
                  <div class="pn-small">Eine Vorlage merkt sich Anlass, Eindruck, Bereich, Leistungsart, Unterricht, kurze Beobachtung und Kriterien – nicht Stunde, Datum und Personen. Vorlagen gelten je Fach.</div>
                  <div class="pn-preset-save">
                    <input class="input" name="preset_name" value="<?php echo h($preset_name_input); ?>" maxlength="120" placeholder="Name, z. B. Hausübungskontrolle" aria-label="Name der Vorlage">
                    <button class="btn secondary" name="action" value="save_preset" formnovalidate>Als Vorlage speichern</button>
                    <?php if($selected_preset_id>0): ?>
                      <button class="btn secondary" name="action" value="update_preset" formnovalidate title="Überschreibt die ausgewählte Vorlage mit der aktuellen Auswahl.">Vorlage aktualisieren</button>
                    <?php endif; ?>
                  </div>
                </details>
              </div>
            <?php endif; ?>

            <div class="pn-small pn-details-links">
              Bezeichnungen anpassen: <a href="<?php echo h($bp); ?>/teacher/options.php?type=reason&amp;subject_id=<?php echo (int)$subject_id; ?>">Picklisten</a>
              <?php if(!$simple_entry_mode): ?> · <a href="<?php echo h($bp); ?>/teacher/criteria.php">Kriterien</a> · <a href="<?php echo h($bp); ?>/teacher/criteria_profile.php?<?php echo h(http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id])); ?>">Kriterien-Profil</a><?php endif; ?>
              · <a href="<?php echo h($bp); ?>/account.php#account-pref-simple-participation"><?php echo $simple_entry_mode?'Vereinfachte Eingabe ist aktiv':'Vereinfachte Eingabe'; ?></a>
            </div>
          </div>
        </details>

        <div class="pn-field" id="pnFieldGroup" data-tone="teal">
          <div class="pn-label" id="pnGroupLabel">Beobachtungsbereich
            <details class="pn-info"><summary aria-label="Erklärung zum Beobachtungsbereich">?</summary>
              <div class="pn-info-body">Kognitiver Schwerpunkt der Beobachtung, angelehnt an Bloom: Verstehen/Erfassen = Erinnern &amp; Verstehen · Anwenden/Transfer = Anwenden &amp; Analysieren · Argumentieren/Erklären = Bewerten · Gestalten/Eigene Lösung = Erschaffen. Methoden-, Sozial- und Selbstkompetenz erfasst du über „Kompetenz“ oben.</div>
            </details>
          </div>
          <div class="pn-groups" role="radiogroup" aria-labelledby="pnGroupLabel">
            <?php foreach($groupsAxis1 as $o): $oid=(int)$o['id']; $inputId='obs_axis1_'.$oid; ?>
              <div class="axis-btn-item">
                <input class="groupAxisRadio axis-btn-input" type="radio" id="<?php echo h($inputId); ?>" name="group_axis1_id" value="<?php echo (int)$oid; ?>" <?php echo in_array($oid,$checked_groups,true)?'checked':''; ?>>
                <label class="axis-btn pn-group-btn" for="<?php echo h($inputId); ?>"><?php echo h($o['label']); ?></label>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="pn-field" data-tone="slate">
          <label class="pn-label" for="pnReasonText">Kurze Beobachtung<?php echo $simple_entry_mode?'':' <span class="pn-optional">(optional)</span>'; ?></label>
          <textarea class="input pn-textarea" id="pnReasonText" name="reason_text" rows="2" oninput="this.style.height='auto';this.style.height=(this.scrollHeight+2)+'px'" <?php echo $simple_entry_mode?'data-required="1"':''; ?> placeholder="z. B. Fachbegriffe sicher verwendet"><?php echo h($_POST['reason_text'] ?? ''); ?></textarea>
        </div>

      </div>

      <div class="pn-error" id="pnError" role="alert" hidden></div>
      <div class="participation-save-bar pn-savebar">
        <?php echo assessment_relevance_control($assessment_relevance, 'prRelevance'); ?>
        <div class="participation-save-actions">
          <button class="btn" name="action" value="save_entry" id="participationSaveBtn" data-label-graded="Speichern" data-label-formative="Als Lernrückmeldung speichern" data-label-private="Als private Notiz speichern"><?php
            echo h($assessment_relevance==='formative' ? 'Als Lernrückmeldung speichern' : ($assessment_relevance==='private' ? 'Als private Notiz speichern' : 'Speichern'));
          ?></button>
        </div>
      </div>
    </section>

    <div class="pn-mobilebar" id="pnMobileBar" hidden>
      <span class="pn-mobilebar-text" id="pnMobileBarText">0 ausgewählt</span>
      <button type="button" class="btn pn-mobilebar-go" id="pnMobileBarGo">Erfassen</button>
    </div>
  </form>

  <?php if($lesson_id && $lesson && $can_delete_lesson): ?>
    <form method="post" id="pnLessonDeleteForm" action="<?php echo h($bp); ?>/teacher/lesson_delete.php" hidden>
      <?php echo csrf_input(); ?>
      <input type="hidden" name="lesson_id" value="<?php echo (int)$lesson_id; ?>">
      <input type="hidden" name="return" value="<?php echo h($bp.'/teacher/participation_new.php?'.http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id,'msg'=>'lesson_deleted'])); ?>">
    </form>
  <?php endif; ?>

  <script src="<?php echo h($bp); ?>/assets/entry_ui.js?v=<?php echo h(_asset_v('assets/entry_ui.js')); ?>"></script>
  <script>
  const lessonEntryCountsByLesson = <?php echo json_encode($lesson_entry_counts_by_lesson, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>;
  const fixedLessonId = <?php echo (int)$lesson_id; ?>;
  const fixedLessonSubgroup = <?php echo json_encode($lesson ? strtolower((string)($lesson['webuntis_subgroup'] ?? '')) : '', JSON_UNESCAPED_UNICODE); ?>;
  const subgroupMemberIds = <?php echo json_encode($subgroup_member_ids, JSON_UNESCAPED_UNICODE); ?>;
  // Je Schueler:in, wie oft jedes Kriterium bei genau dieser Person bereits
  // verwendet wurde (siehe lib/participation_presets.php
  // participation_criteria_counts_by_student()). Treibt die Chip-Anzahl in
  // der "Kriterien"-Kachel: bei genau einer ausgewaehlten Person zeigt der
  // Chip ihre bisherige Anzahl statt einer irrefuehrenden Gesamtzahl ueber
  // alle Schueler:innen.
  const criteriaCountsByStudent = <?php echo json_encode($criteriaCountsByStudent, JSON_UNESCAPED_UNICODE); ?>;

  function updateCriteriaChipCounts(){
    const chips = document.querySelectorAll('.criteria-chip-count');
    if(!chips.length) return;
    const checkedIds = Array.from(document.querySelectorAll('.studentCb:checked')).map(cb => cb.value);
    const hint = document.getElementById('criteriaCountHint');

    if(checkedIds.length === 1){
      const counts = criteriaCountsByStudent[checkedIds[0]] || {};
      chips.forEach(el=>{
        const cid = el.getAttribute('data-criteria-count-for');
        const c = parseInt(counts[cid] || 0, 10);
        el.textContent = ' · ' + c + 'x bisher';
        el.style.display = '';
      });
      const nameEl = document.querySelector('.studentItem[data-student-id="'+checkedIds[0]+'"] .student-name-text');
      if(hint) hint.textContent = nameEl ? ('Anzahl = bisher bei ' + nameEl.textContent.trim() + ' erfasste Nennungen dieses Kriteriums.') : '';
    } else {
      chips.forEach(el=>{ el.textContent=''; el.style.display='none'; });
      if(hint){
        hint.textContent = checkedIds.length === 0
          ? 'Wähle unten eine Person aus, um zu sehen, wie oft ein Kriterium bei ihr bereits erfasst wurde.'
          : 'Bei mehreren ausgewählten Personen wird keine individuelle Anzahl angezeigt – die Auswahl oben gilt für alle markierten Personen gleichermaßen.';
      }
    }
  }

  function applyLessonSubgroupGroup(){
    let subgroup = fixedLessonSubgroup;
    if(!fixedLessonId){
      const sel=document.getElementById('lessonSelect');
      if(sel && parseInt(sel.value || '0', 10) > 0){
        const opt=sel.options[sel.selectedIndex];
        subgroup = opt ? (opt.getAttribute('data-subgroup') || '') : '';
      } else {
        subgroup = '';
      }
    }
    if(subgroup && subgroupMemberIds[subgroup]){
      applyStudentGroup(subgroupMemberIds[subgroup]);
    }
  }

  function updateAlreadyRatedStudents(){
    const sel=document.getElementById('lessonSelect');
    const activeLessonId = fixedLessonId || (sel ? parseInt(sel.value || '0', 10) : 0);
    const counts = activeLessonId ? (lessonEntryCountsByLesson[String(activeLessonId)] || {}) : {};
    let hasCounts=false;
    document.querySelectorAll('.studentItem').forEach(el=>{
      const sid=el.getAttribute('data-student-id') || '';
      const count=parseInt(counts[sid] || 0, 10);
      const badge=el.querySelector('.student-entry-count');
      if(count>0){
        el.classList.add('student-already-rated');
        if(badge){
          badge.textContent='('+count+')';
          badge.style.display='';
        }
        hasCounts=true;
      }else{
        el.classList.remove('student-already-rated');
        if(badge){
          badge.textContent='(0)';
          badge.style.display='none';
        }
      }
    });
    const hint=document.getElementById('studentAlreadyRatedHint');
    if(hint) hint.style.display = hasCounts ? '' : 'none';
    syncSeatHighlights();
  }

  function setStudentView(view){
    const listView=document.getElementById('studentListView');
    const seatView=document.getElementById('studentSeatView');
    const listBtn=document.getElementById('studentViewListBtn');
    const seatBtn=document.getElementById('studentViewSeatBtn');
    if(!listView || !seatView) return;
    const showSeat = (view === 'seat');
    listView.style.display = showSeat ? 'none' : '';
    seatView.style.display = showSeat ? '' : 'none';
    if(listBtn) listBtn.setAttribute('aria-pressed', showSeat ? 'false' : 'true');
    if(seatBtn) seatBtn.setAttribute('aria-pressed', showSeat ? 'true' : 'false');
    if(showSeat) syncSeatHighlights();
  }

  // Quick-Pick-Farbskala: Liste, Raster- und freier Sitzplan werden dezent
  // eingefärbt (Farbton --pick-h: 0 = rot, 60 = gelb, 120 = grün; Gestaltung
  // in assets/app.css unter .pn-heat).
  (function decoratePickLevels(){
    const levels = window.pnPickLevels || null;
    if(!levels) return;
    document.querySelectorAll('.pn-students [data-student-id]').forEach(function(el){
      const info = levels[el.getAttribute('data-student-id')];
      if(!info) return;
      const word = info.h < 40 ? 'selten dran' : (info.h < 85 ? 'etwas weniger dran' : 'oft dran');
      el.classList.add('pn-heat');
      el.style.setProperty('--pick-h', String(info.h));
      if(el instanceof SVGElement){
        let t = el.querySelector('title');
        if(!t){ t = document.createElementNS('http://www.w3.org/2000/svg','title'); el.insertBefore(t, el.firstChild); }
        t.textContent = word + ' (' + info.text + ')';
      } else {
        el.title = word + ' (' + info.text + ')';
        if(!el.querySelector('.pn-heat-sr')){
          const sr = document.createElement('span');
          sr.className = 'pn-heat-sr';
          sr.textContent = ', ' + word;
          (el.querySelector('.student-name-label') || el).appendChild(sr);
        }
      }
    });
  })();

  function toggleSeatStudent(id){
    toggleStudent(id);
  }

  function switchSeatingPlan(planId){
    document.querySelectorAll('.seatingPlanContainer').forEach(el=>{
      el.style.display = (el.getAttribute('data-plan-id') === String(planId)) ? '' : 'none';
    });
    syncSeatHighlights();
  }

  function syncSeatHighlights(){
    // Zustand über Klassen (Gestaltung in assets/app.css, .pn-seat/.pn-chip):
    // is-selected = ausgewählt, is-rated = in dieser Stunde schon erfasst.
    document.querySelectorAll('.seatBox').forEach(el=>{
      const sid=el.getAttribute('data-student-id') || '';
      const cb=document.getElementById('stu_'+sid);
      const selected = !!(cb && cb.checked);
      const item = cb ? cb.closest('.studentItem') : null;
      const alreadyRated = !!(item && item.classList.contains('student-already-rated'));
      el.classList.toggle('is-selected', selected);
      el.classList.toggle('is-rated', !selected && alreadyRated);
      el.classList.toggle('pn-done', alreadyRated);
      el.setAttribute('aria-pressed', selected ? 'true' : 'false');
      const countEl = el.querySelector('.pn-seat-count');
      if(countEl){
        const badge = item ? item.querySelector('.student-entry-count') : null;
        const n = badge && badge.style.display !== 'none' ? parseInt((badge.textContent||'').replace(/\D/g,''),10) : 0;
        countEl.textContent = n>0 ? (n===1 ? '✓ heute' : '✓ '+n+'× heute') : '';
      }
    });
    // Freie Sitzpläne (SVG, assets/seating_layout.js): Zustand über Klassen.
    document.querySelectorAll('.cs-seat[data-student-id]').forEach(el=>{
      const cb=document.getElementById('stu_'+el.getAttribute('data-student-id'));
      const selected = !!(cb && cb.checked);
      const alreadyRated = !!(cb && cb.closest('.studentItem') && cb.closest('.studentItem').classList.contains('student-already-rated'));
      el.classList.toggle('cs-on', selected);
      el.classList.toggle('cs-rated', !selected && alreadyRated);
      // Häkchen „in dieser Stunde schon erfasst“ (bleibt auch bei Auswahl sichtbar).
      if(alreadyRated && !el.querySelector('.pn-done-badge')){
        const ns='http://www.w3.org/2000/svg', rect=el.querySelector('rect');
        const w = rect ? parseFloat(rect.getAttribute('width')) : 72;
        const hh = rect ? parseFloat(rect.getAttribute('height')) : 30;
        const g=document.createElementNS(ns,'g');
        g.setAttribute('class','pn-done-badge');
        g.setAttribute('transform','translate('+(w/2-3)+' '+(-hh/2+3)+')');
        g.innerHTML='<circle r="7.5"/><path d="M-3.4 0.2 L-1 2.6 L3.6 -2.2"/>';
        el.appendChild(g);
      }
      el.classList.toggle('pn-done', alreadyRated);
    });
  }

  function filterStudents(){
    const q=(document.getElementById('studentSearch').value||'').toLowerCase().trim();
    document.querySelectorAll('.studentItem').forEach(el=>{
      const name=(el.getAttribute('data-name')||'');
      el.style.display = (!q || name.includes(q)) ? '' : 'none';
    });
  }
  // Auswahl wie in Lernrückmeldung und Kompetenz (assets/entry_ui.js):
  // ohne "Mehrere" ersetzt ein Tipp die Auswahl, mit "Mehrere" schaltet er um.
  function selectedStudentSet(){
    return new Set(Array.from(document.querySelectorAll('.studentCb:checked')).map(cb=>cb.value));
  }
  function applyStudentSet(set){
    document.querySelectorAll('.studentCb').forEach(cb=>{ cb.checked=set.has(cb.value); });
    syncSeatHighlights();
    updateCriteriaChipCounts();
  }
  function toggleStudent(id){
    const set=selectedStudentSet();
    const added=window.EntryUI ? window.EntryUI.pick(set,id) : (set.has(String(id)) ? (set.delete(String(id)),'') : (set.add(String(id)),String(id)));
    applyStudentSet(set);
    if(window.pnSelectionChanged) window.pnSelectionChanged(added);
  }
  function applyStudentGroup(ids){
    if(window.EntryUI && (ids||[]).length>1) window.EntryUI.setMulti(true);
    const selected=new Set((ids||[]).map(v=>String(parseInt(v,10))).filter(v=>v!=='NaN' && v!=='0'));
    applyStudentSet(selected);
    if(window.pnSelectionChanged) window.pnSelectionChanged('', true);
  }
  function clearStudentSelection(){
    applyStudentSet(new Set());
    if(window.pnSelectionChanged) window.pnSelectionChanged('', true);
  }
  function autoApplyPreset(){
    const form=document.getElementById('participationForm');
    const action=document.getElementById('autoAction');
    if(!form || !action) return;
    action.value='apply_preset';
    if(window.CoolGradesDirtyForms && typeof window.CoolGradesDirtyForms.suppressNextNavigation === 'function'){
      window.CoolGradesDirtyForms.suppressNextNavigation();
    }
    form.submit();
  }

  function selectedGroupRadios(){
    return Array.from(document.querySelectorAll('.groupAxisRadio:checked')).filter(r=>parseInt(r.value,10)>0);
  }

  function suggestedPedagogicalMode(){
    const reason=document.getElementById('reasonSelect');
    const phase=document.getElementById('phaseSelect');
    let suggested='formative';
    if(reason){
      const opt=reason.options[reason.selectedIndex];
      suggested=((opt && opt.getAttribute('data-suggest-mode')) || suggested);
    }
    if(phase){
      const opt=phase.options[phase.selectedIndex];
      const phaseSuggested=(opt && opt.getAttribute('data-suggest-mode')) || '';
      if(phaseSuggested){
        suggested=phaseSuggested;
      }
    }
    return suggested === 'summative' ? 'summative' : 'formative';
  }

  function updatePedagogicalHint(){
    const suggested=suggestedPedagogicalMode();
    const reason=document.getElementById('reasonSelect');
    const phase=document.getElementById('phaseSelect');
    const impact=document.getElementById('impactSelect');
    const box=document.getElementById('pedagogicalHintBox');
    if(!box) return;
    const hasSignal=(reason && parseInt(reason.value||'0',10)>0) || (phase && parseInt(phase.value||'0',10)>0);
    if(!hasSignal){
      box.style.display='none';
      return;
    }
    let impactKind='';
    if(impact){
      const opt=impact.options[impact.selectedIndex];
      impactKind=(opt && opt.getAttribute('data-impact-kind')) || '';
    }
    box.style.display='';
    if(suggested === 'summative'){
      box.className='flash info';
      box.innerHTML='Eher <strong>bilanzierende</strong> Situation – ein negativer Eindruck ist hier möglich.'+relevanceHintAddon(false);
      return;
    }
    if(impactKind === 'negative'){
      box.className='flash error';
      box.innerHTML='Eher <strong>lernbegleitende</strong> Situation – hier besser <strong>keinen negativen</strong> Eindruck erfassen.'+relevanceHintAddon(true);
      return;
    }
    box.className='flash info';
    box.innerHTML='Eher <strong>lernbegleitende</strong> Situation – hier besser keinen negativen Eindruck erfassen.'+relevanceHintAddon(true);
  }

  // Der Hinweis schlägt nur vor; umgestellt wird ausschließlich durch die
  // Lehrkraft (Auswahl "Wirkung auf die Note" unten, Issue #4).
  function currentRelevance(){
    const r=document.querySelector('#participationForm .relevance-input:checked');
    return r ? r.value : 'graded';
  }
  function relevanceHintAddon(formativeSituation){
    const rel=currentRelevance();
    if(rel==='formative') return '<div class="hint-relevance">Gekennzeichnet als <b>Lernrückmeldung</b> – zählt nicht für die Note.</div>';
    if(rel==='private') return '<div class="hint-relevance">Gekennzeichnet als <b>private Notiz</b> – zählt nicht für die Note.</div>';
    if(!formativeSituation) return '';
    return '<div class="hint-relevance">Soll er nicht zählen? <button type="button" class="linklike" data-set-relevance="formative">Als Lernrückmeldung kennzeichnen</button></div>';
  }
  document.addEventListener('click', function(ev){
    const b=ev.target.closest('[data-set-relevance]');
    if(!b) return;
    const input=document.querySelector('#participationForm .relevance-input[value="'+b.getAttribute('data-set-relevance')+'"]');
    if(input){
      input.checked=true;
      input.dispatchEvent(new Event('change',{bubbles:true}));
      const bar=document.querySelector('.pn-savebar');
      if(bar){
        bar.classList.remove('relevance-flash'); void bar.offsetWidth; bar.classList.add('relevance-flash');
      }
    }
  });
  document.addEventListener('cg:relevancechange', function(){ updatePedagogicalHint(); });

  function applyReasonSuggestion(force){
    const reason=document.getElementById('reasonSelect');
    const radios=Array.from(document.querySelectorAll('.groupAxisRadio'));
    if(!reason || !radios.length) return;
    if(!force && selectedGroupRadios().length>0) return;
    const opt=reason.options[reason.selectedIndex];
    const ids=((opt && opt.getAttribute('data-auto-suggest')) || '')
      .split(',')
      .map(v=>parseInt(v,10))
      .filter(v=>Number.isInteger(v) && v>0);
    // Hoechstens ein Radio auf einmal markiert - der Server liefert im
    // Auto-Vorschlag bereits maximal eine ID (siehe
    // participation_observation_group_ids_from_scores), daher reicht es, das
    // vorgeschlagene Radio direkt zu markieren.
    radios.forEach(r=>{
      if(ids.includes(parseInt(r.value,10))) r.checked=true;
    });
  }

  (function(){
    const reason=document.getElementById('reasonSelect');
    if(reason){
      reason.addEventListener('change', ()=>{
        applyReasonSuggestion(true);
        updatePedagogicalHint();
      });
      applyReasonSuggestion(false);
    }
    const phase=document.getElementById('phaseSelect');
    if(phase){
      phase.addEventListener('change', updatePedagogicalHint);
    }
    const impact=document.getElementById('impactSelect');
    if(impact) impact.addEventListener('change', updatePedagogicalHint);
    updatePedagogicalHint();
    // Die Radiogruppe ist als "required" markiert (mindestens einer noetig) -
    // eine zusaetzliche JS-Pruefung ist fuer die Auswahl selbst nicht noetig.
    // Die Preset-Buttons tragen weiterhin formnovalidate und sind davon
    // nicht betroffen.
  })();

  // Lesson helpers
  (function(){
    const toggle=document.getElementById('createLessonToggle');
    const fields=document.getElementById('createLessonFields');
    const sel=document.getElementById('lessonSelect');
    const eventDate=document.getElementById('eventDate');
    const eventDateHidden=document.getElementById('eventDateHidden');
    const eventDateLockHint=document.getElementById('eventDateLockHint');
    const lessonUnit=document.getElementById('lessonUnit');
    const lessonDateInput=document.querySelector('input[name="lesson_date"]');

    function setCreateLessonEnabled(on){
      if(!lessonUnit) return;
      // Prevent hidden required fields from blocking submit: disable when not used
      lessonUnit.disabled = !on;
      lessonUnit.required = !!on;
      const d = lessonDateInput;
      if(d) d.disabled = !on;
      const t = document.querySelector('input[name="topic"]');
      if(t) t.disabled = !on;
    }

    function setEventDateLocked(locked, dateValue){
      if(!eventDate) return;
      if(dateValue) eventDate.value = dateValue;
      if(eventDateHidden) eventDateHidden.value = eventDate.value;
      if(locked){
        eventDate.removeAttribute('name');
        eventDate.disabled = true;
        eventDate.setAttribute('aria-disabled', 'true');
        if(eventDateHidden) eventDateHidden.disabled = false;
      } else {
        eventDate.name = 'event_date';
        eventDate.disabled = false;
        eventDate.removeAttribute('aria-disabled');
        if(eventDateHidden) eventDateHidden.disabled = true;
      }
      eventDate.style.background = locked ? '#f1f5f9' : '';
      eventDate.style.cursor = locked ? 'not-allowed' : '';
      if(eventDateLockHint) eventDateLockHint.style.display = locked ? '' : 'none';
    }

    function selectedLessonDate(){
      if(!sel || parseInt(sel.value || '0', 10) <= 0) return '';
      const opt = sel.options[sel.selectedIndex];
      return opt ? (opt.getAttribute('data-date') || '') : '';
    }

    function syncEventDateFromLessonContext(){
      if(!eventDate) return;
      if(toggle && toggle.checked){
        setEventDateLocked(true, lessonDateInput ? lessonDateInput.value : '');
        return;
      }
      const d = selectedLessonDate();
      if(d){
        setEventDateLocked(true, d);
        return;
      }
      if(eventDate.getAttribute('data-lesson-locked') === '1'){
        setEventDateLocked(true, eventDate.value);
        return;
      }
      setEventDateLocked(false, '');
    }

    if(toggle && fields){
      toggle.addEventListener('change', ()=>{
        fields.style.display = toggle.checked ? '' : 'none';
        if(toggle.checked && sel){ sel.value='0'; }
        setCreateLessonEnabled(toggle.checked);
        syncEventDateFromLessonContext();
      });
      // init
      setCreateLessonEnabled(toggle.checked);
    }

    if(sel && eventDate){
      sel.addEventListener('change', ()=>{
        syncEventDateFromLessonContext();
        updateAlreadyRatedStudents();
        applyLessonSubgroupGroup();
      });
    }
    if(lessonDateInput){
      lessonDateInput.addEventListener('input', syncEventDateFromLessonContext);
      lessonDateInput.addEventListener('change', syncEventDateFromLessonContext);
    }
    syncEventDateFromLessonContext();
    updateAlreadyRatedStudents();
    applyLessonSubgroupGroup();

    document.querySelectorAll('.studentCb').forEach(cb=>{
      cb.addEventListener('change', updateCriteriaChipCounts);
    });
    updateCriteriaChipCounts();
    syncSeatHighlights();
  })();
  </script>

  <script>
  // Neuer Aufbau der Erfassung: Antipp-Flächen für Eindruck und Anlass,
  // Auswahlmodus "Mehrere", Eintrag als Fenster am Smartphone, eigene
  // Pflichtfeld-Prüfung (das Formular hat novalidate, weil die versteckten
  // Auswahllisten sonst die Browser-Prüfung blockieren würden).
  (function(){
    const form=document.getElementById('participationForm');
    if(!form) return;
    const entry=document.getElementById('pnEntry');
    const selectedEl=document.getElementById('pnSelected');
    const errorEl=document.getElementById('pnError');

    const checkedIds=()=>Array.from(document.querySelectorAll('.studentCb:checked')).map(cb=>cb.value);
    function nameOf(id){
      const el=document.querySelector('.studentItem[data-student-id="'+id+'"] .student-name-text');
      return el ? el.textContent.trim() : '';
    }

    /* ---------- Antipp-Flächen ↔ versteckte Auswahllisten ---------- */
    function syncChoices(targetId){
      const sel=document.getElementById(targetId);
      if(!sel) return;
      document.querySelectorAll('.pn-choice[data-target="'+targetId+'"]').forEach(b=>{
        const on=b.getAttribute('data-value')===String(sel.value);
        b.setAttribute('aria-checked', on?'true':'false');
        b.classList.toggle('is-on', on);
        if(on && b.classList.contains('pn-extra')) b.classList.add('pn-extra-shown');
      });
    }
    document.querySelectorAll('.pn-choice').forEach(b=>{
      b.addEventListener('click', ()=>{
        const sel=document.getElementById(b.getAttribute('data-target'));
        if(!sel) return;
        const v=b.getAttribute('data-value');
        sel.value = (sel.value===v && sel.id==='reasonSelect') ? sel.value : v;
        sel.dispatchEvent(new Event('change',{bubbles:true}));
        clearFieldError(b.closest('.pn-field'));
      });
    });
    ['impactSelect','reasonSelect'].forEach(id=>{
      const sel=document.getElementById(id);
      if(sel){ sel.addEventListener('change', ()=>syncChoices(id)); syncChoices(id); }
    });
    const more=document.getElementById('pnReasonsMore');
    if(more){
      more.addEventListener('click', ()=>{
        const open=!document.getElementById('pnReasons').classList.contains('show-all');
        document.getElementById('pnReasons').classList.toggle('show-all', open);
        more.setAttribute('aria-expanded', open?'true':'false');
        more.textContent = open ? 'weniger' : 'weitere …';
      });
    }
    document.querySelectorAll('.groupAxisRadio').forEach(r=>r.addEventListener('change', ()=>clearFieldError(r.closest('.pn-field'))));

    /* ---------- Vorlagen ---------- */
    document.querySelectorAll('[data-preset-id]').forEach(b=>{
      b.addEventListener('click', ()=>{
        const sel=document.getElementById('presetSelect');
        if(!sel) return;
        sel.value=b.getAttribute('data-preset-id');
        if(typeof autoApplyPreset==='function') autoApplyPreset();
      });
    });

    /* ---------- Details: Kurzfassung ---------- */
    function updateDetailsSummary(){
      const el=document.getElementById('pnDetailsSummary');
      if(!el) return;
      const parts=[];
      document.querySelectorAll('input[name="performance_option_ids[]"]:checked').forEach(cb=>{
        const t=cb.parentElement.querySelector('span'); if(t) parts.push(t.textContent.trim());
      });
      ['pnSocial','phaseSelect','pnHomework'].forEach(id=>{
        const s=document.getElementById(id);
        if(s && parseInt(s.value||'0',10)>0) parts.push(s.options[s.selectedIndex].textContent.trim());
      });
      const nCrit=document.querySelectorAll('.criteria-chip-input:checked').length;
      if(nCrit) parts.push(nCrit===1 ? '1 Kriterium' : nCrit+' Kriterien');
      el.textContent = parts.length ? parts.join(' · ') : el.getAttribute('data-default');
    }
    const ds=document.getElementById('pnDetailsSummary');
    if(ds) ds.setAttribute('data-default', ds.textContent);
    form.addEventListener('change', updateDetailsSummary);
    updateDetailsSummary();

    /* ---------- Auswahl, Fenster, Leiste (assets/entry_ui.js) ---------- */
    const UI=window.EntryUI;
    const isMobile=()=>UI.isMobile();
    const openSheet=()=>UI.open();
    const closeSheet=(cancel)=>UI.close(cancel);
    function updateBar(){
      const ids=checkedIds();
      if(selectedEl){
        selectedEl.textContent = ids.length===0 ? 'Noch niemand ausgewählt'
          : (ids.length<=3 ? ids.map(nameOf).join(' · ') : ids.length+' Personen ausgewählt');
      }
      const btn=document.getElementById('participationSaveBtn');
      if(btn){
        const base = btn.getAttribute('data-label-'+(form.getAttribute('data-relevance')||'graded')) || 'Speichern';
        btn.textContent = (ids.length>1 && base==='Speichern') ? 'Für '+ids.length+' speichern' : base;
      }
      UI.refresh();
    }
    window.pnSelectionChanged=function(addedId, bulk){
      UI.changed(addedId, bulk);
      updateBar();
      if(ids_nonempty()) clearFieldError();
    };
    function ids_nonempty(){ return checkedIds().length>0; }
    UI.init({
      count: ()=>checkedIds().length,
      names: ()=>checkedIds().map(nameOf).map(n=>n.split(',').reverse().join(' ').trim()),
      clear: ()=>clearStudentSelection(),
      only: (id)=>{ applyStudentSet(new Set([String(id)])); window.pnSelectionChanged(String(id), true); },
      onView: ()=>syncSeatHighlights(),
    });
    document.addEventListener('cg:relevancechange', updateBar);
    document.querySelectorAll('.studentCb').forEach(cb=>cb.addEventListener('change', ()=>{
      syncSeatHighlights(); updateCriteriaChipCounts();
      window.pnSelectionChanged(cb.checked?cb.value:'');
    }));

    /* ---------- Pflichtfelder ---------- */
    function validate(show){
      const missing=[];
      document.querySelectorAll('.has-error').forEach(el=>el.classList.remove('has-error'));
      const mark=(sel)=>{ const el=document.querySelector(sel); if(el && show) el.classList.add('has-error'); };
      if(!checkedIds().length){ missing.push('Person'); mark('.pn-students'); }
      const imp=document.getElementById('impactSelect');
      if(imp && !(parseInt(imp.value||'0',10)>0)){ missing.push('Eindruck'); mark('#pnFieldImpact'); }
      const rea=document.getElementById('reasonSelect');
      if(rea && !(parseInt(rea.value||'0',10)>0)){ missing.push('Anlass'); mark('#pnFieldReason'); }
      if(!document.querySelector('.groupAxisRadio:checked')){ missing.push('Beobachtungsbereich'); mark('#pnFieldGroup'); }
      const txt=document.getElementById('pnReasonText');
      if(txt && txt.getAttribute('data-required')==='1' && !txt.value.trim()){ missing.push('kurze Beobachtung'); if(show) txt.closest('.pn-field').classList.add('has-error'); }
      const toggle=document.getElementById('createLessonToggle');
      const unit=document.getElementById('lessonUnit');
      if(toggle && toggle.checked && unit && !/^\d{1,2}$/.test(unit.value.trim())){ missing.push('UE der neuen Stunde'); }
      if(show){
        errorEl.textContent = missing.length ? 'Noch offen: '+missing.join(', ')+'.' : '';
        errorEl.hidden = !missing.length;
      }
      return missing;
    }
    function clearFieldError(){
      // Ist die Fehlermeldung sichtbar, wird sie bei jeder Eingabe neu
      // berechnet und verschwindet, sobald alles ausgefüllt ist.
      if(errorEl && !errorEl.hidden) setTimeout(()=>validate(true), 0);
    }
    form.addEventListener('change', clearFieldError);
    form.addEventListener('click', clearFieldError);
    form.addEventListener('submit', e=>{
      const submitter=e.submitter || document.activeElement;
      const action=(document.getElementById('autoAction').value) || (submitter && submitter.name==='action' ? submitter.value : 'save_entry');
      if(action!=='save_entry') return;
      const missing=validate(true);
      if(missing.length){
        e.preventDefault();
        if(missing.indexOf('UE der neuen Stunde')!==-1) document.getElementById('pnDetails').open=true;
        if(missing[0]==='Person'){ closeSheet(false); document.querySelector('.pn-students').scrollIntoView({behavior:'smooth',block:'start'}); }
        else { const first=document.querySelector('.pn-entry .has-error'); if(first) first.scrollIntoView({behavior:'smooth',block:'center'}); }
      }
    });

    // Nach einem Fehler vom Server mit bereits gewählten Personen: Fenster offen lassen.
    if(form.getAttribute('data-open-sheet')==='1') openSheet();

    /* ---------- Details öffnen sich nach der Wahl des Anlasses ---------- */
    // Nur einmal automatisch; wer „Details“ selbst zuklappt, bekommt es
    // nicht wieder aufgedrängt.
    const det=document.getElementById('pnDetails');
    let detUserClosed=false;
    if(det){
      const sum=det.querySelector('summary');
      if(sum) sum.addEventListener('click', ()=>{ if(det.open) detUserClosed=true; });
      document.querySelectorAll('.pn-choice[data-target="reasonSelect"]').forEach(b=>b.addEventListener('click', ()=>{
        if(!det.open && !detUserClosed){ det._autoOpened=true; det.open=true; }
      }));
    }

    /* ---------- Stundeninhalt ---------- */
    const topic=document.getElementById('pnLessonTopic');
    const topicSave=document.getElementById('pnLessonTopicSave');
    const topicState=document.getElementById('pnLessonTopicState');
    const topicWrap=document.getElementById('pnLessonTopicWrap');
    function autosize(el){ if(!el) return; el.style.height='auto'; el.style.height=(el.scrollHeight+2)+'px'; }
    function topicDirty(){
      if(!topic || !topicSave) return;
      const changed=topic.value.trim()!==(topic.getAttribute('data-saved')||'').trim();
      topicSave.hidden=!changed;
      if(topicState) topicState.textContent = changed ? 'Wird auch mit dem Eintrag gespeichert.' : '';
    }
    if(topic){
      topic.addEventListener('input', ()=>{ autosize(topic); topicDirty(); });
      autosize(topic); topicDirty();
    }
    const lessonSel=document.getElementById('lessonSelect');
    function syncTopicToLesson(){
      if(!topicWrap || !topic || !lessonSel) return;
      const opt=lessonSel.options[lessonSel.selectedIndex];
      const id=parseInt(lessonSel.value||'0',10);
      const creating=document.getElementById('createLessonToggle');
      const show=id>0 && !(creating && creating.checked);
      topicWrap.hidden=!show; topic.disabled=!show;
      if(show){
        const t=(opt && opt.getAttribute('data-topic')) || '';
        topic.value=t; topic.setAttribute('data-saved', t);
        if(topicSave) topicSave.setAttribute('data-lesson-id', String(id));
        autosize(topic); topicDirty();
      }
    }
    if(lessonSel){ lessonSel.addEventListener('change', syncTopicToLesson); syncTopicToLesson(); }
    const createToggle=document.getElementById('createLessonToggle');
    if(createToggle) createToggle.addEventListener('change', syncTopicToLesson);
    if(topicSave){
      topicSave.addEventListener('click', ()=>{
        const fd=new FormData();
        fd.append('action','save_lesson_topic');
        fd.append('class_id', form.querySelector('[name=class_id]').value);
        fd.append('subject_id', form.querySelector('[name=subject_id]').value);
        fd.append('topic_lesson_id', topicSave.getAttribute('data-lesson-id')||'0');
        fd.append('lesson_topic', topic.value);
        const tok=form.querySelector('[name=_csrf]'); if(tok) fd.append('_csrf', tok.value);
        topicSave.disabled=true;
        fetch(form.getAttribute('action')||window.location.href, {method:'POST', body:fd, credentials:'same-origin'})
          .then(r=>r.json().catch(()=>({ok:false,error:'Unerwartete Antwort. Bitte Seite neu laden.'})))
          .catch(()=>({ok:false,error:'Keine Verbindung. Bitte erneut versuchen.'}))
          .then(res=>{
            topicSave.disabled=false;
            if(!res.ok){ if(topicState) topicState.textContent=res.error||'Speichern fehlgeschlagen.'; return; }
            topic.setAttribute('data-saved', res.topic||'');
            if(lessonSel){ const o=lessonSel.options[lessonSel.selectedIndex]; if(o) o.setAttribute('data-topic', res.topic||''); }
            topicDirty();
            if(window.EntryUI) window.EntryUI.toast('Stundeninhalt gespeichert.');
          });
      });
    }
    updateBar();
  })();
  </script>
</div></div></div>
<?php render_footer(); ?>
