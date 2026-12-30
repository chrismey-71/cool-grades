<?php
require_once __DIR__.'/../lib/layout.php';
require_once __DIR__.'/../lib/events.php';
require_once __DIR__.'/../lib/school_years.php';
require_once __DIR__.'/../lib/schools.php';
require_once __DIR__.'/../lib/seating_plans.php';
require_once __DIR__.'/../lib/competence_observations.php';
require_once __DIR__.'/../lib/learning_feedback.php';
require_once __DIR__.'/../lib/entry_ui.php';

$u=require_role('teacher');
$pdo=db();
$bp=cfg()['base_path'];
$teacherId=(int)$u['id'];

$class_id=(int)($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
$subject_id=(int)($_GET['subject_id'] ?? $_POST['subject_id'] ?? 0);
$today=date('Y-m-d');

// AJAX-Speichern einer Tag-Auswahl. Eine Person: die Auswahl ersetzt die
// Notiz des Tages (leere Auswahl löscht sie). Mehrere Personen ("Mehrere"):
// die gewählten Tags werden bei allen ergänzt, bestehende bleiben erhalten.
if($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['action'] ?? '')==='save_tags'){
  header('Content-Type: application/json; charset=utf-8');
  try{
    verify_csrf();
    if($class_id<=0 || $subject_id<=0) throw new RuntimeException('Bitte zuerst Klasse und Fach wählen.');
    require_teacher_active_assignment($u,$class_id,$subject_id);

    $studentIds=json_decode((string)($_POST['student_ids'] ?? ''),true);
    if(!is_array($studentIds) || !$studentIds) $studentIds=[(int)($_POST['student_id'] ?? 0)];
    $studentIds=array_values(array_unique(array_filter(array_map('intval',$studentIds),fn($v)=>$v>0)));
    if(!$studentIds) throw new RuntimeException('Bitte mindestens eine Person wählen.');
    if(!class_has_all_students($pdo,$class_id,$studentIds)) throw new RuntimeException('Mindestens eine Person gehört nicht zu dieser Klasse.');

    $tagIds=json_decode((string)($_POST['tag_ids'] ?? '[]'),true);
    if(!is_array($tagIds)) $tagIds=[];
    $merge=count($studentIds)>1;
    $existing=$merge ? competence_observations_for_day($pdo,$teacherId,$class_id,$subject_id,$today) : [];

    $result=[];
    $pdo->beginTransaction();
    try{
      foreach($studentIds as $sid){
        $ids=$merge ? array_merge($existing[$sid]['tag_ids'] ?? [], $tagIds) : $tagIds;
        $result[(string)$sid]=competence_save_student_tags($pdo,$teacherId,$sid,$class_id,$subject_id,$today,$ids);
      }
      $pdo->commit();
    }catch(Throwable $e){ $pdo->rollBack(); throw $e; }

    emit_event('teacher_competence_observation_saved',[
      'class_id'=>$class_id,'subject_id'=>$subject_id,'student_count'=>count($studentIds),
      'observation_date'=>$today,'tag_count'=>count($tagIds),
    ]);
    echo json_encode(['ok'=>true,'students'=>(object)$result]);
  }catch(Throwable $e){
    http_response_code(400);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
  }
  exit;
}

// Aufbau identisch mit Mitarbeit und Lernrückmeldung (lib/entry_ui.php).
$choices=entry_class_subject_choices($pdo,$teacherId);

$class=null; $subject=null; $err='';
if($class_id>0 && $subject_id>0){
  $st=$pdo->prepare("SELECT * FROM classes WHERE id=?"); $st->execute([$class_id]); $class=$st->fetch();
  $st=$pdo->prepare("SELECT * FROM subjects WHERE id=?"); $st->execute([$subject_id]); $subject=$st->fetch();
  if(!$class || !$subject){
    $err='Klasse/Fach ungültig.'; $class=null; $subject=null; $class_id=0; $subject_id=0;
  } else {
    require_teacher_active_assignment($u,$class_id,$subject_id);
  }
}

$tagsByCategory=competence_tags_by_category($pdo);
$categoryLabels=competence_category_labels();

$students=[]; $plan=null; $studentsData=[];
if($class && $subject){
  $students=load_class_students($pdo,$class_id,false);
  $plans=load_teacher_seating_plans($pdo,$teacherId,$class_id,$subject_id);
  $plan=$plans[0] ?? null; // zuletzt verwendeter Sitzplan, rein lesend
  $dayData=competence_observations_for_day($pdo,$teacherId,$class_id,$subject_id,$today);
  foreach($students as $stu){
    $sid=(int)$stu['id'];
    $studentsData[]=[
      'id'=>$sid,
      'name'=>$stu['last_name'].', '.$stu['first_name'],
      'first'=>(string)$stu['first_name'],
      'tagIds'=>$dayData[$sid]['tag_ids'] ?? [],
    ];
  }
}
$hasContext=$class && $subject;

render_header('Kompetenz-Beobachtung',$u);
?>
<div class="grid"><div class="col-12"><div class="card pn-page pn-mode-competence">
  <?php echo entry_mode_tabs('competence', $bp, (int)$class_id, (int)$subject_id); ?>
  <?php
    $links=[];
    if($hasContext) $links[]=['Kompetenzprofil',$bp.'/teacher/competence_profile.php?'.http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id])];
    echo entry_context_header([
      'action'=>$bp.'/teacher/competence_quick.php',
      'class'=>$class,'subject'=>$subject,
      'sub'=>'Heute, '.date('d.m.Y'),
      'links'=>$links,
      'choices'=>$choices,
      'guardAttrs'=>teacher_assignment_guard_attrs($u),
    ]);
  ?>
  <?php if($err): ?><div class="flash error"><?php echo h($err); ?></div><?php endif; ?>

  <?php if($hasContext): ?>
  <div class="pn-layout">
    <section class="pn-students" aria-labelledby="pnStudentsTitle">
      <?php echo entry_picker_head((bool)$plan); ?>
      <?php echo entry_done_legend('heute'); ?>

      <div id="studentListView"<?php echo $plan?' style="display:none"':''; ?>>
        <input class="input pn-search" id="studentSearch" placeholder="Name suchen …" aria-label="Schüler:in suchen">
        <div class="pn-student-grid">
          <?php foreach($studentsData as $sd): ?>
            <button type="button" class="pn-student seatBox studentItem" data-student-id="<?php echo (int)$sd['id']; ?>" data-name="<?php echo h(strtolower($sd['name'])); ?>" onclick="cqPick(<?php echo (int)$sd['id']; ?>)">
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
          <div class="cs-viewwrap" id="cqSeatingView"></div>
          <script src="<?php echo h($bp); ?>/assets/seating_layout.js?v=<?php echo h(_asset_v('assets/seating_layout.js')); ?>"></script>
          <script>
          (function(){
            var d=<?php echo json_encode(seating_plan_client_data($plan), JSON_HEX_TAG|JSON_HEX_AMP); ?>;
            window.CoolSeating.mountView(document.getElementById('cqSeatingView'),{
              layout:d.layout, seats:d.seats,
              students:<?php echo json_encode(seating_plan_client_students($students), JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP); ?>,
              onSeatClick:function(id){ window.cqPick && window.cqPick(id); }
            });
          })();
          </script>
        <?php elseif($plan): ?>
          <?php echo entry_seat_grid($plan,'cqPick'); ?>
        <?php endif; ?>
      </div>

      <div class="pn-student-foot">
        <button type="button" class="pn-chip pn-chip-quiet" onclick="cqClear()">Auswahl leeren</button>
        <span class="pn-foot-links">
          <a href="<?php echo h($bp); ?>/teacher/seating_plan.php?<?php echo h(http_build_query(['class_id'=>$class_id,'subject_id'=>$subject_id])); ?>"><?php echo $plan?'Sitzpläne':'Sitzplan anlegen'; ?></a>
        </span>
      </div>
    </section>

    <div class="pn-sheet-backdrop" id="pnBackdrop" hidden></div>
    <form class="pn-entry" id="pnEntry" aria-labelledby="pnEntryTitle" novalidate>
      <div class="pn-entry-head">
        <div class="pn-entry-head-text">
          <div class="pn-kicker" id="pnEntryTitle">Kompetenz-Notiz · ohne Note</div>
          <div class="pn-selected" id="pnSelected" aria-live="polite">Noch niemand ausgewählt</div>
        </div>
        <button type="button" class="pn-sheet-close" id="pnSheetClose" aria-label="Schließen">&times;</button>
      </div>
      <div class="pn-entry-body">
        <div class="pn-small" id="cqModeHint">Antippen, was dir heute aufgefallen ist. Erneutes Speichern am selben Tag ersetzt die Auswahl.</div>
        <?php foreach($categoryLabels as $cat=>$label): ?>
          <?php if(!empty($tagsByCategory[$cat])): ?>
            <div class="pn-field" data-tone="<?php echo h($cat); ?>">
              <div class="pn-label cq-cat-label cq-cat-<?php echo h($cat); ?>"><span class="cq-dot cq-cat-<?php echo h($cat); ?>"></span><?php echo h($label); ?></div>
              <div class="pn-chiprow">
                <?php foreach($tagsByCategory[$cat] as $tag): ?>
                  <button type="button" class="pn-chip cq-tag cq-cat-<?php echo h($cat); ?>" data-tag-id="<?php echo (int)$tag['id']; ?>" aria-pressed="false"><?php echo h($tag['label']); ?></button>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <div class="pn-error" id="pnError" role="alert" hidden></div>
      <div class="participation-save-bar pn-savebar">
        <div class="participation-save-actions">
          <button type="submit" class="btn main" id="cqSaveBtn">Speichern</button>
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
  var classId=<?php echo (int)$class_id; ?>, subjectId=<?php echo (int)$subject_id; ?>;
  var students=<?php echo json_encode($studentsData, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP); ?>;
  var byId={}; students.forEach(function(s){ byId[String(s.id)]=s; });
  var picked=new Set();
  var $=function(id){ return document.getElementById(id); };

  function renderSeat(id){
    var s=byId[String(id)]; if(!s) return;
    var done=(s.tagIds||[]).length>0, sel=picked.has(String(id));
    document.querySelectorAll('.seatBox[data-student-id="'+id+'"]').forEach(function(el){
      el.classList.toggle('is-selected', sel); el.classList.toggle('is-rated', !sel && done);
      el.setAttribute('aria-pressed', sel?'true':'false');
      var c=el.querySelector('.pn-seat-count'); if(c) c.textContent = done ? '✓ heute' : '';
    });
    document.querySelectorAll('.cs-seat[data-student-id="'+id+'"]').forEach(function(el){
      el.classList.toggle('cs-on', sel); el.classList.toggle('cs-rated', !sel && done);
    });
  }
  function renderAll(){ students.forEach(function(s){ renderSeat(s.id); }); }

  function setTags(ids){
    document.querySelectorAll('.cq-tag').forEach(function(b){
      var on=ids.indexOf(parseInt(b.getAttribute('data-tag-id'),10))!==-1;
      b.classList.toggle('is-on', on); b.setAttribute('aria-pressed', on?'true':'false');
    });
  }
  function selectedTags(){ return Array.from(document.querySelectorAll('.cq-tag.is-on')).map(function(b){ return parseInt(b.getAttribute('data-tag-id'),10); }); }
  document.querySelectorAll('.cq-tag').forEach(function(b){
    b.addEventListener('click', function(){ var on=!b.classList.contains('is-on'); b.classList.toggle('is-on', on); b.setAttribute('aria-pressed', on?'true':'false'); $('pnError').hidden=true; });
  });

  function onSelection(){
    var ids=Array.from(picked);
    $('pnSelected').textContent = ids.length===0 ? 'Noch niemand ausgewählt'
      : (ids.length<=3 ? ids.map(function(i){ return byId[i].name; }).join(' · ') : ids.length+' Personen ausgewählt');
    // Eine Person: ihre heutige Notiz laden. Mehrere: Tags werden ergänzt.
    if(ids.length===1) setTags(byId[ids[0]].tagIds||[]);
    else if(ids.length===0) setTags([]);
    $('cqModeHint').textContent = ids.length>1
      ? 'Die gewählten Tags werden bei allen '+ids.length+' Personen ergänzt; bestehende Notizen bleiben erhalten.'
      : 'Antippen, was dir heute aufgefallen ist. Erneutes Speichern am selben Tag ersetzt die Auswahl.';
    $('cqSaveBtn').textContent = ids.length>1 ? 'Für '+ids.length+' speichern' : 'Speichern';
    $('pnError').hidden=true;
    document.querySelector('.pn-students').classList.remove('has-error');
  }
  window.cqPick=function(id){
    if(!byId[String(id)]) return;
    var before=Array.from(picked), wasMany=picked.size>1;
    var added=UI.pick(picked, id);
    before.concat([String(id)]).forEach(renderSeat);
    if(UI.multi && picked.size===2 && !wasMany) setTags([]);
    onSelection();
    UI.changed(added);
  };
  window.cqClear=function(){ var b=Array.from(picked); picked.clear(); b.forEach(renderSeat); onSelection(); UI.changed('', true); };

  $('pnEntry').addEventListener('submit', function(ev){
    ev.preventDefault();
    var ids=Array.from(picked);
    if(!ids.length){
      $('pnError').textContent='Noch offen: Person.'; $('pnError').hidden=false;
      document.querySelector('.pn-students').classList.add('has-error');
      UI.close();
      return;
    }
    var tags=selectedTags();
    if(ids.length>1 && !tags.length){ $('pnError').textContent='Bitte mindestens einen Tag antippen.'; $('pnError').hidden=false; return; }
    var fd=new FormData();
    fd.append('action','save_tags'); fd.append('class_id',classId); fd.append('subject_id',subjectId);
    fd.append('student_ids', JSON.stringify(ids.map(Number))); fd.append('tag_ids', JSON.stringify(tags));
    var t=document.querySelector('meta[name="csrf-token"]'); fd.append('_csrf', t?t.getAttribute('content'):'');
    $('cqSaveBtn').disabled=true;
    fetch(bp+'/teacher/competence_quick.php',{method:'POST',body:fd,credentials:'same-origin'})
      .then(function(r){ return r.json().catch(function(){ return {ok:false,error:'Unerwartete Antwort vom Server. Bitte Seite neu laden.'}; }); })
      .catch(function(){ return {ok:false,error:'Keine Verbindung. Bitte erneut versuchen.'}; })
      .then(function(res){
        $('cqSaveBtn').disabled=false;
        if(!res.ok){ $('pnError').textContent=res.error||'Speichern fehlgeschlagen.'; $('pnError').hidden=false; return; }
        Object.keys(res.students||{}).forEach(function(k){ if(byId[k]) byId[k].tagIds=res.students[k]||[]; });
        var msg = ids.length===1 ? (tags.length ? 'Gespeichert für '+byId[ids[0]].first+'.' : 'Notiz von '+byId[ids[0]].first+' gelöscht.') : 'Gespeichert für '+ids.length+' Personen.';
        picked.clear(); ids.forEach(renderSeat); onSelection();
        UI.close(false); if(UI.multi) UI.setMulti(false);
        UI.toast(msg);
      });
  });

  var search=$('studentSearch');
  if(search) search.addEventListener('input', function(){
    var q=search.value.toLowerCase().trim();
    document.querySelectorAll('#studentListView .studentItem').forEach(function(el){ el.style.display=(!q || (el.getAttribute('data-name')||'').indexOf(q)!==-1)?'':'none'; });
  });

  UI.init({ count: function(){ return picked.size; }, names: function(){ return Array.from(picked).map(function(i){ var s=byId[i]; return s ? String(s.name).split(',').reverse().join(' ').trim() : ''; }); }, clear: function(){ cqClear(); }, only: function(id){ var b=Array.from(picked); picked.clear(); picked.add(String(id)); b.concat([String(id)]).forEach(renderSeat); onSelection(); }, onView: renderAll });
  renderAll(); onSelection();
})();
</script>
<?php endif; ?>

<?php render_footer(); ?>
