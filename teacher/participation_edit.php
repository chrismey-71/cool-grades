<?php
require_once __DIR__.'/../lib/layout.php';
require_once __DIR__.'/../lib/events.php';
require_once __DIR__.'/../lib/lbvo.php';
require_once __DIR__.'/../lib/participation_presets.php';
require_once __DIR__.'/../lib/participation_observation_groups.php';
require_once __DIR__.'/../lib/participation_pedagogical_mode.php';
require_once __DIR__.'/../lib/school_years.php';
require_once __DIR__.'/../lib/learning_feedback.php';

$u=require_role('teacher');
$pdo=db();
$bp=cfg()['base_path'];

$id=(int)($_GET['id'] ?? $_POST['id'] ?? 0);
if(!$id){ http_response_code(400); exit('Fehlende ID.'); }

// Load event (teacher-owned)
$st=$pdo->prepare("SELECT pe.*, st.last_name, st.first_name, c.name AS class_name, s.code AS subject_code
                   FROM participation_events pe
                   JOIN students st ON st.id=pe.student_id
                   JOIN classes c ON c.id=pe.class_id
                   JOIN subjects s ON s.id=pe.subject_id
                   WHERE pe.id=? AND pe.teacher_id=?");
$st->execute([$id,(int)$u['id']]);
$e=$st->fetch();
if(!$e){ http_response_code(404); exit('Eintrag nicht gefunden (oder nicht berechtigt).'); }
require_teacher_assignment($u,(int)$e['class_id'],(int)$e['subject_id']);
$assignmentReadOnly=!teacher_can_edit_assignment((int)$u['id'],(int)$e['class_id'],(int)$e['subject_id']) || class_is_readonly((array)(class_context($pdo,(int)$e['class_id']) ?? []));

$class_id=(int)$e['class_id'];
$subject_id=(int)$e['subject_id'];

// Students
$students=load_class_students($pdo,$class_id,false);

// Lessons (recent)
$st=$pdo->prepare("SELECT id, lesson_date, lesson_unit, topic FROM lesson_sessions WHERE class_id=? AND subject_id=? ORDER BY lesson_date DESC, CAST(lesson_unit AS UNSIGNED) DESC, id DESC LIMIT 60");
$st->execute([$class_id,$subject_id]);
$recent_lessons=$st->fetchAll();
$stored_lesson_id=(int)($e['lesson_id'] ?? 0);
if($stored_lesson_id>0){
  $lesson_in_recent=false;
  foreach($recent_lessons as $ls){
    if((int)($ls['id'] ?? 0)===$stored_lesson_id){
      $lesson_in_recent=true;
      break;
    }
  }
  if(!$lesson_in_recent){
    $st=$pdo->prepare("SELECT id, lesson_date, lesson_unit, topic
                       FROM lesson_sessions
                       WHERE id=? AND class_id=? AND subject_id=?
                       LIMIT 1");
    $st->execute([$stored_lesson_id,$class_id,$subject_id]);
    $stored_lesson=$st->fetch();
    if($stored_lesson) array_unshift($recent_lessons,$stored_lesson);
  }
}

// Criteria (exclude archived)
$st=$pdo->prepare("SELECT c.id,c.label,c.category, cs.scope
                   FROM criteria c
                   JOIN criteria_sets cs ON cs.id=c.criteria_set_id
                   WHERE c.active=1 AND IFNULL(c.archived,0)=0 AND (
                     (cs.scope='teacher' AND cs.teacher_id=? AND cs.subject_id=?)
                     OR (cs.scope='subject' AND cs.subject_id=?)
                   )
                   ORDER BY (cs.scope='teacher') DESC, c.category, c.label");
$st->execute([(int)$u['id'],$subject_id,$subject_id]);
$criteria=$st->fetchAll();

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

$critLabel=[];
foreach($criteria as $c){ $critLabel[(int)$c['id']] = (string)(($c['category']?($c['category'].': '):'').$c['label']); }

function get_tags(PDO $pdo,int $event_id,string $source): array {
  $st=$pdo->prepare("SELECT tag FROM participation_event_lbvo WHERE event_id=? AND source=? ORDER BY tag");
  $st->execute([$event_id,$source]);
  return array_map(fn($r)=>$r['tag'],$st->fetchAll());
}

function _participation_edit_option_display_label(array $option): string {
  return (string)($option['display_label'] ?? $option['label'] ?? '');
}

function _participation_edit_apply_snapshot_option(array &$options, int &$selectedId, string $snapshotLabel, int $fallbackId, string $impactKind = '', string $pedagogicalMode = 'auto'): void {
  $snapshotLabel = trim($snapshotLabel);
  if($snapshotLabel === '') return;

  foreach($options as &$option){
    if((int)($option['id'] ?? 0) !== $selectedId) continue;
    $currentLabel = trim((string)($option['label'] ?? ''));
    if($currentLabel !== '' && participation_option_label_key($currentLabel) !== participation_option_label_key($snapshotLabel)){
      $option['label'] = $snapshotLabel;
      $option['display_label'] = $snapshotLabel.' (gespeicherter Wert; Pickliste aktuell: '.$currentLabel.')';
      $option['is_snapshot'] = 1;
    }
    return;
  }
  unset($option);

  if($selectedId <= 0) $selectedId = $fallbackId;
  $options[] = [
    'id' => $selectedId,
    'label' => $snapshotLabel,
    'display_label' => $snapshotLabel.' (gespeicherter Wert)',
    'pedagogical_hint_mode' => $pedagogicalMode,
    'impact_kind' => $impactKind,
    'is_snapshot' => 1,
  ];
}

function _participation_edit_snapshot_options(array &$reasons, array &$impacts, int &$reasonId, int &$impactId, array $event): void {
  _participation_edit_apply_snapshot_option(
    $reasons,
    $reasonId,
    (string)($event['reason_label'] ?? ''),
    -1001,
    '',
    'auto'
  );
  _participation_edit_apply_snapshot_option(
    $impacts,
    $impactId,
    (string)($event['rating'] ?? ''),
    -1002,
    (string)($event['impact_kind'] ?? ''),
    'auto'
  );
}

function _participation_edit_option_maps(array $reasons, array $impacts, array $perfs, array $groups, array $socials, array $phases, array $homeworks): array {
  $optLabel=[];
  $impactKindById=[];
  foreach([$reasons,$impacts,$perfs,$groups,$socials,$phases,$homeworks] as $arr){
    foreach($arr as $o){ $optLabel[(int)$o['id']] = (string)$o['label']; }
  }
  foreach($impacts as $impactOption){
    $impactKindById[(int)$impactOption['id']]=participation_impact_kind_from_option($impactOption);
  }
  return [$optLabel,$impactKindById];
}

function _participation_edit_append_stored_options_by_ids(PDO $pdo, array &$options, array $selectedIds, string $type): void {
  $selectedIds=array_values(array_unique(array_filter(array_map('intval',$selectedIds), fn($id)=>$id>0)));
  if(!$selectedIds) return;

  $present=[];
  foreach($options as $option){
    $present[(int)($option['id'] ?? 0)]=true;
  }
  $missing=array_values(array_filter($selectedIds, fn($id)=>!isset($present[$id])));
  if(!$missing) return;

  $placeholders=implode(',', array_fill(0,count($missing),'?'));
  $params=array_merge([$type],$missing);
  $st=$pdo->prepare("SELECT id,label,pedagogical_hint_mode,impact_kind,active,IFNULL(archived,0) AS archived
                     FROM participation_options
                     WHERE opt_type=? AND id IN ($placeholders)
                     ORDER BY sort ASC, label ASC");
  $st->execute($params);
  foreach($st->fetchAll() as $row){
    $label=(string)($row['label'] ?? '');
    if((int)($row['active'] ?? 0)!==1 || (int)($row['archived'] ?? 0)===1){
      $row['display_label']=$label.' (gespeicherter Wert; Pickliste aktuell ausgeblendet)';
    }
    $options[]=$row;
  }
}

function _participation_edit_selected_lesson_date(array $lessons, int $lessonId): string {
  if($lessonId<=0) return '';
  foreach($lessons as $lesson){
    if((int)($lesson['id'] ?? 0)===$lessonId){
      return (string)($lesson['lesson_date'] ?? '');
    }
  }
  return '';
}

$selCriteria=[];
$selPerfs=[];
$selGroups=[];
$st=$pdo->prepare("SELECT criteria_id FROM participation_event_criteria WHERE event_id=?");
$st->execute([$id]);
foreach($st->fetchAll() as $r){ $selCriteria[]=(int)$r['criteria_id']; }
$selPerfs=participation_event_option_ids_by_type($pdo,$id,'performance');
$selGroups=participation_event_option_ids_by_type($pdo,$id,'observation_group');
if(!$selGroups){
  $selGroups=participation_observation_group_ids_from_reason_and_criteria(
    $groups,
    (string)($e['reason_label'] ?? ''),
    $criteria,
    $selCriteria,
    2
  );
}
// Manueller Umstieg auf das aktuelle Modell: Ein Eintrag, dessen bisherige
// Beobachtungsbereich-Auswahl nicht dazu passt (siehe $groupSelectionIsLegacy
// weiter unten - u.a. jede historische Achse-2-Zuordnung), zeigt
// standardmäßig weiterhin die alte Mehrfachauswahl unverändert an. Erst über
// diesen expliziten Link wird die Auswahl (nur für die Anzeige, nicht in der
// Datenbank) zurückgesetzt, damit das Einfachauswahl-Radio leer angezeigt wird.
if(isset($_GET['reset_groups']) && $_SERVER['REQUEST_METHOD']!=='POST'){
  $selGroups=[];
}

$manual=get_tags($pdo,$id,'manual');
$auto=get_tags($pdo,$id,'auto');

$form_student_id=(int)$e['student_id'];
$form_event_date=(string)$e['event_date'];
$form_lesson_id=(int)($e['lesson_id'] ?? 0);
$form_reason_id=(int)($e['reason_option_id'] ?? 0);
$form_impact_id=(int)($e['impact_option_id'] ?? 0);
$form_social_id=(int)($e['social_form_option_id'] ?? 0);
$form_phase_id=(int)($e['phase_option_id'] ?? 0);
$form_hw_id=(int)($e['homework_option_id'] ?? 0);
$form_reason_text=(string)($e['reason_text'] ?? '');
$form_relevance=assessment_relevance_normalize((string)($e['assessment_relevance'] ?? 'graded'));
$preset_name_input=trim((string)($_POST['preset_name'] ?? ''));
_participation_edit_append_stored_options_by_ids($pdo,$perfs,$selPerfs,'performance');
_participation_edit_append_stored_options_by_ids($pdo,$groups,$selGroups,'observation_group');
_participation_edit_append_stored_options_by_ids($pdo,$socials,[$form_social_id],'social_form');
_participation_edit_append_stored_options_by_ids($pdo,$phases,[$form_phase_id],'phase');
_participation_edit_append_stored_options_by_ids($pdo,$homeworks,[$form_hw_id],'homework');
_participation_edit_snapshot_options($reasons,$impacts,$form_reason_id,$form_impact_id,$e);
[$optLabel,$impactKindById]=_participation_edit_option_maps($reasons,$impacts,$perfs,$groups,$socials,$phases,$homeworks);

$msg='';
$err='';
$action='';

if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf();
  require_teacher_active_assignment($u,(int)$e['class_id'],(int)$e['subject_id']);
  require_class_writable($pdo,(int)$e['class_id']);
  $action=$_POST['action'] ?? 'save';

  if($action==='save' || $action==='save_preset'){
    $form_student_id=(int)($_POST['student_id'] ?? $e['student_id']);
    $form_lesson_id=(int)($_POST['lesson_id'] ?? 0);
    if($form_lesson_id>0){
      $st=$pdo->prepare("SELECT id, lesson_date, lesson_unit, topic
                         FROM lesson_sessions
                         WHERE id=? AND class_id=? AND subject_id=?
                         LIMIT 1");
      $st->execute([$form_lesson_id,$class_id,$subject_id]);
      $posted_lesson=$st->fetch();
      if(!$posted_lesson){
        $err='Ausgewählte Unterrichtsstunde ist ungültig.';
      } else {
        $form_event_date=(string)$posted_lesson['lesson_date'];
        $known=false;
        foreach($recent_lessons as $ls){
          if((int)($ls['id'] ?? 0)===$form_lesson_id){ $known=true; break; }
        }
        if(!$known) array_unshift($recent_lessons,$posted_lesson);
      }
    } else {
      $form_event_date=(string)($_POST['event_date'] ?? $e['event_date']);
    }
    $form_reason_id=(int)($_POST['reason_option_id'] ?? 0);
    $form_impact_id=(int)($_POST['impact_option_id'] ?? 0);
    $form_social_id=(int)($_POST['social_form_option_id'] ?? 0);
    $form_phase_id=(int)($_POST['phase_option_id'] ?? 0);
    $form_hw_id=(int)($_POST['homework_option_id'] ?? 0);
    $form_reason_text=trim((string)($_POST['reason_text'] ?? ''));
    $form_relevance=assessment_relevance_normalize((string)($_POST['assessment_relevance'] ?? $form_relevance));
    $selCriteria=array_map('intval',(array)($_POST['criteria_ids'] ?? []));
    $selPerfs=array_map('intval',(array)($_POST['performance_option_ids'] ?? []));
    // Zwei moegliche Formen: das Achse-1-Radio (group_axis1_id) oder - im
    // Kompatibilitaetsmodus fuer Alteintraege, die dem aktuellen Modell nicht
    // entsprechen (siehe $groupSelectionIsLegacy - u.a. alle Eintraege mit
    // einer historischen Achse-2-Zuordnung, seit Achse 2 entfernt wurde) -
    // die bisherige freie Mehrfachauswahl (group_option_ids[]). So bleibt
    // eine unveraendert uebernommene Alt-Auswahl beim Speichern erhalten.
    $usedLegacyGroupField=isset($_POST['group_option_ids']);
    if($usedLegacyGroupField){
      $selGroups=array_values(array_unique(array_filter(array_map('intval',(array)$_POST['group_option_ids']), fn($v)=>$v>0)));
    } else {
      $selAxis1Id=(int)($_POST['group_axis1_id'] ?? 0);
      $selGroups=array_values(array_filter([$selAxis1Id], fn($v)=>$v>0));
    }
  }

  if($action==='delete'){
    $pdo->prepare("DELETE FROM participation_events WHERE id=? AND teacher_id=?")->execute([$id,(int)$u['id']]);
    emit_event('participation_deleted',['event_id'=>$id,'class_id'=>$class_id,'subject_id'=>$subject_id]);
    header('Location: '.$bp.'/teacher/participation_list.php?class_id='.$class_id.'&subject_id='.$subject_id);
    exit;
  }

  if($action==='lbvo_recalc'){
    $pdo->beginTransaction();
    try{
      $pdo->prepare("DELETE FROM participation_event_lbvo WHERE event_id=? AND source='manual'")->execute([$id]);
      $pdo->prepare("DELETE FROM participation_event_lbvo WHERE event_id=? AND source='auto'")->execute([$id]);

      $phase_label = $e['phase_option_id'] ? ($optLabel[(int)$e['phase_option_id']] ?? '') : '';
      $hw_label    = $e['homework_option_id'] ? ($optLabel[(int)$e['homework_option_id']] ?? '') : '';

      $cLabs=[]; foreach($selCriteria as $cid){ $cLabs[] = $critLabel[$cid] ?? ''; }
      foreach(participation_option_labels_by_ids($groups,$selGroups) as $group_label){ $cLabs[] = $group_label; }
      $pLabs=[]; foreach($selPerfs as $oid){ $pLabs[] = $optLabel[$oid] ?? ''; }

      $tags=lbvo_auto_tags($e['reason_label'],$phase_label,$hw_label,$cLabs,$pLabs,'', $e['reason_text']??'');
      $insT=$pdo->prepare("INSERT IGNORE INTO participation_event_lbvo (event_id,tag,source,created_at) VALUES (?,?, 'auto', ?)");
      foreach($tags as $t){ $insT->execute([$id,$t,now_iso()]); }

      $pdo->commit();
      emit_event('participation_lbvo_recalc',['event_id'=>$id]);
      header('Location: '.$bp.'/teacher/participation_edit.php?id='.$id);
      exit;
    }catch(Exception $ex){ $pdo->rollBack(); $err='Fehler: '.$ex->getMessage(); }
  }

  if($action==='lbvo_save'){
    $sel=$_POST['lbvo'] ?? [];
    $allowed=['a','b','c','d','e'];
    $sel=array_values(array_unique(array_filter($sel, fn($x)=>in_array($x,$allowed,true))));
    $pdo->beginTransaction();
    try{
      $pdo->prepare("DELETE FROM participation_event_lbvo WHERE event_id=? AND source='manual'")->execute([$id]);
      $ins=$pdo->prepare("INSERT IGNORE INTO participation_event_lbvo (event_id,tag,source,created_at) VALUES (?,?, 'manual', ?)");
      foreach($sel as $t){ $ins->execute([$id,$t,now_iso()]); }
      $pdo->commit();
      emit_event('participation_lbvo_updated',['event_id'=>$id,'tags'=>implode('',$sel)]);
      $msg='LBV-Tags gespeichert.';
      $manual=get_tags($pdo,$id,'manual');
    }catch(Exception $ex){ $pdo->rollBack(); $err='Fehler: '.$ex->getMessage(); }
  }

  if($action==='save'){
    $new_student_id=$form_student_id;
    $event_date=$form_event_date;

    $new_lesson_id=$form_lesson_id ?: null;

    $reason_id=$form_reason_id;
    $impact_id=$form_impact_id;
    $social_id=$form_social_id;
    $phase_id=$form_phase_id;
    $hw_id=$form_hw_id;

    $reason_text=$form_reason_text;

    if(!$new_student_id) $err='Bitte Schüler:in wählen.';
    elseif($new_student_id!==(int)$e['student_id'] && !class_has_all_students($pdo,$class_id,[$new_student_id])) $err='Die gewählte Person gehört nicht zu dieser Klasse.';
    elseif(!$event_date) $err='Bitte Datum wählen.';
    elseif(!$reason_id) $err='Bitte Grund wählen.';
    elseif(!$impact_id) $err='Bitte Eindruck/Relevanz wählen.';
    elseif(!$selGroups) $err='Bitte mindestens einen Beobachtungsbereich wählen.';
    elseif($usedLegacyGroupField){
      // Kompatibilitaetsmodus: bisherige freie Mehrfachauswahl, unveraendert
      // uebernommen oder manuell innerhalb der alten Regel angepasst.
      if(count($selGroups)>2) $err='Bitte höchstens zwei Beobachtungsbereiche wählen.';
    } elseif(!participation_observation_group_selection_conforms($groups,$selGroups)){
      $err='Bitte genau einen Beobachtungsbereich wählen.';
    }

    if($err===''){
      $reason_label = $optLabel[$reason_id] ?? '';
      $impact_label = $optLabel[$impact_id] ?? '';
      $impact_kind = $impactKindById[$impact_id] ?? participation_impact_kind_from_label($impact_label);
      if($reason_label==='') $err='Ungültiger Grund.';
      elseif($impact_label==='') $err='Ungültiger Eindruck.';
    }

    if($err===''){
      $reason_option_id_for_db = $reason_id > 0 ? $reason_id : null;
      $impact_option_id_for_db = $impact_id > 0 ? $impact_id : null;
      $pdo->beginTransaction();
      try{
        $pdo->prepare("UPDATE participation_events
          SET student_id=?, event_date=?, lesson_id=?,
              reason_option_id=?, reason_label=?,
              impact_option_id=?, rating=?, impact_kind=?,
              social_form_option_id=?, phase_option_id=?, homework_option_id=?,
              reason_text=?, assessment_relevance=?
          WHERE id=? AND teacher_id=?")
          ->execute([
            $new_student_id, $event_date, $new_lesson_id,
            $reason_option_id_for_db, $reason_label,
            $impact_option_id_for_db, $impact_label, $impact_kind,
            ($social_id?:null), ($phase_id?:null), ($hw_id?:null),
            ($reason_text?:null), $form_relevance,
            $id, (int)$u['id']
          ]);

        $pdo->prepare("DELETE FROM participation_event_criteria WHERE event_id=?")->execute([$id]);
        if($selCriteria){
          $ins=$pdo->prepare("INSERT IGNORE INTO participation_event_criteria (event_id,criteria_id) VALUES (?,?)");
          foreach($selCriteria as $cid){ if($cid>0) $ins->execute([$id,$cid]); }
        }

        $pdo->prepare("DELETE peo
                       FROM participation_event_options peo
                       JOIN participation_options po ON po.id=peo.option_id
                       WHERE peo.event_id=? AND po.opt_type IN ('performance','observation_group')")->execute([$id]);
        if($selPerfs || $selGroups){
          $ins=$pdo->prepare("INSERT IGNORE INTO participation_event_options (event_id,option_id) VALUES (?,?)");
          foreach($selGroups as $oid){ if($oid>0) $ins->execute([$id,$oid]); }
          foreach($selPerfs as $oid){ if($oid>0) $ins->execute([$id,$oid]); }
        }

        $phase_label = $phase_id ? ($optLabel[$phase_id] ?? '') : '';
        $hw_label    = $hw_id ? ($optLabel[$hw_id] ?? '') : '';

        $cLabs=[]; foreach($selCriteria as $cid){ $cLabs[] = $critLabel[$cid] ?? ''; }
        foreach(participation_option_labels_by_ids($groups,$selGroups) as $group_label){ $cLabs[] = $group_label; }
        $pLabs=[]; foreach($selPerfs as $oid){ $pLabs[] = $optLabel[$oid] ?? ''; }

        $tags=lbvo_auto_tags($reason_label,$phase_label,$hw_label,$cLabs,$pLabs,'',$reason_text);
        $pdo->prepare("DELETE FROM participation_event_lbvo WHERE event_id=? AND source='auto'")->execute([$id]);
        $insT=$pdo->prepare("INSERT IGNORE INTO participation_event_lbvo (event_id,tag,source,created_at) VALUES (?,?, 'auto', ?)");
        foreach($tags as $t){ $insT->execute([$id,$t,now_iso()]); }

        $pdo->commit();
        emit_event('participation_updated',['event_id'=>$id,'class_id'=>$class_id,'subject_id'=>$subject_id]);
        $msg='Eintrag gespeichert.';

        // Reload event
        $st=$pdo->prepare("SELECT pe.*, st.last_name, st.first_name, c.name AS class_name, s.code AS subject_code
                           FROM participation_events pe
                           JOIN students st ON st.id=pe.student_id
                           JOIN classes c ON c.id=pe.class_id
                           JOIN subjects s ON s.id=pe.subject_id
                           WHERE pe.id=? AND pe.teacher_id=?");
        $st->execute([$id,(int)$u['id']]);
        $e=$st->fetch();

        // Reload selections
        $selCriteria=[]; $selPerfs=[]; $selGroups=[];
        $st=$pdo->prepare("SELECT criteria_id FROM participation_event_criteria WHERE event_id=?");
        $st->execute([$id]);
        foreach($st->fetchAll() as $r){ $selCriteria[]=(int)$r['criteria_id']; }
        $selPerfs=participation_event_option_ids_by_type($pdo,$id,'performance');
        $selGroups=participation_event_option_ids_by_type($pdo,$id,'observation_group');
        if(!$selGroups){
          $selGroups=participation_observation_group_ids_from_reason_and_criteria(
            $groups,
            (string)($e['reason_label'] ?? ''),
            $criteria,
            $selCriteria,
            2
          );
        }

        $auto=get_tags($pdo,$id,'auto');
        $manual=get_tags($pdo,$id,'manual');

        $form_student_id=(int)$e['student_id'];
        $form_event_date=(string)$e['event_date'];
        $form_lesson_id=(int)($e['lesson_id'] ?? 0);
        $form_reason_id=(int)($e['reason_option_id'] ?? 0);
        $form_impact_id=(int)($e['impact_option_id'] ?? 0);
        $form_social_id=(int)($e['social_form_option_id'] ?? 0);
        $form_phase_id=(int)($e['phase_option_id'] ?? 0);
        $form_hw_id=(int)($e['homework_option_id'] ?? 0);
        $form_reason_text=(string)($e['reason_text'] ?? '');
        _participation_edit_append_stored_options_by_ids($pdo,$perfs,$selPerfs,'performance');
        _participation_edit_append_stored_options_by_ids($pdo,$groups,$selGroups,'observation_group');
        _participation_edit_append_stored_options_by_ids($pdo,$socials,[$form_social_id],'social_form');
        _participation_edit_append_stored_options_by_ids($pdo,$phases,[$form_phase_id],'phase');
        _participation_edit_append_stored_options_by_ids($pdo,$homeworks,[$form_hw_id],'homework');
        _participation_edit_snapshot_options($reasons,$impacts,$form_reason_id,$form_impact_id,$e);
        [$optLabel,$impactKindById]=_participation_edit_option_maps($reasons,$impacts,$perfs,$groups,$socials,$phases,$homeworks);

      }catch(Exception $ex){
        $pdo->rollBack();
        $err='Fehler beim Speichern: '.$ex->getMessage();
      }
    }
  }

  if($action==='save_preset'){
    if($preset_name_input===''){
      $err='Bitte einen Namen für das Preset eingeben.';
    } else {
      $payload=[
        'reason_option_id'=>$form_reason_id > 0 ? $form_reason_id : 0,
        'impact_option_id'=>$form_impact_id > 0 ? $form_impact_id : 0,
        'performance_option_ids'=>array_values(array_filter($selPerfs, fn($v)=>$v>0)),
        'group_option_ids'=>array_values(array_filter($selGroups, fn($v)=>$v>0)),
        'social_form_option_id'=>$form_social_id,
        'phase_option_id'=>$form_phase_id,
        'homework_option_id'=>$form_hw_id,
        'reason_text'=>$form_reason_text,
        'criteria_ids'=>array_values(array_filter($selCriteria, fn($v)=>$v>0)),
      ];
      $preset_name_input=participation_preset_name($preset_name_input);
      $preset_id=save_participation_preset($pdo,(int)$u['id'],$subject_id,$preset_name_input,$payload);
      emit_event('teacher_preset_saved',[
        'preset_id'=>$preset_id,
        'preset_name'=>$preset_name_input,
        'subject_id'=>$subject_id,
        'source'=>'participation_edit',
        'event_id'=>$id,
      ]);
      $msg='Preset gespeichert: '.$preset_name_input;
    }
  }
}

$effective = $manual ?: $auto;
$main_form_dirty_initial = ($_SERVER['REQUEST_METHOD']==='POST' && ($action==='save_preset' || ($action==='save' && $err!=='')));
$details_open = $form_social_id>0 || $form_phase_id>0 || $form_hw_id>0 || trim($form_reason_text)!=='' || !empty($selCriteria);
$current_suggested_mode=participation_pedagogical_mode_suggestion($reasons,$phases,$form_reason_id,$form_phase_id);
$current_impact_label='';
$current_impact_kind='';
foreach($impacts as $impactOption){
  if((int)($impactOption['id'] ?? 0)===$form_impact_id){
    $current_impact_label=(string)($impactOption['label'] ?? '');
    $current_impact_kind=participation_impact_kind_from_option($impactOption);
    break;
  }
}
$current_hint=participation_pedagogical_hint($current_suggested_mode, $current_impact_kind);

$student_name='';
foreach($students as $s){
  if((int)$s['id']===$form_student_id){
    $student_name=(string)$s['last_name'].', '.(string)$s['first_name'];
    break;
  }
}
if($student_name==='') $student_name=(string)$e['last_name'].', '.(string)$e['first_name'];
$selected_lesson_date=_participation_edit_selected_lesson_date($recent_lessons,$form_lesson_id);
$event_date_locked=$form_lesson_id>0 && $selected_lesson_date!=='';
if($event_date_locked) $form_event_date=$selected_lesson_date;

render_header('Mitarbeit bearbeiten',$u);
?>
<div class="grid"><div class="col-12"><div class="card">
  <h1>Mitarbeitseintrag bearbeiten</h1>
  <?php if($assignmentReadOnly): ?><div class="notice">Historische Zuweisung: Dieser Eintrag ist nur lesbar. Neue Änderungen sind nicht möglich.</div><?php endif; ?>
  <div class="muted">
    <?php echo h($e['class_name']); ?> · <?php echo h($e['subject_code']); ?> · <?php echo h($form_event_date); ?><br>
    Schüler:in: <b><?php echo h($student_name); ?></b>
  </div>

  <?php if($msg): ?><div class="flash success" style="margin-top:10px"><?php echo h($msg); ?></div><?php endif; ?>
  <?php if($err): ?><div class="flash error" style="margin-top:10px"><?php echo h($err); ?></div><?php endif; ?>

  <form method="post" style="margin-top:12px" <?php echo dirty_form_attrs($main_form_dirty_initial); ?>>
    <?php echo csrf_input(); ?>
    <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

    <div class="row" style="align-items:end">
      <div style="flex:1">
        <label class="muted">Schüler:in</label>
        <select class="input" name="student_id" required>
          <?php foreach($students as $s): $sid=(int)$s['id']; ?>
            <option value="<?php echo (int)$sid; ?>" <?php echo $sid===$form_student_id?'selected':''; ?>><?php echo h($s['last_name'].', '.$s['first_name']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="muted">Datum</label>
        <input class="input" type="date" <?php echo $event_date_locked?'':'name="event_date"'; ?> id="eventDate" value="<?php echo h($form_event_date); ?>" required <?php echo $event_date_locked?'disabled aria-disabled="true" data-lesson-locked="1"':''; ?>>
        <input type="hidden" name="event_date" id="eventDateHidden" value="<?php echo h($form_event_date); ?>" <?php echo $event_date_locked?'':'disabled'; ?>>
        <div id="eventDateLockHint" class="small muted" style="margin-top:5px;<?php echo $event_date_locked?'':'display:none'; ?>">
          Das Datum kommt aus der verknüpften Unterrichtsstunde.
        </div>
      </div>
      <div style="flex:1">
        <label class="muted">Unterrichtsstunde (optional)</label>
        <select class="input" name="lesson_id" id="lessonSelect">
          <option value="0" data-date="">– keine Verknüpfung –</option>
          <?php foreach($recent_lessons as $ls):
            $txt=$ls['lesson_date'];
            if($ls['lesson_unit']) $txt.=' · UE '.$ls['lesson_unit'];
            if($ls['topic']) $txt.=' · '.$ls['topic'];
          ?>
            <option value="<?php echo (int)$ls['id']; ?>" data-date="<?php echo h($ls['lesson_date']); ?>" <?php echo ($form_lesson_id===(int)$ls['id'])?'selected':''; ?>><?php echo h($txt); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div style="height:12px"></div>
    <div class="row">
      <div>
        <label class="muted">Grund/Anlass</label>
        <select class="input" name="reason_option_id" id="reasonSelect" required>
          <option value="0">Bitte wählen…</option>
          <?php foreach($reasons as $o): ?>
            <?php
              $pedagogical_suggest=participation_reason_mode_normalize((string)($o['pedagogical_hint_mode'] ?? 'auto'));
              if($pedagogical_suggest==='auto'){
                $pedagogical_suggest=participation_pedagogical_mode_suggestion_from_labels((string)$o['label'], '');
              }
            ?>
            <option value="<?php echo (int)$o['id']; ?>" data-suggest-mode="<?php echo h($pedagogical_suggest); ?>" <?php echo ($form_reason_id===(int)$o['id'])?'selected':''; ?>><?php echo h(_participation_edit_option_display_label($o)); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="muted">Eindruck/Relevanz</label>
        <select class="input" name="impact_option_id" id="impactSelect" required>
          <option value="0">Bitte wählen…</option>
          <?php foreach($impacts as $o): ?>
            <?php $impact_kind=participation_impact_kind_from_option($o); ?>
            <option value="<?php echo (int)$o['id']; ?>" data-impact-kind="<?php echo h($impact_kind); ?>" <?php echo ($form_impact_id===(int)$o['id'])?'selected':''; ?>><?php echo h(_participation_edit_option_display_label($o)); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div id="pedagogicalHintBox" class="flash <?php echo $current_hint['level']==='error' ? 'error' : 'info'; ?>" style="margin-top:10px">
      <?php echo h($current_hint['text']); ?>
    </div>

    <div style="height:12px"></div>
    <fieldset class="multi-field">
      <legend>Leistungsart (Mehrfach)</legend>
      <div class="multi-grid">
        <?php foreach($perfs as $o): $oid=(int)$o['id']; ?>
          <label class="multi-item">
            <input type="checkbox" name="performance_option_ids[]" value="<?php echo (int)$oid; ?>" <?php echo in_array($oid,$selPerfs,true)?'checked':''; ?>>
            <span><?php echo h(_participation_edit_option_display_label($o)); ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    </fieldset>

    <div style="height:12px"></div>
    <label class="muted">Kurze Beobachtung / Anlass</label>
    <textarea class="input" name="reason_text" rows="5" style="min-height:7.5em;resize:vertical" oninput="this.style.height='auto';this.style.height=(this.scrollHeight+2)+'px'" placeholder="z.B. Falllösung sauber erklärt."><?php echo h($form_reason_text); ?></textarea>

    <div style="height:12px"></div>
    <?php $groupSelectionIsLegacy = $selGroups!==[] && !participation_observation_group_selection_conforms($groups,$selGroups); ?>
    <fieldset class="multi-field">
      <legend>Beobachtungsbereich</legend>
      <?php if($groupSelectionIsLegacy): ?>
        <div class="flash info" style="margin-bottom:8px">
          Dieser Eintrag enthält eine Auswahl aus der Zeit vor der aktuellen Einfachauswahl - z.&nbsp;B. eine Kombination aus zwei Bereichen (frühere Achse 2 "Arbeitsweise/Genauigkeit" bzw. "Kooperation/Selbstständigkeit", die inzwischen durch die eigenständige "Kompetenz-Beobachtung" abgelöst und entfernt wurde) oder zwei Bereiche aus demselben Fokus. Die bisherige Auswahl bleibt unverändert erhalten, solange Sie sie hier nicht ändern.
          <div style="margin-top:6px">
            <a class="btn small secondary" href="<?php echo h($bp); ?>/teacher/participation_edit.php?id=<?php echo (int)$id; ?>&amp;reset_groups=1">Auf aktuelles Modell umstellen (Auswahl wird zurückgesetzt)</a>
          </div>
        </div>
        <div class="multi-grid">
          <?php foreach($groups as $o): $oid=(int)$o['id']; ?>
            <label class="multi-item">
              <input class="groupCb" type="checkbox" name="group_option_ids[]" value="<?php echo (int)$oid; ?>" <?php echo in_array($oid,$selGroups,true)?'checked':''; ?>>
              <span><?php echo h(_participation_edit_option_display_label($o)); ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <div class="small muted" style="margin-top:6px">Bisherige freie Mehrfachauswahl (höchstens 2 insgesamt).</div>
      <?php else: ?>
        <div class="axis-block axis-block-1">
          <div class="small muted" style="margin-bottom:8px">Kognitiver Fokus – bitte genau einen wählen:</div>
          <div class="axis-btn-row axis-btn-row-stepped">
            <?php foreach($groupsAxis1 as $o): $oid=(int)$o['id']; $inputId='obs_axis1_'.$oid; ?>
              <div class="axis-btn-item">
                <input class="groupAxisRadio axis-btn-input" type="radio" id="<?php echo h($inputId); ?>" name="group_axis1_id" value="<?php echo (int)$oid; ?>" required <?php echo in_array($oid,$selGroups,true)?'checked':''; ?>>
                <label class="axis-btn" for="<?php echo h($inputId); ?>"><?php echo h(_participation_edit_option_display_label($o)); ?></label>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="small muted" style="margin-top:10px">Beschreibt den kognitiven Schwerpunkt der Beobachtung (z.B. Verstehen oder Anwenden). Methoden-, Sozial- und Selbstkompetenz-Beobachtungen erfasst du separat über „Kompetenz-Beobachtung“ im Dashboard.</div>
      <?php endif; ?>
    </fieldset>

    <div style="height:12px"></div>
    <details class="accordion" <?php echo ($form_social_id>0 || $form_phase_id>0 || $form_hw_id>0)?'open':''; ?>>
      <summary><span class="acc-title">Unterrichtskontext</span></summary>
      <div class="acc-body">
        <fieldset class="multi-field" style="margin-top:0">
          <legend>Unterrichtskontext</legend>
          <div class="row">
            <div>
              <label class="muted">Sozialform</label>
              <select class="input" name="social_form_option_id">
                <option value="0">–</option>
                <?php foreach($socials as $o): ?>
                  <option value="<?php echo (int)$o['id']; ?>" <?php echo ($form_social_id===(int)$o['id'])?'selected':''; ?>><?php echo h(_participation_edit_option_display_label($o)); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label class="muted">Unterrichtsphase</label>
              <select class="input" name="phase_option_id" id="phaseSelect">
                <option value="0">–</option>
                <?php foreach($phases as $o): ?>
                  <?php $phase_suggest=participation_pedagogical_mode_suggestion_from_labels('', (string)$o['label']); ?>
                  <option value="<?php echo (int)$o['id']; ?>" data-suggest-mode="<?php echo h($phase_suggest); ?>" <?php echo ($form_phase_id===(int)$o['id'])?'selected':''; ?>><?php echo h(_participation_edit_option_display_label($o)); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label class="muted">Hausübung-Status</label>
              <select class="input" name="homework_option_id">
                <option value="0">–</option>
                <?php foreach($homeworks as $o): ?>
                  <option value="<?php echo (int)$o['id']; ?>" <?php echo ($form_hw_id===(int)$o['id'])?'selected':''; ?>><?php echo h(_participation_edit_option_display_label($o)); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
        </fieldset>
      </div>
    </details>

    <div style="height:12px"></div>
    <details class="accordion" <?php echo !empty($selCriteria)?'open':''; ?>>
      <summary><span class="acc-title">Kriterien (fachspezifisch / LBV-orientiert)</span></summary>
      <div class="acc-body">
        <fieldset class="multi-field" style="margin-top:0">
          <legend>Kriterien (fachspezifisch / LBV-orientiert)</legend>
          <?php if(!$criteria): ?>
            <div class="muted">Noch keine Kriterien vorhanden.</div>
          <?php else: ?>
            <div class="multi-grid">
              <?php foreach($criteria as $c): $cid=(int)$c['id']; ?>
                <label class="multi-item">
                  <input type="checkbox" name="criteria_ids[]" value="<?php echo (int)$cid; ?>" <?php echo in_array($cid,$selCriteria,true)?'checked':''; ?>>
                  <span><?php echo h(($c['category']?($c['category'].': '):'').$c['label']); ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </fieldset>
      </div>
    </details>

    <div style="height:12px"></div>
    <fieldset class="multi-field">
      <legend>Als Fach-Preset speichern</legend>
      <div class="row" style="align-items:end">
        <div style="flex:1">
          <label class="muted">Preset-Name</label>
          <input class="input" name="preset_name" value="<?php echo h($preset_name_input); ?>" maxlength="120" placeholder="z.B. Reflexion mit Begriffen">
        </div>
        <div style="flex:0 0 auto">
          <label class="muted">&nbsp;</label>
          <button class="btn secondary" name="action" value="save_preset" formnovalidate>Aktuelle Auswahl als Preset speichern</button>
        </div>
      </div>
      <div class="small muted" style="margin-top:6px">Gespeichert werden Grund, Eindruck, Beobachtungsbereich, Leistungsart, Sozialform, Unterrichtsphase, Hausübung, Kurzbeschreibung und Kriterien. Schüler:in, Datum und Stunde bleiben außen vor. Presets gelten pro Fach.</div>
    </fieldset>

    <div class="participation-save-bar" style="position:static">
      <?php echo assessment_relevance_control($form_relevance, 'peRelevance', 'participationEditSaveBtn'); ?>
      <div class="participation-save-actions">
        <button class="btn" name="action" value="save" id="participationEditSaveBtn">Speichern</button>
        <a class="btn secondary" href="<?php echo h($bp); ?>/teacher/participation_list.php?class_id=<?php echo (int)$class_id; ?>&subject_id=<?php echo (int)$subject_id; ?>">Zur Liste</a>
        <button class="btn secondary" name="action" value="delete" onclick="return confirm('Eintrag wirklich löschen?')">Löschen</button>
      </div>
    </div>
  </form>

  <script>
  (function(){
    const form=document.querySelector('form[method="post"]');
    const boxes=Array.from(document.querySelectorAll('.groupCb'));
    const reason=document.getElementById('reasonSelect');
    const phase=document.getElementById('phaseSelect');

    function suggestedPedagogicalMode(){
      let suggested='formative';
      if(reason){
        const opt=reason.options[reason.selectedIndex];
        suggested=((opt && opt.getAttribute('data-suggest-mode')) || suggested);
      }
      if(phase){
        const opt=phase.options[phase.selectedIndex];
        const phaseSuggested=(opt && opt.getAttribute('data-suggest-mode')) || '';
        if(phaseSuggested) suggested=phaseSuggested;
      }
      return suggested === 'summative' ? 'summative' : 'formative';
    }

    function updatePedagogicalHint(){
      const suggested=suggestedPedagogicalMode();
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
        box.innerHTML='Auswahl eher <strong style="color:#b7791f">summativ</strong>; <strong style="color:#b7791f">negative</strong> Erfassung bei Eindruck/Relevanz ist hier möglich.';
        return;
      }
      if(impactKind === 'negative'){
        box.className='flash error';
        box.innerHTML='Auswahl eher <strong style="color:#c53030">formativ</strong>; daher <strong style="color:#c53030">keine negative</strong> Erfassung von Eindruck/Relevanz.';
        return;
      }
      box.className='flash info';
      box.innerHTML='Auswahl eher <strong style="color:#2f855a">formativ</strong>; daher <strong style="color:#2f855a">keine negative</strong> Erfassung von Eindruck/Relevanz.';
    }

    // boxes ist nur im Kompatibilitaetsmodus fuer Alteintraege belegt (siehe
    // $groupSelectionIsLegacy in der Seite); bei der aktuellen Einfachauswahl
    // gibt es keine .groupCb-Elemente. Die restliche Initialisierung
    // (Hinweisbox, Stunden-Datum-Abgleich, Formular-Absenden) darf davon
    // nicht abhaengen.
    if(boxes.length){
      boxes.forEach(cb=>{
        cb.addEventListener('change', ()=>{
          const checked=boxes.filter(box=>box.checked);
          if(checked.length>2){
            cb.checked=false;
            alert('Bitte höchstens zwei Beobachtungsbereiche auswählen.');
          }
        });
      });
    }
    if(reason){
      reason.addEventListener('change', updatePedagogicalHint);
    }
    if(phase){
      phase.addEventListener('change', updatePedagogicalHint);
    }
    const impact=document.getElementById('impactSelect');
    if(impact) impact.addEventListener('change', updatePedagogicalHint);
    updatePedagogicalHint();
    const lessonSelect=document.getElementById('lessonSelect');
    const eventDate=document.getElementById('eventDate');
    const eventDateHidden=document.getElementById('eventDateHidden');
    const eventDateLockHint=document.getElementById('eventDateLockHint');
    function setEventDateLocked(locked, dateValue){
      if(!eventDate) return;
      if(dateValue) eventDate.value=dateValue;
      if(eventDateHidden) eventDateHidden.value=eventDate.value;
      if(locked){
        eventDate.removeAttribute('name');
        eventDate.disabled=true;
        eventDate.setAttribute('aria-disabled','true');
        if(eventDateHidden) eventDateHidden.disabled=false;
      } else {
        eventDate.name='event_date';
        eventDate.disabled=false;
        eventDate.removeAttribute('aria-disabled');
        if(eventDateHidden) eventDateHidden.disabled=true;
      }
      eventDate.style.background=locked ? '#f1f5f9' : '';
      eventDate.style.cursor=locked ? 'not-allowed' : '';
      if(eventDateLockHint) eventDateLockHint.style.display=locked ? '' : 'none';
    }
    function selectedLessonDate(){
      if(!lessonSelect || parseInt(lessonSelect.value || '0',10)<=0) return '';
      const opt=lessonSelect.options[lessonSelect.selectedIndex];
      return opt ? (opt.getAttribute('data-date') || '') : '';
    }
    function syncEventDateFromLesson(){
      const dateValue=selectedLessonDate();
      if(dateValue){
        setEventDateLocked(true,dateValue);
      } else {
        setEventDateLocked(false,'');
      }
    }
    if(lessonSelect) lessonSelect.addEventListener('change', syncEventDateFromLesson);
    syncEventDateFromLesson();
    if(form){
      form.addEventListener('submit', (ev)=>{
        const submitter=ev.submitter;
        if(submitter && submitter.value==='save_preset') return;
        if(boxes.length){
          const checked=boxes.filter(box=>box.checked);
          if(checked.length===0){
            ev.preventDefault();
            alert('Bitte mindestens einen Beobachtungsbereich auswählen.');
          } else if(checked.length>2){
            ev.preventDefault();
            alert('Bitte höchstens zwei Beobachtungsbereiche auswählen.');
          }
        }
        // Bei der aktuellen Einfachauswahl (.groupAxisRadio) sorgt das
        // required-Attribut bereits fuer die native Formularvalidierung -
        // keine zusaetzliche JS-Pruefung noetig.
      });
    }
  })();
  </script>

  <div style="height:16px"></div>
  <h2>LBV-Tags (a–e)</h2>
  <div class="muted">Auto-Tags werden aus dem Eintrag abgeleitet. Manuelle Tags überschreiben automatisch.</div>

  <?php
    $labels=[
      'a'=>'a – Eingebundene muendliche/schriftliche/praktische/graphische Leistung',
      'b'=>'b – Sicherung des Unterrichtsertrages / Hausuebungen',
      'c'=>'c – Erarbeitung neuer Lehrstoffe',
      'd'=>'d – Erfassen und Verstehen',
      'e'=>'e – Einordnen und Anwenden'
    ];
  ?>

  <form method="post" style="margin-top:10px" <?php echo dirty_form_attrs(); ?>>
    <?php echo csrf_input(); ?>
    <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

    <fieldset class="multi-field">
      <legend>Auswahl</legend>
      <div class="multi-grid">
        <?php foreach($labels as $k=>$lab): ?>
          <label class="multi-item">
            <input type="checkbox" name="lbvo[]" value="<?php echo h($k); ?>" <?php echo in_array($k,$effective,true)?'checked':''; ?>>
            <span><?php echo h($lab); ?></span>
          </label>
        <?php endforeach; ?>
      </div>

      <div class="small muted" style="margin-top:8px">
        Auto: <?php echo $auto? h(implode('',$auto)) : '–'; ?> ·
        Manuell: <?php echo $manual? h(implode('',$manual)) : '–'; ?>
      </div>
    </fieldset>

    <div style="height:12px"></div>
    <button class="btn" name="action" value="lbvo_save">LBV-Tags speichern</button>
    <button class="btn secondary" name="action" value="lbvo_recalc" onclick="return confirm('Auto-Tags neu berechnen und manuelle Tags entfernen?')">Auto neu berechnen</button>
  </form>

</div></div></div>
<?php render_footer(); ?>
