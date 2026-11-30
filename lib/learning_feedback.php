<?php
require_once __DIR__.'/helpers.php';

// Formative Lernrückmeldung (GitHub-Issue #4). Datenmodell siehe
// migrations/2026-11-28_formative_feedback.sql.
//
// Zwei Bausteine:
// 1) Kennzeichnung der Bewertungsrelevanz je Mitarbeitseintrag
//    (participation_events.assessment_relevance). Nur 'graded' fließt in den
//    MA-Vorschlag (lib/report_evaluation.php) ein.
// 2) Strukturierte Lernrückmeldungen (learning_feedback) mit wiederverwendbaren
//    Lernzielen (learning_goals), erfasst über teacher/learning_feedback.php.
//
// Vorbereitet, aber bewusst noch ohne Funktion:
// - #8 Selbst-/Peer-Feedback: learning_feedback.author_role und
//   visible_to_student. Solange es keinen Zugang für Schüler:innen gibt,
//   schreibt die App immer 'teacher' bzw. 0.
// - #10 Lernentwicklungsansicht: learning_feedback_level_rank() liefert die
//   Reihenfolge der Lernstand-Stufen für einen späteren Verlauf je Lernziel.

/* ------------------------------------------------------------------ */
/* Bewertungsrelevanz von Mitarbeitseinträgen                          */
/* ------------------------------------------------------------------ */

function assessment_relevance_choices(): array {
  return [
    'graded' => 'Zählt für die Note',
    'formative' => 'Nur Lernrückmeldung',
    'private' => 'Private Notiz',
  ];
}

/** Kurzform für enge Stellen (Listen-Badges, Smartphone). */
function assessment_relevance_short_label(?string $value): string {
  $short = [
    'graded' => 'zählt',
    'formative' => 'Lernrückmeldung',
    'private' => 'privat',
  ];
  return $short[assessment_relevance_normalize($value)];
}

/** Unbekannte oder leere Werte gelten als bewertungsrelevant (Altbestand). */
function assessment_relevance_normalize(?string $value): string {
  $value = trim((string)$value);
  return array_key_exists($value, assessment_relevance_choices()) ? $value : 'graded';
}

function assessment_relevance_label(?string $value): string {
  return assessment_relevance_choices()[assessment_relevance_normalize($value)];
}

/** Ein Satz zur Wirkung, direkt neben der Auswahl angezeigt. */
function assessment_relevance_effect_text(?string $value): string {
  switch(assessment_relevance_normalize($value)){
    case 'formative':
      return 'Zählt nicht für die Note. Erscheint in der Auswertung unter „Formative Lernrückmeldungen“.';
    case 'private':
      return 'Zählt nicht für die Note. Nur für dich sichtbar, nie im Druck oder PDF.';
    default:
      return 'Fließt in den MA-Vorschlag ein.';
  }
}

function assessment_relevance_counts_for_grade(?string $value): bool {
  return assessment_relevance_normalize($value) === 'graded';
}

/* ------------------------------------------------------------------ */
/* Lernstand-Stufen                                                    */
/* ------------------------------------------------------------------ */

/** Ordinale Stufen ohne Notencharakter, in aufsteigender Reihenfolge. */
function learning_feedback_level_choices(): array {
  return [
    'not_yet' => 'noch nicht erreicht',
    'partly' => 'teilweise erreicht',
    'mostly' => 'weitgehend erreicht',
    'secure' => 'sicher erreicht',
  ];
}

function learning_feedback_level_short_choices(): array {
  return [
    'not_yet' => 'noch nicht',
    'partly' => 'teilweise',
    'mostly' => 'weitgehend',
    'secure' => 'sicher',
  ];
}

function learning_feedback_level_normalize(?string $value): string {
  $value = trim((string)$value);
  return array_key_exists($value, learning_feedback_level_choices()) ? $value : '';
}

function learning_feedback_level_label(?string $value): string {
  $value = learning_feedback_level_normalize($value);
  return $value === '' ? '' : learning_feedback_level_choices()[$value];
}

/** 1..4 für einen späteren Verlauf (#10), 0 = keine Stufe gewählt. */
function learning_feedback_level_rank(?string $value): int {
  $value = learning_feedback_level_normalize($value);
  if($value === '') return 0;
  return (int)array_search($value, array_keys(learning_feedback_level_choices()), true) + 1;
}

/* ------------------------------------------------------------------ */
/* Lernziele                                                           */
/* ------------------------------------------------------------------ */

function learning_feedback_clip(string $text, int $max): string {
  $text = trim(preg_replace('/[ \t]+/u', ' ', $text) ?? $text);
  if(function_exists('mb_substr')) return mb_substr($text, 0, $max, 'UTF-8');
  return substr($text, 0, $max);
}

/**
 * Zuletzt verwendete Lernziele der Lehrkraft für Klasse/Fach, neueste zuerst.
 * Rückgabe: [['id'=>int,'title'=>string,'success_criterion'=>string], ...]
 */
function learning_goals_recent(PDO $pdo, int $teacherId, int $classId, int $subjectId, int $limit = 8): array {
  $limit = max(1, min(30, $limit));
  $st = $pdo->prepare("SELECT id, title, success_criterion
                       FROM learning_goals
                       WHERE teacher_id=? AND class_id=? AND subject_id=? AND archived=0
                       ORDER BY (last_used_at IS NULL), last_used_at DESC, id DESC
                       LIMIT $limit");
  $st->execute([$teacherId, $classId, $subjectId]);
  $result = [];
  foreach($st->fetchAll() as $row){
    $result[] = [
      'id' => (int)$row['id'],
      'title' => (string)$row['title'],
      'success_criterion' => (string)($row['success_criterion'] ?? ''),
    ];
  }
  return $result;
}

/**
 * Sucht das Lernziel mit genau diesem Titel (Klasse/Fach/Lehrkraft) oder legt
 * es an, markiert es als zuletzt verwendet und merkt sich das
 * Erfolgskriterium als Vorschlag für die nächste Erfassung.
 */
function learning_goal_resolve(PDO $pdo, int $teacherId, int $classId, int $subjectId, string $title, string $successCriterion = ''): int {
  $title = learning_feedback_clip($title, 190);
  if($title === '') throw new InvalidArgumentException('Bitte ein Lernziel angeben.');
  $now = now_iso();

  $st = $pdo->prepare("SELECT id FROM learning_goals WHERE teacher_id=? AND class_id=? AND subject_id=? AND title=?");
  $st->execute([$teacherId, $classId, $subjectId, $title]);
  $id = (int)($st->fetchColumn() ?: 0);

  if($id > 0){
    $sql = "UPDATE learning_goals SET archived=0, last_used_at=?, updated_at=?";
    $params = [$now, $now];
    if($successCriterion !== ''){ $sql .= ", success_criterion=?"; $params[] = $successCriterion; }
    $sql .= " WHERE id=?";
    $params[] = $id;
    $pdo->prepare($sql)->execute($params);
    return $id;
  }

  $pdo->prepare("INSERT INTO learning_goals (teacher_id,class_id,subject_id,title,success_criterion,archived,created_at,updated_at,last_used_at)
                 VALUES (?,?,?,?,?,0,?,?,?)")
      ->execute([$teacherId, $classId, $subjectId, $title, ($successCriterion !== '' ? $successCriterion : null), $now, $now, $now]);
  return (int)$pdo->lastInsertId();
}

/** Lernziel aus der Vorschlagsliste ausblenden (Rückmeldungen bleiben erhalten). */
function learning_goal_archive(PDO $pdo, int $teacherId, int $goalId): bool {
  $st = $pdo->prepare("UPDATE learning_goals SET archived=1, updated_at=? WHERE id=? AND teacher_id=?");
  $st->execute([now_iso(), $goalId, $teacherId]);
  return $st->rowCount() > 0;
}

/* ------------------------------------------------------------------ */
/* Lernrückmeldungen                                                   */
/* ------------------------------------------------------------------ */

/**
 * Prüft und normalisiert die Eingabe einer Lernrückmeldung.
 * Pflicht: Lernziel und mindestens eines der Felder Lernstand,
 * Beobachtung, nächster Lernschritt oder Kommentar.
 */
function learning_feedback_normalize_input(array $input): array {
  $data = [
    'goal_title' => learning_feedback_clip((string)($input['goal_title'] ?? ''), 190),
    'success_criterion' => learning_feedback_clip((string)($input['success_criterion'] ?? ''), 500),
    'level' => learning_feedback_level_normalize((string)($input['level'] ?? '')),
    'observed_text' => learning_feedback_clip((string)($input['observed_text'] ?? ''), 2000),
    'next_step' => learning_feedback_clip((string)($input['next_step'] ?? ''), 1000),
    'comment' => learning_feedback_clip((string)($input['comment'] ?? ''), 2000),
  ];
  if($data['goal_title'] === ''){
    throw new InvalidArgumentException('Bitte ein Lernziel angeben.');
  }
  if($data['level'] === '' && $data['observed_text'] === '' && $data['next_step'] === '' && $data['comment'] === ''){
    throw new InvalidArgumentException('Bitte zumindest den Lernstand oder einen nächsten Lernschritt angeben.');
  }
  return $data;
}

/**
 * Speichert eine Lernrückmeldung für mehrere Schüler:innen auf einmal (z. B.
 * eine Gruppe mit demselben nächsten Schritt). Gibt die neuen IDs zurück.
 * Die aufrufende Seite prüft Zuweisung und Klassenzugehörigkeit.
 */
function learning_feedback_create(PDO $pdo, int $teacherId, int $classId, int $subjectId, array $studentIds, string $date, ?int $lessonId, array $input): array {
  $data = learning_feedback_normalize_input($input);
  $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds), fn($v) => $v > 0)));
  if(!$studentIds) throw new InvalidArgumentException('Bitte mindestens eine Schülerin oder einen Schüler wählen.');

  $goalId = learning_goal_resolve($pdo, $teacherId, $classId, $subjectId, $data['goal_title'], $data['success_criterion']);
  $now = now_iso();
  $ins = $pdo->prepare("INSERT INTO learning_feedback
      (teacher_id,student_id,class_id,subject_id,lesson_id,feedback_date,learning_goal_id,learning_goal_label,
       success_criterion,level,observed_text,next_step,comment,author_role,visible_to_student,created_at,updated_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'teacher',0,?,?)");
  $ids = [];
  foreach($studentIds as $sid){
    $ins->execute([
      $teacherId, $sid, $classId, $subjectId, ($lessonId ?: null), $date, $goalId, $data['goal_title'],
      ($data['success_criterion'] ?: null), ($data['level'] ?: null), ($data['observed_text'] ?: null),
      ($data['next_step'] ?: null), ($data['comment'] ?: null), $now, $now,
    ]);
    $ids[] = (int)$pdo->lastInsertId();
  }
  return $ids;
}

/** Ändert eine eigene Lernrückmeldung (Schüler:in, Klasse, Fach und Datum bleiben). */
function learning_feedback_update(PDO $pdo, int $teacherId, int $feedbackId, array $input): bool {
  $row = learning_feedback_find($pdo, $teacherId, $feedbackId);
  if(!$row) return false;
  $data = learning_feedback_normalize_input($input);
  $goalId = learning_goal_resolve($pdo, $teacherId, (int)$row['class_id'], (int)$row['subject_id'], $data['goal_title'], $data['success_criterion']);
  $pdo->prepare("UPDATE learning_feedback
                 SET learning_goal_id=?, learning_goal_label=?, success_criterion=?, level=?, observed_text=?, next_step=?, comment=?, updated_at=?
                 WHERE id=? AND teacher_id=?")
      ->execute([
        $goalId, $data['goal_title'], ($data['success_criterion'] ?: null), ($data['level'] ?: null),
        ($data['observed_text'] ?: null), ($data['next_step'] ?: null), ($data['comment'] ?: null),
        now_iso(), $feedbackId, $teacherId,
      ]);
  return true;
}

function learning_feedback_find(PDO $pdo, int $teacherId, int $feedbackId): ?array {
  $st = $pdo->prepare("SELECT * FROM learning_feedback WHERE id=? AND teacher_id=?");
  $st->execute([$feedbackId, $teacherId]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

function learning_feedback_delete(PDO $pdo, int $teacherId, int $feedbackId): bool {
  $st = $pdo->prepare("DELETE FROM learning_feedback WHERE id=? AND teacher_id=?");
  $st->execute([$feedbackId, $teacherId]);
  return $st->rowCount() > 0;
}

/** Für die Erfassungsmaske: kompakte Darstellung einer Rückmeldung als Array. */
function learning_feedback_client_row(array $row): array {
  return [
    'id' => (int)$row['id'],
    'date' => (string)$row['feedback_date'],
    'goal' => (string)$row['learning_goal_label'],
    'criterion' => (string)($row['success_criterion'] ?? ''),
    'level' => learning_feedback_level_normalize((string)($row['level'] ?? '')),
    'observed' => (string)($row['observed_text'] ?? ''),
    'next' => (string)($row['next_step'] ?? ''),
    'comment' => (string)($row['comment'] ?? ''),
  ];
}

/**
 * Die jeweils letzten Rückmeldungen der Lehrkraft je Schüler:in für
 * Klasse/Fach (für "Zuletzt" im Erfassungsfenster). Rückgabe:
 * [student_id => [client_row, ...]] (neueste zuerst, höchstens $perStudent).
 */
function learning_feedback_recent_by_student(PDO $pdo, int $teacherId, int $classId, int $subjectId, int $perStudent = 3, int $days = 120): array {
  $since = date('Y-m-d', strtotime('-'.max(1, $days).' days'));
  $st = $pdo->prepare("SELECT * FROM learning_feedback
                       WHERE teacher_id=? AND class_id=? AND subject_id=? AND feedback_date>=?
                       ORDER BY feedback_date DESC, id DESC");
  $st->execute([$teacherId, $classId, $subjectId, $since]);
  $result = [];
  foreach($st->fetchAll(PDO::FETCH_ASSOC) as $row){
    $sid = (int)$row['student_id'];
    if(!isset($result[$sid])) $result[$sid] = [];
    if(count($result[$sid]) >= $perStudent) continue;
    $result[$sid][] = learning_feedback_client_row($row);
  }
  return $result;
}

/* ------------------------------------------------------------------ */
/* Auswertung                                                          */
/* ------------------------------------------------------------------ */

/**
 * Alle formativen Einträge für Klasse/Fach im Zeitraum, für die getrennte
 * Darstellung in Webauswertung und PDF: strukturierte Lernrückmeldungen und
 * Mitarbeitseinträge, die als "nur Lernrückmeldung" gekennzeichnet sind.
 * Private Notizen sind hier nie enthalten. Rückgabe: Liste, neueste zuerst,
 * jeweils mit 'source' = 'feedback' | 'participation'.
 */
function learning_feedback_report_rows(PDO $pdo, int $classId, int $subjectId, string $dateFrom = '', string $dateTo = '', int $studentId = 0, int $limit = 600): array {
  $limit = max(1, min(2000, $limit));
  $rows = [];

  $where = "lf.class_id=? AND lf.subject_id=?";
  $params = [$classId, $subjectId];
  if($studentId > 0){ $where .= " AND lf.student_id=?"; $params[] = $studentId; }
  if($dateFrom !== ''){ $where .= " AND lf.feedback_date>=?"; $params[] = $dateFrom; }
  if($dateTo !== ''){ $where .= " AND lf.feedback_date<=?"; $params[] = $dateTo; }
  $st = $pdo->prepare("SELECT lf.*, st.last_name, st.first_name
                       FROM learning_feedback lf
                       JOIN students st ON st.id=lf.student_id
                       WHERE $where
                       ORDER BY lf.feedback_date DESC, lf.id DESC
                       LIMIT $limit");
  $st->execute($params);
  foreach($st->fetchAll(PDO::FETCH_ASSOC) as $row){
    $rows[] = [
      'source' => 'feedback',
      'id' => (int)$row['id'],
      'date' => (string)$row['feedback_date'],
      'student_id' => (int)$row['student_id'],
      'student_name' => (string)$row['last_name'].', '.(string)$row['first_name'],
      'goal' => (string)$row['learning_goal_label'],
      'criterion' => (string)($row['success_criterion'] ?? ''),
      'level' => learning_feedback_level_normalize((string)($row['level'] ?? '')),
      'observed' => (string)($row['observed_text'] ?? ''),
      'next' => (string)($row['next_step'] ?? ''),
      'comment' => (string)($row['comment'] ?? ''),
      'sort' => (string)$row['feedback_date'].sprintf('-1-%010d', (int)$row['id']),
    ];
  }

  $where = "pe.class_id=? AND pe.subject_id=? AND pe.assessment_relevance='formative'";
  $params = [$classId, $subjectId];
  if($studentId > 0){ $where .= " AND pe.student_id=?"; $params[] = $studentId; }
  if($dateFrom !== ''){ $where .= " AND pe.event_date>=?"; $params[] = $dateFrom; }
  if($dateTo !== ''){ $where .= " AND pe.event_date<=?"; $params[] = $dateTo; }
  $st = $pdo->prepare("SELECT pe.id, pe.event_date, pe.student_id, pe.reason_label, pe.reason_text, pe.rating, st.last_name, st.first_name
                       FROM participation_events pe
                       JOIN students st ON st.id=pe.student_id
                       WHERE $where
                       ORDER BY pe.event_date DESC, pe.id DESC
                       LIMIT $limit");
  $st->execute($params);
  foreach($st->fetchAll(PDO::FETCH_ASSOC) as $row){
    $rows[] = [
      'source' => 'participation',
      'id' => (int)$row['id'],
      'date' => (string)$row['event_date'],
      'student_id' => (int)$row['student_id'],
      'student_name' => (string)$row['last_name'].', '.(string)$row['first_name'],
      'goal' => '',
      'criterion' => '',
      'level' => '',
      'observed' => trim((string)($row['reason_text'] ?? '')),
      'next' => '',
      'comment' => '',
      'reason_label' => (string)$row['reason_label'],
      'rating' => (string)$row['rating'],
      'sort' => (string)$row['event_date'].sprintf('-0-%010d', (int)$row['id']),
    ];
  }

  usort($rows, static fn(array $a, array $b): int => strcmp($b['sort'], $a['sort']));
  return array_slice($rows, 0, $limit);
}

/**
 * Als "private Notiz" gekennzeichnete Mitarbeitseinträge - ausschließlich
 * die der angegebenen Lehrkraft. Nur für die Webansicht, nie für Druck/PDF.
 */
function participation_private_note_rows(PDO $pdo, int $teacherId, int $classId, int $subjectId, string $dateFrom = '', string $dateTo = '', int $studentId = 0): array {
  $where = "pe.teacher_id=? AND pe.class_id=? AND pe.subject_id=? AND pe.assessment_relevance='private'";
  $params = [$teacherId, $classId, $subjectId];
  if($studentId > 0){ $where .= " AND pe.student_id=?"; $params[] = $studentId; }
  if($dateFrom !== ''){ $where .= " AND pe.event_date>=?"; $params[] = $dateFrom; }
  if($dateTo !== ''){ $where .= " AND pe.event_date<=?"; $params[] = $dateTo; }
  $st = $pdo->prepare("SELECT pe.id, pe.event_date, pe.student_id, pe.reason_label, pe.reason_text, st.last_name, st.first_name
                       FROM participation_events pe
                       JOIN students st ON st.id=pe.student_id
                       WHERE $where
                       ORDER BY pe.event_date DESC, pe.id DESC
                       LIMIT 300");
  $st->execute($params);
  $rows = [];
  foreach($st->fetchAll(PDO::FETCH_ASSOC) as $row){
    $rows[] = [
      'id' => (int)$row['id'],
      'date' => (string)$row['event_date'],
      'student_id' => (int)$row['student_id'],
      'student_name' => (string)$row['last_name'].', '.(string)$row['first_name'],
      'reason_label' => (string)$row['reason_label'],
      'text' => trim((string)($row['reason_text'] ?? '')),
    ];
  }
  return $rows;
}

/** Einzeilige Textfassung einer formativen Zeile, z. B. für das PDF. */
function learning_feedback_row_summary(array $row, bool $withStudent = false): string {
  $parts = [];
  if($withStudent) $parts[] = $row['student_name'];
  if(($row['source'] ?? '') === 'participation'){
    $parts[] = 'Mitarbeitsbeobachtung: '.$row['reason_label'];
    if($row['observed'] !== '') $parts[] = $row['observed'];
  } else {
    $parts[] = 'Lernziel: '.$row['goal'];
    if($row['criterion'] !== '') $parts[] = 'Erfolgskriterium: '.$row['criterion'];
    if($row['level'] !== '') $parts[] = 'Lernstand: '.learning_feedback_level_label($row['level']);
    if($row['observed'] !== '') $parts[] = $row['observed'];
    if($row['next'] !== '') $parts[] = 'Nächster Schritt: '.$row['next'];
    if($row['comment'] !== '') $parts[] = $row['comment'];
  }
  return date('d.m.Y', strtotime($row['date'])).' · '.implode(' · ', $parts);
}

/* ------------------------------------------------------------------ */
/* Oberfläche: Auswahl der Bewertungsrelevanz                          */
/* ------------------------------------------------------------------ */

/**
 * Segment-Auswahl "Zählt für die Note | Nur Lernrückmeldung | Private Notiz"
 * für die Mitarbeitsmasken (teacher/participation_new.php,
 * teacher/participation_edit.php). Ein Feld mit Wirkung, ein Satz zur
 * Wirkung darunter. Optional wird die Beschriftung des Speichern-Buttons
 * (data-label-graded/-formative/-private) mitgeführt; dafür trägt der
 * Button die ID "<idPrefix>SaveBtn" oder wird über $saveButtonId benannt.
 */
function assessment_relevance_control(string $current, string $idPrefix = 'relevance', string $saveButtonId = 'participationSaveBtn'): string {
  $current = assessment_relevance_normalize($current);
  // Kurzlabels fürs Smartphone; das weiche Trennzeichen erlaubt
  // "Lern-/rückmeldung" in der schmalen Mittelspalte.
  $short = [
    'graded' => 'Zählt',
    'formative' => "Lern\u{00AD}rückmeldung",
    'private' => 'Privat',
  ];
  $html = '<fieldset class="relevance-control" data-relevance="'.h($current).'" data-save-button="'.h($saveButtonId).'">';
  $html .= '<legend class="relevance-legend">Wirkung auf die Note</legend>';
  $html .= '<div class="relevance-seg" role="radiogroup" aria-label="Wirkung auf die Note">';
  foreach(assessment_relevance_choices() as $value => $label){
    $id = $idPrefix.'_'.$value;
    $html .= '<input class="relevance-input" type="radio" name="assessment_relevance" id="'.h($id).'" value="'.h($value).'" data-effect="'.h(assessment_relevance_effect_text($value)).'"'.($value === $current ? ' checked' : '').'>';
    $html .= '<label class="relevance-opt relevance-opt-'.h($value).'" for="'.h($id).'"><span class="rel-long">'.h($label).'</span><span class="rel-short">'.h($short[$value]).'</span></label>';
  }
  $html .= '</div>';
  $html .= '<div class="relevance-effect" aria-live="polite">'.h(assessment_relevance_effect_text($current)).'</div>';
  $html .= '</fieldset>';

  static $scriptDone = false;
  if(!$scriptDone){
    $scriptDone = true;
    $html .= <<<'JS'
<script>
(function(){
  function apply(fs){
    var checked=fs.querySelector('.relevance-input:checked');
    var value=checked ? checked.value : 'graded';
    fs.setAttribute('data-relevance', value);
    var form=fs.closest('form');
    if(form) form.setAttribute('data-relevance', value);
    var eff=fs.querySelector('.relevance-effect');
    if(eff && checked) eff.textContent=checked.getAttribute('data-effect') || '';
    var btn=document.getElementById(fs.getAttribute('data-save-button') || '');
    if(btn){
      var lbl=btn.getAttribute('data-label-'+value);
      if(lbl) btn.textContent=lbl;
    }
    document.dispatchEvent(new CustomEvent('cg:relevancechange',{detail:{value:value}}));
  }
  document.querySelectorAll('.relevance-control').forEach(function(fs){
    fs.addEventListener('change', function(){ apply(fs); });
    apply(fs);
  });
})();
</script>
JS;
  }
  return $html;
}

/**
 * Umschalter zwischen den drei Erfassungsfenstern für dieselbe Klasse/dasselbe
 * Fach: Mitarbeit (zählt für die Note) | Lernrückmeldung (formativ) |
 * Kompetenz-Beobachtung. Klasse, Fach und ggf. Stunde werden mitgenommen,
 * damit der Wechsel im Unterricht nur einen Tipp kostet.
 */
function entry_mode_tabs(string $active, string $bp, int $classId, int $subjectId, int $lessonId = 0): string {
  $qs = [];
  if($classId > 0) $qs['class_id'] = $classId;
  if($subjectId > 0) $qs['subject_id'] = $subjectId;
  $qsLesson = $qs;
  if($lessonId > 0) $qsLesson['lesson_id'] = $lessonId;
  $tabs = [
    'participation' => ['Mitarbeit', 'zählt für die Note', $bp.'/teacher/participation_new.php'.($qsLesson ? '?'.http_build_query($qsLesson) : '')],
    'feedback' => ['Lernrückmeldung', 'formativ, ohne Note', $bp.'/teacher/learning_feedback.php'.($qsLesson ? '?'.http_build_query($qsLesson) : '')],
    'competence' => ['Kompetenz', 'Beobachtung, ohne Note', $bp.'/teacher/competence_quick.php'.($qs ? '?'.http_build_query($qs) : '')],
  ];
  // Ohne Klasse/Fach zeigen alle drei Fenster dieselbe Auswahl (lib/entry_ui.php).
  $html = '<nav class="entry-mode-tabs" aria-label="Erfassungsart">';
  foreach($tabs as $key => [$label, $sub, $href]){
    $isActive = $key === $active;
    $html .= '<a class="entry-mode-tab entry-mode-'.h($key).($isActive ? ' is-active' : '').'" href="'.h($href).'"'.($isActive ? ' aria-current="page"' : '').'>';
    $html .= '<span class="entry-mode-label">'.h($label).'</span><span class="entry-mode-sub">'.h($sub).'</span></a>';
  }
  $html .= '</nav>';
  return $html;
}
