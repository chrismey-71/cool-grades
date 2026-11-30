<?php
require_once __DIR__.'/../lib/layout.php';
require_once __DIR__.'/../lib/events.php';
require_once __DIR__.'/../lib/oral_assessments.php';
require_once __DIR__.'/../lib/school_years.php';
require_once __DIR__.'/../lib/assessment_weights.php';

$u=require_role('teacher');
$pdo=db();
$bp=cfg()['base_path'];

$id=(int)($_GET['id'] ?? $_POST['id'] ?? 0);
if(!$id){ http_response_code(400); exit('Fehlende ID.'); }

$st=$pdo->prepare("SELECT oa.*, c.name AS class_name, s.code AS subject_code, st.last_name, st.first_name
                   FROM oral_assessments oa
                   JOIN classes c ON c.id=oa.class_id
                   JOIN subjects s ON s.id=oa.subject_id
                   JOIN students st ON st.id=oa.student_id
                   WHERE oa.id=? AND oa.teacher_id=?");
$st->execute([$id,(int)$u['id']]);
$oral=$st->fetch();
if(!$oral){ http_response_code(404); exit('Eintrag nicht gefunden (oder nicht berechtigt).'); }
require_teacher_assignment($u,(int)$oral['class_id'],(int)$oral['subject_id']);
$assignmentReadOnly=!teacher_can_edit_assignment((int)$u['id'],(int)$oral['class_id'],(int)$oral['subject_id']) || class_is_readonly((array)(class_context($pdo,(int)$oral['class_id']) ?? []));

$class_id=(int)$oral['class_id'];
$subject_id=(int)$oral['subject_id'];

$students=load_class_students($pdo,$class_id,false);

// Historical rows saved before Noten were required only have an
// Eindruck/Relevanz impression and no grade. Kept read-only here for
// context; saving this form from now on always requires a real Note.
$legacyImpactLabel=trim((string)($oral['impact_label'] ?? ''));

$form_type=oral_assessment_normalize_type((string)$oral['assessment_type']);
$form_student_id=(int)$oral['student_id'];
$form_date=(string)$oral['assessment_date'];
$form_grade=($oral['grade'] !== null && (int)$oral['grade'] >= 1) ? (string)(int)$oral['grade'] : '';
$form_tendency=normalize_exam_grade_tendency((string)($oral['tendency'] ?? ''));
$form_remark=(string)($oral['remark'] ?? '');
$form_topic_area=(string)($oral['topic_area'] ?? '');
$form_questions=(string)($oral['questions'] ?? '');
$form_category=(string)($oral['category'] ?? '');
$form_title=(string)($oral['title'] ?? '');
$form_feedback=(string)($oral['feedback'] ?? '');
$form_weight=assessment_weight_multiplier_normalize($oral['weight_multiplier'] ?? 1);

$msg='';
$err='';
$fieldErrors=[];

if($_SERVER['REQUEST_METHOD']==='POST'){
  verify_csrf();
  require_teacher_active_assignment($u,(int)$oral['class_id'],(int)$oral['subject_id']);
  require_class_writable($pdo,(int)$oral['class_id']);
  $action=(string)($_POST['action'] ?? 'save');

  if($action==='delete'){
    $pdo->prepare("DELETE FROM oral_assessments WHERE id=? AND teacher_id=?")->execute([$id,(int)$u['id']]);
    emit_event('oral_assessment_deleted',[
      'oral_assessment_id'=>$id,
      'oral_type'=>$form_type,
      'student_id'=>$form_student_id,
      'class_id'=>$class_id,
      'subject_id'=>$subject_id,
    ]);
    header('Location: '.$bp.'/teacher/orals.php?'.http_build_query([
      'class_id'=>$class_id,
      'subject_id'=>$subject_id,
      'oral_type'=>$form_type,
    ]));
    exit;
  }

  if($action==='save'){
    $form_type=oral_assessment_normalize_type((string)($_POST['assessment_type'] ?? $form_type));
    $form_student_id=(int)($_POST['student_id'] ?? $form_student_id);
    $form_date=(string)($_POST['assessment_date'] ?? $form_date);
    $form_grade=(string)($_POST['grade'] ?? '');
    $form_tendency=normalize_exam_grade_tendency((string)($_POST['tendency'] ?? ''));
    $form_remark=trim((string)($_POST['remark'] ?? ''));
    $form_topic_area=trim((string)($_POST['topic_area'] ?? ''));
    $form_questions=trim((string)($_POST['questions'] ?? ''));
    $form_category=trim((string)($_POST['category'] ?? ''));
    $form_title=trim((string)($_POST['title'] ?? ''));
    $form_feedback=trim((string)($_POST['feedback'] ?? ''));
    $form_weight=assessment_weight_multiplier_normalize($_POST['weight_multiplier'] ?? $form_weight);

    if(!$form_student_id) $err='Bitte Schüler:in wählen.';
    elseif($form_student_id!==(int)$oral['student_id'] && !class_has_all_students($pdo,(int)$oral['class_id'],[$form_student_id])) $err='Die gewählte Person gehört nicht zu dieser Klasse.';
    elseif(!$form_date) $err='Bitte Datum wählen.';
    elseif($form_grade==='' || !preg_match('/^[1-5]$/', $form_grade)) $err='Bitte eine Note (1–5) wählen.';

    if($err===''){
      if($form_type==='ORAL_EXAM'){
        if($form_topic_area==='') $err='Bitte Themengebiet eingeben.';
        elseif($form_questions==='') $err='Bitte Fragen erfassen.';
      } else {
        if($form_category==='') $err='Bitte Kategorie eingeben.';
        elseif($form_title==='') $err='Bitte Thema/Titel eingeben.';
        elseif($form_feedback==='') $err='Bitte eine Rückmeldung erfassen.';
      }
    }

    if($err===''){
      try{
        $pdo->prepare("UPDATE oral_assessments
                       SET student_id=?, assessment_type=?, assessment_date=?, grade=?, tendency=?, remark=?, weight_multiplier=?,
                           topic_area=?, questions=?, category=?, title=?, feedback=?
                       WHERE id=? AND teacher_id=?")
          ->execute([
            $form_student_id,$form_type,$form_date,(int)$form_grade,$form_tendency!==''?$form_tendency:null,$form_remark!==''?$form_remark:null,$form_weight,
            $form_type==='ORAL_EXAM' ? $form_topic_area : null,
            $form_type==='ORAL_EXAM' ? $form_questions : null,
            $form_type==='ORAL_EXERCISE' ? $form_category : null,
            $form_type==='ORAL_EXERCISE' ? $form_title : null,
            $form_type==='ORAL_EXERCISE' ? $form_feedback : null,
            $id,(int)$u['id']
          ]);
        emit_event('oral_assessment_updated',[
          'oral_assessment_id'=>$id,
          'oral_type'=>$form_type,
          'student_id'=>$form_student_id,
          'class_id'=>$class_id,
          'subject_id'=>$subject_id,
          'grade'=>(int)$form_grade,
          'topic_area'=>$form_type==='ORAL_EXAM' ? $form_topic_area : null,
          'category'=>$form_type==='ORAL_EXERCISE' ? $form_category : null,
          'title'=>$form_type==='ORAL_EXERCISE' ? $form_title : null,
        ]);
        $msg='Gespeichert.';

        $st=$pdo->prepare("SELECT oa.*, c.name AS class_name, s.code AS subject_code, st.last_name, st.first_name
                           FROM oral_assessments oa
                           JOIN classes c ON c.id=oa.class_id
                           JOIN subjects s ON s.id=oa.subject_id
                           JOIN students st ON st.id=oa.student_id
                           WHERE oa.id=? AND oa.teacher_id=?");
        $st->execute([$id,(int)$u['id']]);
        $oral=$st->fetch();
        $legacyImpactLabel=trim((string)($oral['impact_label'] ?? ''));
        $form_type=oral_assessment_normalize_type((string)$oral['assessment_type']);
        $form_student_id=(int)$oral['student_id'];
        $form_date=(string)$oral['assessment_date'];
        $form_grade=($oral['grade'] !== null && (int)$oral['grade'] >= 1) ? (string)(int)$oral['grade'] : '';
        $form_tendency=normalize_exam_grade_tendency((string)($oral['tendency'] ?? ''));
        $form_remark=(string)($oral['remark'] ?? '');
        $form_topic_area=(string)($oral['topic_area'] ?? '');
        $form_questions=(string)($oral['questions'] ?? '');
        $form_category=(string)($oral['category'] ?? '');
        $form_title=(string)($oral['title'] ?? '');
        $form_feedback=(string)($oral['feedback'] ?? '');
        $form_weight=assessment_weight_multiplier_normalize($oral['weight_multiplier'] ?? 1);
      }catch(Exception $e){
        $err='Fehler beim Speichern: '.$e->getMessage();
      }
    }
  }
}

$summary_map=[
  'ORAL_EXAM'=>oral_assessment_summary('ORAL_EXAM'),
  'ORAL_EXERCISE'=>oral_assessment_summary('ORAL_EXERCISE'),
];
$summary_tooltip_map=[
  'ORAL_EXAM'=>oral_assessment_summary_tooltip('ORAL_EXAM'),
  'ORAL_EXERCISE'=>oral_assessment_summary_tooltip('ORAL_EXERCISE'),
];
$weight_multiplier_options = assessment_weight_multiplier_options();
$tendency_choices = exam_grade_tendency_choices();

render_header('Besondere mündliche Leistungsfeststellung bearbeiten',$u);
?>
<div class="grid"><div class="col-12"><div class="card">
  <h1>Besondere mündliche Leistungsfeststellung bearbeiten</h1>
  <?php if($assignmentReadOnly): ?><div class="notice">Historische Zuweisung: Diese Leistungsfeststellung ist nur lesbar. Neue Änderungen sind nicht möglich.</div><?php endif; ?>
  <div class="muted"><?php echo h($oral['class_name']); ?> · <?php echo h($oral['subject_code']); ?> · Schüler:in <b><?php echo h($oral['last_name'].', '.$oral['first_name']); ?></b></div>
  <?php if(legal_hints_enabled($u)): ?>
    <details class="accordion" id="oralSummaryCard" data-summary-exam="<?php echo h($summary_map['ORAL_EXAM']); ?>" data-summary-exercise="<?php echo h($summary_map['ORAL_EXERCISE']); ?>" data-tooltip-exam="<?php echo h($summary_tooltip_map['ORAL_EXAM']); ?>" data-tooltip-exercise="<?php echo h($summary_tooltip_map['ORAL_EXERCISE']); ?>" style="margin-top:10px">
      <summary>
        <span class="acc-title" id="oralSummaryRef" title="<?php echo h(oral_assessment_summary_tooltip($form_type)); ?>" style="cursor:help"><?php echo h(oral_assessment_summary_ref($form_type)); ?></span>
      </summary>
      <div class="acc-body">
        <div id="oralSummaryText"><?php echo oral_assessment_summary($form_type); ?></div>
      </div>
    </details>
  <?php endif; ?>

  <?php if($legacyImpactLabel !== ''): ?>
    <div class="notice" style="margin-top:10px">Historischer Eintrag: gespeicherter Eindruck/Relevanz-Wert „<?php echo h($legacyImpactLabel); ?>" aus der Zeit vor der Notenpflicht. Dieser Wert bleibt zur Nachvollziehbarkeit erhalten, zählt aber nicht mehr in die Notenberechnung. Bitte oben eine Note (1–5) für diesen Eintrag vergeben.</div>
  <?php endif; ?>

  <?php if($msg): ?><div class="flash success" style="margin-top:10px"><?php echo h($msg); ?></div><?php endif; ?>
  <?php if($err): ?><div class="flash error" style="margin-top:10px"><?php echo h($err); ?></div><?php endif; ?>

  <form method="post" style="margin-top:12px" <?php echo dirty_form_attrs($_SERVER['REQUEST_METHOD']==='POST' && $err!==''); ?>>
    <?php echo csrf_input(); ?>
    <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

    <div class="row" style="align-items:end">
      <div>
        <label class="muted">Datum</label>
        <input class="input" type="date" name="assessment_date" value="<?php echo h($form_date); ?>" required>
      </div>
      <div>
        <label class="muted">Art</label>
        <select class="input" name="assessment_type" id="oralTypeSelect" style="max-width:260px">
          <?php foreach(oral_assessment_types() as $type=>$label): ?>
            <option value="<?php echo h($type); ?>" <?php echo $form_type===$type?'selected':''; ?>><?php echo h($label); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="flex:1">
        <label class="muted">Schüler:in</label>
        <select class="input" name="student_id" required>
          <?php foreach($students as $s): $sid=(int)$s['id']; ?>
            <option value="<?php echo $sid; ?>" <?php echo $sid===$form_student_id?'selected':''; ?>><?php echo h($s['last_name'].', '.$s['first_name']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="muted">Gewicht</label>
        <select class="input" name="weight_multiplier" style="max-width:140px">
          <?php foreach($weight_multiplier_options as $weightValue => $weightLabel): ?>
            <option value="<?php echo h($weightValue); ?>" <?php echo abs($form_weight-(float)$weightValue)<0.001?'selected':''; ?>><?php echo h($weightLabel); ?></option>
          <?php endforeach; ?>
        </select>
        <div class="small muted">Optional für Umfang und Schwierigkeit.</div>
      </div>
    </div>

    <div style="height:12px"></div>
    <div class="row" style="align-items:end">
      <div>
        <label class="muted">Note (1–5)</label>
        <select class="input" name="grade" style="max-width:140px" required>
          <option value="">–</option>
          <?php for($i=1;$i<=5;$i++): ?>
            <option value="<?php echo $i; ?>" <?php echo ($form_grade!=='' && (string)$form_grade===(string)$i)?'selected':''; ?>><?php echo $i; ?></option>
          <?php endfor; ?>
        </select>
      </div>
      <div>
        <label class="muted">Tendenz</label>
        <select class="input" name="tendency" style="max-width:160px">
          <option value="">–</option>
          <?php foreach($tendency_choices as $value=>$label): ?>
            <option value="<?php echo h($value); ?>" <?php echo $form_tendency===$value?'selected':''; ?>><?php echo h($label); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="flex:1">
        <label class="muted">Bemerkung</label>
        <textarea class="input" name="remark" rows="2" placeholder="optional"><?php echo h($form_remark); ?></textarea>
      </div>
    </div>

    <div id="oralExamFields" style="<?php echo $form_type==='ORAL_EXAM'?'':'display:none'; ?>">
      <div style="height:12px"></div>
      <label class="muted">Themengebiet</label>
      <input class="input" name="topic_area" value="<?php echo h($form_topic_area); ?>">

      <div style="height:12px"></div>
      <label class="muted">Fragen</label>
      <textarea class="input" name="questions" rows="5"><?php echo h($form_questions); ?></textarea>
    </div>

    <div id="oralExerciseFields" style="<?php echo $form_type==='ORAL_EXERCISE'?'':'display:none'; ?>">
      <div style="height:12px"></div>
      <label class="muted">Kategorie</label>
      <input class="input" name="category" value="<?php echo h($form_category); ?>">

      <div style="height:12px"></div>
      <label class="muted">Thema / Titel</label>
      <input class="input" name="title" value="<?php echo h($form_title); ?>">

      <div style="height:12px"></div>
      <label class="muted">Rückmeldung</label>
      <textarea class="input" name="feedback" rows="4" placeholder="z.B. Das Referat wird mit Gut beurteilt. Inhalt und Gliederung waren sehr überzeugend; bei der eigenständigen Anwendung auf das Fallbeispiel bestanden noch kleinere Unsicherheiten."><?php echo h($form_feedback); ?></textarea>
      <div class="small muted" style="margin-top:6px">Kurze schriftliche Rückmeldung, die die vergebene Note nachvollziehbar begründet.</div>
    </div>

    <div style="height:14px"></div>
    <button class="btn" name="action" value="save">Speichern</button>
    <a class="btn secondary" href="<?php echo h($bp); ?>/teacher/orals.php?class_id=<?php echo (int)$class_id; ?>&subject_id=<?php echo (int)$subject_id; ?>&oral_type=<?php echo h($form_type); ?>">Zur Übersicht</a>
    <button class="btn secondary" name="action" value="delete" onclick="return confirm('Leistungsfeststellung wirklich löschen?')">Löschen</button>
  </form>

  <script>
  (function(){
    var select=document.getElementById('oralTypeSelect');
    var examFields=document.getElementById('oralExamFields');
    var exerciseFields=document.getElementById('oralExerciseFields');
    var summaryCard=document.getElementById('oralSummaryCard');
    var summaryText=document.getElementById('oralSummaryText');
    var summaryRef=document.getElementById('oralSummaryRef');
    if(!select || !examFields || !exerciseFields || !summaryCard || !summaryText || !summaryRef) return;

    function render(){
      var type=select.value === 'ORAL_EXERCISE' ? 'ORAL_EXERCISE' : 'ORAL_EXAM';
      examFields.style.display = type === 'ORAL_EXAM' ? '' : 'none';
      exerciseFields.style.display = type === 'ORAL_EXERCISE' ? '' : 'none';
      summaryRef.textContent = type === 'ORAL_EXAM' ? '§ 5 LBV' : '§ 6 LBV';
      summaryRef.title = type === 'ORAL_EXAM'
        ? (summaryCard.getAttribute('data-tooltip-exam') || '')
        : (summaryCard.getAttribute('data-tooltip-exercise') || '');
      summaryText.innerHTML = type === 'ORAL_EXAM'
        ? (summaryCard.getAttribute('data-summary-exam') || '')
        : (summaryCard.getAttribute('data-summary-exercise') || '');
    }

    select.addEventListener('change', render);
    render();
  })();
  </script>

</div></div></div>
<?php render_footer(); ?>
