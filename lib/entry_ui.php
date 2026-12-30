<?php
require_once __DIR__.'/helpers.php';

// Gemeinsame Bausteine der drei Erfassungsfenster Mitarbeit
// (teacher/participation_new.php), Lernrückmeldung
// (teacher/learning_feedback.php) und Kompetenz (teacher/competence_quick.php).
// Alle drei sind gleich aufgebaut:
//   1. Umschalter Mitarbeit | Lernrückmeldung | Kompetenz
//   2. Kopf: "Klasse · Fach", darunter Stunde bzw. Datum, rechts Links;
//      "ändern" klappt die Auswahl von Klasse, Fach (und ggf. Datum) auf
//   3. "Wer?" mit Mehrere | Liste | Sitzplan
//   4. Eintrag: am Desktop rechts daneben, am Smartphone als Fenster von unten
// Die Gestaltung liegt in assets/app.css (.pn-*), das Verhalten von Fenster,
// Mehrfachauswahl und Ansicht in assets/entry_ui.js.

/**
 * Klassen und Fächer, die die Lehrkraft im laufenden Schuljahr ihres
 * Arbeitsbereichs aktiv unterrichtet (gleiche Quelle wie Dashboard).
 * Rückgabe: ['classes'=>[...], 'subjects'=>[...], 'subjectClassIds'=>[subject_id=>[class_id,...]]]
 */
function entry_class_subject_choices(PDO $pdo, int $teacherId): array {
  $selectedSchoolId = teacher_school_context_id($pdo, $teacherId);
  $currentSchoolYearId = school_year_current_id($pdo, $selectedSchoolId);
  $classes = load_teacher_classes($pdo, $teacherId, $currentSchoolYearId, false, false, false, $selectedSchoolId);

  $sql = "SELECT DISTINCT c.id AS class_id, s.id AS subject_id, s.code, s.name
          FROM teacher_assignments ta
          JOIN classes c ON c.id=ta.class_id
          JOIN school_forms sf ON sf.id=c.school_form_id
          JOIN subjects s ON s.id=ta.subject_id
          WHERE ta.teacher_id=? AND ta.status='active' AND c.school_period_set_id=? AND c.is_archived=0 AND c.is_departed=0";
  $params = [$teacherId, $currentSchoolYearId];
  if($selectedSchoolId > 0){ $sql .= " AND sf.school_id=?"; $params[] = $selectedSchoolId; }
  $sql .= " ORDER BY s.code";
  $st = $pdo->prepare($sql);
  $st->execute($params);
  $subjects = []; $subjectClassIds = [];
  foreach($st->fetchAll() as $row){
    $sid = (int)$row['subject_id'];
    if(!isset($subjectClassIds[$sid])){
      $subjectClassIds[$sid] = [];
      $subjects[] = ['id'=>$sid, 'code'=>$row['code'], 'name'=>$row['name']];
    }
    $subjectClassIds[$sid][] = (int)$row['class_id'];
  }
  return ['classes'=>$classes, 'subjects'=>$subjects, 'subjectClassIds'=>$subjectClassIds];
}

/**
 * Kopf eines Erfassungsfensters mit aufklappbarer Auswahl von Klasse/Fach.
 * $o: action (URL des Formulars), class (Zeile|null), subject (Zeile|null),
 *     sub (Text unter dem Titel), subTitle (Tooltip), links ([[label, href], ...]),
 *     extraHtml (z. B. § 4 LBV), choices (entry_class_subject_choices()),
 *     date (Wert|null: zeigt ein Datumsfeld), dateMax, hidden ([name=>value]),
 *     guardAttrs (Attribute fürs Formular), changeOpen (bool)
 */
function entry_context_header(array $o): string {
  $class = $o['class'] ?? null;
  $subject = $o['subject'] ?? null;
  $has = $class && $subject;
  $choices = $o['choices'] ?? ['classes'=>[], 'subjects'=>[], 'subjectClassIds'=>[]];
  $classId = $has ? (int)$class['id'] : 0;
  $subjectId = $has ? (int)$subject['id'] : 0;

  $html = '<div class="pn-head">';
  $html .= '<div class="pn-head-main">';
  $html .= '<h1 class="pn-title">'.($has ? h($class['name']).' · '.h($subject['code']) : 'Klasse und Fach wählen').'</h1>';
  if($has && ($o['sub'] ?? '') !== ''){
    $html .= '<div class="pn-head-sub"'.(($o['subTitle'] ?? '') !== '' ? ' title="'.h($o['subTitle']).'"' : '').'>'.h($o['sub']).'</div>';
  }
  $html .= '</div>';
  $html .= '<div class="pn-head-links">';
  foreach(($o['links'] ?? []) as $link){
    $html .= '<a href="'.h($link[1]).'">'.h($link[0]).'</a>';
  }
  $html .= (string)($o['extraHtml'] ?? '');
  $html .= '</div></div>';

  $open = !$has || !empty($o['changeOpen']);
  $html .= '<details class="pn-context"'.($open ? ' open' : '').'>';
  $html .= '<summary>'.($has ? 'Klasse, Fach'.(array_key_exists('date', $o) && $o['date'] !== null ? ' oder Datum' : '').' ändern' : 'Auswahl').'</summary>';
  $html .= '<form method="get" action="'.h($o['action'] ?? '').'" class="pn-context-form" '.($o['guardAttrs'] ?? '').'>';
  foreach(($o['hidden'] ?? []) as $name => $value){
    $html .= '<input type="hidden" name="'.h($name).'" value="'.h((string)$value).'">';
  }
  $html .= '<div><label class="pn-small" for="pnCtxClass">Klasse</label><select class="input" name="class_id" id="pnCtxClass"><option value="0">–</option>';
  foreach($choices['classes'] as $c){
    $html .= '<option value="'.(int)$c['id'].'"'.($classId === (int)$c['id'] ? ' selected' : '').'>'.h($c['name']).'</option>';
  }
  $html .= '</select></div>';
  $html .= '<div><label class="pn-small" for="pnCtxSubject">Fach</label><select class="input" name="subject_id" id="pnCtxSubject"><option value="0">–</option>';
  foreach($choices['subjects'] as $s){
    $html .= '<option value="'.(int)$s['id'].'" data-class-ids="'.h(implode(',', $choices['subjectClassIds'][$s['id']] ?? [])).'"'.($subjectId === (int)$s['id'] ? ' selected' : '').'>'.h($s['code'].' – '.$s['name']).'</option>';
  }
  $html .= '</select></div>';
  if(array_key_exists('date', $o) && $o['date'] !== null){
    $html .= '<div><label class="pn-small" for="pnCtxDate">Datum</label><input class="input" type="date" name="date" id="pnCtxDate" value="'.h((string)$o['date']).'"'.(($o['dateMax'] ?? '') !== '' ? ' max="'.h($o['dateMax']).'"' : '').'></div>';
  }
  $html .= '<div class="pn-context-submit"><button class="btn">Anzeigen</button></div>';
  $html .= '</form></details>';
  $html .= <<<'JS'
<script>
(function(){
  var c=document.getElementById('pnCtxClass'), s=document.getElementById('pnCtxSubject');
  if(!c||!s) return;
  function upd(){
    var ok=false;
    Array.prototype.forEach.call(s.options,function(o){
      if(o.value==='0'){ o.hidden=false; o.disabled=false; if(o.selected) ok=true; return; }
      var allowed=c.value==='0' || String(o.getAttribute('data-class-ids')||'').split(',').indexOf(c.value)!==-1;
      o.hidden=!allowed; o.disabled=!allowed; if(allowed&&o.selected) ok=true;
    });
    if(!ok) s.value='0';
  }
  c.addEventListener('change',upd); upd();
})();
</script>
JS;
  return $html;
}

/**
 * Kopfzeile von "Wer?" mit Mehrere | Liste | Sitzplan (identisch in allen
 * drei Fenstern). $hasPlan: Sitzplan vorhanden (sonst nur Liste).
 */
function entry_picker_head(bool $hasPlan): string {
  $html = '<div class="pn-section-head">';
  $html .= '<h2 class="pn-h2" id="pnStudentsTitle">Wer?</h2>';
  // Mehrfachauswahl ist Standard: jeder Tipp nimmt eine Person dazu oder
  // heraus; „Erfassen“ in der Leiste unten öffnet das Eingabefenster.
  $html .= '<span class="pn-section-hint" id="pnPickHint">Personen antippen, dann „Erfassen“</span>';
  $html .= '<div class="pn-tools">';
  if($hasPlan){
    $html .= '<button type="button" class="pn-tool" id="studentViewListBtn" data-entry-view="list" aria-pressed="false">Liste</button>';
    $html .= '<button type="button" class="pn-tool" id="studentViewSeatBtn" data-entry-view="seat" aria-pressed="true">Sitzplan</button>';
  }
  $html .= '</div></div>';
  return $html;
}

/**
 * Sitzplan-Raster (klassisches Design) mit einheitlichen Plätzen. $onclick
 * ist der Name der JS-Funktion, die mit der student_id aufgerufen wird.
 */
function entry_seat_grid(array $plan, string $onclick): string {
  $cols = max(1, (int)$plan['columns']);
  $html = '<div class="pn-seat-scroll"><div class="seating-grid pn-seat-grid'.($cols > 6 ? ' pn-seat-grid-wide' : '').'" style="--pn-cols:'.$cols.'">';
  for($r = 1; $r <= (int)$plan['rows']; $r++){
    for($c = 1; $c <= (int)$plan['columns']; $c++){
      $seat = $plan['seats_by_position'][$c.'_'.$r] ?? null;
      if($seat){
        $sid = (int)$seat['student_id'];
        $html .= '<button type="button" class="seatBox pn-seat" data-student-id="'.$sid.'" onclick="'.h($onclick).'('.$sid.')">'
          .'<span class="pn-seat-last">'.h($seat['last_name']).'</span>'
          .'<span class="pn-seat-first">'.h($seat['first_name']).'</span>'
          .'<span class="pn-seat-count"></span></button>';
      } else {
        $html .= '<div class="pn-seat-empty" aria-hidden="true"></div>';
      }
    }
  }
  $html .= '</div></div><div class="pn-board-label">Tafel · Lehrertisch</div>';
  return $html;
}

/** Hinweiszeile unter "Wer?" (gleicher Wortlaut in allen drei Fenstern). */
function entry_done_legend(string $when = 'heute'): string {
  return '<div class="pn-rated-hint" id="studentAlreadyRatedHint">Grün = '.h($when).' schon erfasst.</div>';
}
