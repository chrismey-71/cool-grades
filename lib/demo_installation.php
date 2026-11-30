<?php

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/settings.php';
require_once __DIR__.'/security.php';
require_once __DIR__.'/final_assessments.php';

function demo_installation_is_active(PDO $pdo): bool {
  return demo_installation_setting_get($pdo, 'demo_installation_active', '0') === '1';
}

function demo_installation_default_year_label(?DateTimeImmutable $now = null): string {
  $now = $now ?? new DateTimeImmutable('now');
  $year = (int)$now->format('Y');
  $month = (int)$now->format('n');
  $startYear = ($month >= 8) ? $year : ($year - 1);
  return sprintf('%04d/%02d', $startYear, ($startYear + 1) % 100);
}

function demo_installation_period_from_label(string $label): array {
  $label = trim($label);
  if(!preg_match('/^(\d{4})\/(\d{2}|\d{4})$/', $label, $m)){
    throw new RuntimeException('Bitte das Demoschuljahr im Format 2025/26 eingeben.');
  }
  $startYear = (int)$m[1];
  $endRaw = (string)$m[2];
  if(strlen($endRaw) === 2){
    $endYear = ((int)floor($startYear / 100) * 100) + (int)$endRaw;
    if($endYear <= $startYear) $endYear += 100;
  } else {
    $endYear = (int)$endRaw;
  }
  if($endYear !== $startYear + 1){
    throw new RuntimeException('Das Demoschuljahr muss zwei aufeinanderfolgende Jahre enthalten, z. B. 2025/26.');
  }
  return [
    'label' => sprintf('%04d/%02d', $startYear, $endYear % 100),
    'semester1_from' => sprintf('%04d-09-01', $startYear),
    'semester1_to' => sprintf('%04d-01-31', $endYear),
    'semester2_from' => sprintf('%04d-02-01', $endYear),
    'semester2_to' => sprintf('%04d-07-10', $endYear),
  ];
}

function demo_installation_table_exists(PDO $pdo, string $table): bool {
  // Kein Prepared Statement: Mit PDO::ATTR_EMULATE_PREPARES=false (lib/db.php,
  // install.php) lehnt MySQL "SHOW TABLES LIKE ?" ab. Der Fehler wurde hier
  // verschluckt, jede Tabelle galt als "nicht vorhanden" und der Demo-Reset
  // hat nichts gelöscht, sondern die Demodaten nur zusätzlich angelegt.
  try{
    $st = $pdo->query("SHOW TABLES LIKE ".$pdo->quote($table));
    return (bool)$st->fetchColumn();
  }catch(Throwable $e){
    return false;
  }
}

function demo_installation_setting_get(PDO $pdo, string $key, string $default = ''): string {
  try{
    $st = $pdo->prepare("SELECT value FROM app_settings WHERE `key`=? LIMIT 1");
    $st->execute([$key]);
    $value = $st->fetchColumn();
    return $value === false || $value === null ? $default : (string)$value;
  }catch(Throwable $e){
    return $default;
  }
}

function demo_installation_setting_set(PDO $pdo, string $key, string $value): void {
  $now = now_iso();
  $st = $pdo->prepare("INSERT INTO app_settings(`key`,`value`,updated_at,created_at) VALUES(?,?,?,?)
                       ON DUPLICATE KEY UPDATE value=VALUES(value), updated_at=VALUES(updated_at)");
  $st->execute([$key, $value, $now, $now]);
}

function demo_installation_school_date(array $period, string $monthDay): string {
  $startYear = (int)substr((string)$period['semester1_from'], 0, 4);
  $endYear = (int)substr((string)$period['semester2_to'], 0, 4);
  $month = (int)substr($monthDay, 0, 2);
  $year = $month >= 9 ? $startYear : $endYear;
  return sprintf('%04d-%s', $year, $monthDay);
}

function demo_installation_clear(PDO $pdo, array $preserveUserIds = []): void {
  $tables = [
    'teacher_seating_plan_seats',
    'teacher_seating_plans',
    'competence_observation_tags',
    'competence_observations',
    'learning_feedback',
    'learning_goals',
    'webuntis_unmapped_events',
    'webuntis_subject_mappings',
    'lesson_unit_times',
    'final_assessment_history',
    'final_assessments',
    'assessment_weight_settings',
    'teacher_student_group_members',
    'teacher_student_groups',
    'teacher_participation_presets',
    'participation_event_criteria',
    'participation_event_options',
    'participation_event_lbvo',
    'participation_events',
    'exam_grades',
    'exams',
    'oral_assessments',
    'lesson_sessions',
    'teacher_assignments',
    'class_enrollments',
    'criteria',
    'criteria_sets',
    'criteria_suggestion_school_forms',
    'criteria_suggestions',
    'subject_school_forms',
    'students',
    'classes',
    'school_period_sets',
    'school_forms',
    'subjects',
    'teacher_schools',
    'schools',
    'participation_options',
    'events',
    'login_attempts',
  ];

  $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
  try{
    foreach($tables as $table){
      if(demo_installation_table_exists($pdo, $table)){
        $pdo->exec("DELETE FROM `$table`");
      }
    }

    if(demo_installation_table_exists($pdo, 'users')){
      $preserveUserIds = array_values(array_filter(array_map('intval', $preserveUserIds), static fn($id) => $id > 0));
      if($preserveUserIds){
        $placeholders = implode(',', array_fill(0, count($preserveUserIds), '?'));
        $st = $pdo->prepare("DELETE FROM users WHERE id NOT IN ($placeholders)");
        $st->execute($preserveUserIds);
      } else {
        $pdo->exec("DELETE FROM users");
      }
    }
  } finally {
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
  }
}

function demo_installation_create_user(PDO $pdo, string $username, string $firstName, string $lastName, string $role, string $password, bool $mustChange = false, bool $replaceExisting = false): int {
  $errors = password_policy_errors($password);
  if($errors){
    throw new RuntimeException('Das Passwort erfüllt die Regeln nicht: '.implode(', ', $errors).'.');
  }
  $hash = password_hash($password, PASSWORD_DEFAULT);
  if($replaceExisting){
    $st = $pdo->prepare("INSERT INTO users(username,first_name,last_name,role,pass_hash,is_active,must_change_password,created_at)
                         VALUES(?,?,?,?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE
                           first_name=VALUES(first_name),
                           last_name=VALUES(last_name),
                           role=VALUES(role),
                           pass_hash=VALUES(pass_hash),
                           is_active=VALUES(is_active),
                           must_change_password=VALUES(must_change_password)");
    $st->execute([
      $username,
      $firstName,
      $lastName,
      $role,
      $hash,
      1,
      $mustChange ? 1 : 0,
      now_iso(),
    ]);
    $lookup = $pdo->prepare("SELECT id FROM users WHERE username=? LIMIT 1");
    $lookup->execute([$username]);
    return (int)$lookup->fetchColumn();
  }
  $st = $pdo->prepare("INSERT INTO users(username,first_name,last_name,role,pass_hash,is_active,must_change_password,created_at)
                       VALUES(?,?,?,?,?,?,?,?)");
  $st->execute([
    $username,
    $firstName,
    $lastName,
    $role,
    $hash,
    1,
    $mustChange ? 1 : 0,
    now_iso(),
  ]);
  return (int)$pdo->lastInsertId();
}

/**
 * Standard-Einstellungen der Demo-Konten (Konto > Persönliche Einstellungen),
 * so gewählt, dass die Demo möglichst viel zeigt: Stundenplan-Schnellerfassung,
 * Sitzplan-Editor, kontrastreiche kompakte Darstellung, Symbol-Navigation.
 */
function demo_installation_set_teacher_preferences(PDO $pdo, int $userId): void {
  if($userId <= 0) return;
  $pdo->prepare("UPDATE users
                 SET pref_simple_participation_entry=0,
                     pref_quick_entry_ui='timetable',
                     pref_participation_quick_pick_enabled=1,
                     pref_participation_quick_pick_limit=7,
                     pref_lesson_lookback_days=14,
                     pref_compact_forms_enabled=1,
                     pref_visual_contrast='high',
                     pref_theme='light',
                     pref_nav_style='icon',
                     pref_seating_design='editor',
                     pref_seating_templates=NULL,
                     pref_legal_hints_enabled=1
                 WHERE id=?")
      ->execute([$userId]);
}

function demo_installation_upsert_school(PDO $pdo, string $name, string $address): int {
  $now = now_iso();
  $st = $pdo->prepare("INSERT INTO schools(name,address,active,created_at,updated_at)
                       VALUES(?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE address=VALUES(address), active=1, updated_at=VALUES(updated_at)");
  $st->execute([$name, $address, 1, $now, $now]);
  $lookup = $pdo->prepare("SELECT id FROM schools WHERE name=? LIMIT 1");
  $lookup->execute([$name]);
  return (int)$lookup->fetchColumn();
}

function demo_installation_upsert_school_form(PDO $pdo, int $schoolId, string $code, string $name): int {
  $now = now_iso();
  $st = $pdo->prepare("INSERT INTO school_forms(school_id,code,name,active,created_at,updated_at)
                       VALUES(?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE name=VALUES(name), active=1, updated_at=VALUES(updated_at)");
  $st->execute([$schoolId, $code, $name, 1, $now, $now]);
  $lookup = $pdo->prepare("SELECT id FROM school_forms WHERE school_id=? AND code=? LIMIT 1");
  $lookup->execute([$schoolId, $code]);
  return (int)$lookup->fetchColumn();
}

function demo_installation_upsert_period_set(PDO $pdo, int $schoolId, array $period): int {
  $now = now_iso();
  $lookup = $pdo->prepare("SELECT id FROM school_period_sets WHERE school_id=? AND label=? ORDER BY id LIMIT 1");
  $lookup->execute([$schoolId, $period['label']]);
  $id = (int)$lookup->fetchColumn();
  if($id > 0){
    $pdo->prepare("UPDATE school_period_sets
                   SET semester1_from=?, semester1_to=?, semester2_from=?, semester2_to=?, archived=0, is_current=1, updated_at=?
                   WHERE id=?")
        ->execute([$period['semester1_from'], $period['semester1_to'], $period['semester2_from'], $period['semester2_to'], $now, $id]);
    return $id;
  }
  $pdo->prepare("INSERT INTO school_period_sets(school_id,label,semester1_from,semester1_to,semester2_from,semester2_to,archived,is_current,created_at,updated_at)
                 VALUES(?,?,?,?,?,?,?,?,?,?)")
      ->execute([$schoolId, $period['label'], $period['semester1_from'], $period['semester1_to'], $period['semester2_from'], $period['semester2_to'], 0, 1, $now, $now]);
  return (int)$pdo->lastInsertId();
}

function demo_installation_normalize_school_year_scope(PDO $pdo, int $schoolId, int $periodSetId, array $period): void {
  // Demo installations should be self-contained. A legacy/global fallback school
  // year can otherwise become the current year in menus that still use defaults.
  if($schoolId <= 0 || $periodSetId <= 0) return;
  $now = now_iso();

  $pdo->prepare("UPDATE school_period_sets SET is_current=0 WHERE school_id=? AND id<>?")
      ->execute([$schoolId, $periodSetId]);
  $pdo->prepare("UPDATE school_period_sets SET archived=0, is_current=1, updated_at=? WHERE id=?")
      ->execute([$now, $periodSetId]);

  try{
    $pdo->exec("DELETE FROM school_period_sets WHERE school_id IS NULL");
  }catch(Throwable $e){
    // Non-critical: the school-bound demo year remains current and authoritative.
  }

  demo_installation_setting_set($pdo, 'semester1_from', (string)$period['semester1_from']);
  demo_installation_setting_set($pdo, 'semester1_to', (string)$period['semester1_to']);
  demo_installation_setting_set($pdo, 'semester2_from', (string)$period['semester2_from']);
  demo_installation_setting_set($pdo, 'semester2_to', (string)$period['semester2_to']);
}

function demo_installation_upsert_class(PDO $pdo, int $periodSetId, int $schoolFormId, string $name, int $year, string $label): int {
  $lookup = $pdo->prepare("SELECT id FROM classes WHERE school_period_set_id=? AND school_form_id=? AND name=? LIMIT 1");
  $lookup->execute([$periodSetId, $schoolFormId, $name]);
  $id = (int)$lookup->fetchColumn();
  if($id > 0){
    $pdo->prepare("UPDATE classes
                   SET school_type='HLW', year=?, label=?, assessment_system='yearly', predecessor_class_id=NULL, is_archived=0, is_departed=0
                   WHERE id=?")
        ->execute([$year, $label, $id]);
    return $id;
  }
  $pdo->prepare("INSERT INTO classes(school_period_set_id,name,school_type,school_form_id,year,label,assessment_system,is_archived,is_departed)
                 VALUES(?,?,?,?,?,?,?,?,?)")
      ->execute([$periodSetId, $name, 'HLW', $schoolFormId, $year, $label, 'yearly', 0, 0]);
  return (int)$pdo->lastInsertId();
}

function demo_installation_upsert_subject(PDO $pdo, string $code, string $name, int $isSchularbeit): int {
  $st = $pdo->prepare("INSERT INTO subjects(code,name,is_schularbeit_subject)
                       VALUES(?,?,?)
                       ON DUPLICATE KEY UPDATE name=VALUES(name), is_schularbeit_subject=VALUES(is_schularbeit_subject)");
  $st->execute([$code, $name, $isSchularbeit]);
  $lookup = $pdo->prepare("SELECT id FROM subjects WHERE code=? LIMIT 1");
  $lookup->execute([$code]);
  return (int)$lookup->fetchColumn();
}

function demo_installation_delete_by_ids(PDO $pdo, string $sqlPrefix, array $ids): void {
  $ids = array_values(array_filter(array_map('intval', $ids), static fn($id) => $id > 0));
  if(!$ids) return;
  $placeholders = implode(',', array_fill(0, count($ids), '?'));
  $st = $pdo->prepare($sqlPrefix." ($placeholders)");
  $st->execute($ids);
}

function demo_installation_clean_context(PDO $pdo, int $classId, array $subjectIds, int $teacherId): void {
  $subjectIds = array_values(array_filter(array_map('intval', $subjectIds), static fn($id) => $id > 0));
  $eventIds = [];
  $st = $pdo->prepare("SELECT id FROM participation_events WHERE class_id=?");
  $st->execute([$classId]);
  foreach($st->fetchAll() as $row) $eventIds[] = (int)$row['id'];
  demo_installation_delete_by_ids($pdo, 'DELETE FROM participation_event_criteria WHERE event_id IN', $eventIds);
  demo_installation_delete_by_ids($pdo, 'DELETE FROM participation_event_options WHERE event_id IN', $eventIds);
  demo_installation_delete_by_ids($pdo, 'DELETE FROM participation_event_lbvo WHERE event_id IN', $eventIds);
  $pdo->prepare("DELETE FROM participation_events WHERE class_id=?")->execute([$classId]);

  $examIds = [];
  $st = $pdo->prepare("SELECT id FROM exams WHERE class_id=?");
  $st->execute([$classId]);
  foreach($st->fetchAll() as $row) $examIds[] = (int)$row['id'];
  demo_installation_delete_by_ids($pdo, 'DELETE FROM exam_grades WHERE exam_id IN', $examIds);
  $pdo->prepare("DELETE FROM exams WHERE class_id=?")->execute([$classId]);

  $finalIds = [];
  $st = $pdo->prepare("SELECT id FROM final_assessments WHERE class_id=?");
  $st->execute([$classId]);
  foreach($st->fetchAll() as $row) $finalIds[] = (int)$row['id'];
  demo_installation_delete_by_ids($pdo, 'DELETE FROM final_assessment_history WHERE final_assessment_id IN', $finalIds);
  $pdo->prepare("DELETE FROM final_assessments WHERE class_id=?")->execute([$classId]);

  $groupIds = [];
  $st = $pdo->prepare("SELECT id FROM teacher_student_groups WHERE teacher_id=? AND class_id=?");
  $st->execute([$teacherId, $classId]);
  foreach($st->fetchAll() as $row) $groupIds[] = (int)$row['id'];
  demo_installation_delete_by_ids($pdo, 'DELETE FROM teacher_student_group_members WHERE group_id IN', $groupIds);
  $pdo->prepare("DELETE FROM teacher_student_groups WHERE teacher_id=? AND class_id=?")->execute([$teacherId, $classId]);

  $pdo->prepare("DELETE FROM assessment_weight_settings WHERE teacher_id=? AND class_id=?")->execute([$teacherId, $classId]);
  $pdo->prepare("DELETE FROM oral_assessments WHERE teacher_id=? AND class_id=?")->execute([$teacherId, $classId]);
  $pdo->prepare("DELETE FROM lesson_sessions WHERE teacher_id=? AND class_id=?")->execute([$teacherId, $classId]);
  $pdo->prepare("DELETE FROM class_enrollments WHERE class_id=?")->execute([$classId]);
  $pdo->prepare("DELETE FROM students WHERE class_id=?")->execute([$classId]);

  if($subjectIds){
    $placeholders = implode(',', array_fill(0, count($subjectIds), '?'));
    $st = $pdo->prepare("SELECT id FROM criteria_sets WHERE subject_id IN ($placeholders)");
    $st->execute($subjectIds);
    $criteriaSetIds = [];
    foreach($st->fetchAll() as $row) $criteriaSetIds[] = (int)$row['id'];
    demo_installation_delete_by_ids($pdo, 'DELETE FROM criteria WHERE criteria_set_id IN', $criteriaSetIds);
    demo_installation_delete_by_ids($pdo, 'DELETE FROM criteria_sets WHERE id IN', $criteriaSetIds);
  }
}

function demo_installation_clean_picklist_options(PDO $pdo): void {
  // Alle Picklisten werden vom Demo-Seed vollständig neu angelegt (Vorgaben der
  // Administration + Erweiterungen der Demo-Lehrkraft). Alt-/Fallback-Einträge
  // (z. B. mit Mojibake aus früheren Installationen) dürfen nicht übrig bleiben.
  $pdo->exec("DELETE FROM participation_options");
}

/**
 * Legt einen Picklisten-Eintrag an.
 * scope 'global'  = Vorgabe der Administration (Admin > Picklisten), gilt für alle Lehrkräfte.
 * scope 'teacher' = Erweiterung einer Lehrkraft, allgemein ($subjectId null) oder nur für ein Fach.
 * Die Mitarbeitserfassung führt beide Ebenen zusammen (lib/participation_options.php).
 */
function demo_installation_add_option(PDO $pdo, string $type, string $label, int $sort, string $scope = 'global', ?int $teacherId = null, ?int $subjectId = null, ?string $mode = null, ?string $impactKind = null): int {
  $pdo->prepare("INSERT INTO participation_options(opt_type,scope,subject_id,teacher_id,label,pedagogical_hint_mode,impact_kind,active,sort,created_at)
                 VALUES(?,?,?,?,?,?,?,?,?,?)")
      ->execute([$type, $scope, $subjectId, $scope === 'teacher' ? $teacherId : null, $label, $mode, $impactKind, 1, $sort, now_iso()]);
  return (int)$pdo->lastInsertId();
}

function demo_installation_seed_criteria_suggestions(PDO $pdo, int $schoolFormId): void {
  if($schoolFormId <= 0) return;
  $now = now_iso();
  $suggestions = [
    ['ALL', 'Mündlich', 'Fachbegriffe korrekt verwendet', 10, false],
    ['ALL', 'Arbeitsweise', 'Arbeitsauftrag vollständig und termingerecht', 20, false],
    ['ALL', 'Transfer', 'Transfer auf neue Aufgabenstellungen', 30, false],
    ['ALL', 'Kooperation', 'Beitrag in Partner-/Gruppenarbeit', 40, false],
    ['BW', 'Fachwissen', 'Begriffe/Instrumente korrekt angewandt', 10, true],
    ['BW', 'Analyse', 'Unternehmensentscheidungen begründet', 20, true],
    ['BW', 'Marketing/HR', 'Konzepte/Pläne plausibel entwickelt', 30, true],
    ['BW', 'Recht/Orga', 'Rahmenbedingungen berücksichtigt', 40, true],
    ['BW', 'Transfer', 'Fallbeispiele eigenständig gelöst', 50, true],
    ['RWCO', 'Buchhaltung', 'Buchungssätze korrekt gebildet', 10, true],
    ['RWCO', 'Belege', 'Belege richtig erfasst und zugeordnet', 20, true],
    ['RWCO', 'Kostenrechnung', 'Kalkulation nachvollziehbar aufgebaut', 30, true],
    ['RWCO', 'Controlling', 'Kennzahlen korrekt interpretiert', 40, true],
    ['RWCO', 'Arbeitsweise', 'Rechenwege übersichtlich dokumentiert', 50, true],
    ['APM', 'Planung', 'Ziele/Meilensteine klar definiert', 10, true],
    ['APM', 'Umsetzung', 'Aufgaben im Team zuverlässig übernommen', 20, true],
    ['APM', 'Dokumentation', 'Planungs-/Reflexionsraster sinnvoll geführt', 30, true],
    ['APM', 'Kommunikation', 'Absprachen/Stakeholder-Kommunikation', 40, true],
    ['APM', 'Reflexion', 'Retrospektive: Verbesserungen abgeleitet', 50, true],
  ];

  $ins = $pdo->prepare("INSERT INTO criteria_suggestions(school_type,subject_code,category,label,description,active,archived,sort,created_at,updated_at)
                        VALUES('BOTH',?,?,?,?,1,0,?,?,NULL)
                        ON DUPLICATE KEY UPDATE
                          active=1,
                          archived=0,
                          sort=VALUES(sort),
                          updated_at=VALUES(created_at)");
  $lookup = $pdo->prepare("SELECT id FROM criteria_suggestions WHERE school_type='BOTH' AND subject_code=? AND category=? AND label=? LIMIT 1");
  $link = $pdo->prepare("INSERT IGNORE INTO criteria_suggestion_school_forms(suggestion_id,school_form_id) VALUES(?,?)");
  foreach($suggestions as $suggestion){
    [$subjectCode, $category, $label, $sort, $schoolFormScoped] = $suggestion;
    $ins->execute([$subjectCode, $category, $label, null, (int)$sort, $now]);
    if(!$schoolFormScoped) continue;
    $lookup->execute([$subjectCode, $category, $label]);
    $suggestionId = (int)($lookup->fetchColumn() ?: 0);
    if($suggestionId > 0){
      $link->execute([$suggestionId, $schoolFormId]);
    }
  }
}

/* ------------------------------------------------------------------------
 * Demo-Stammdaten
 *
 * Zwei Klassen mit jeweils EIGENEN Schüler:innen (2HLW: 21, 3HLW: 24), drei
 * Fächer (BW, RWCO, APM). Die 2HLW hat alle drei Fächer, die 3HLW nur BW und
 * RWCO. Alle Daten (Stundenplan, Mitarbeit, schriftliche und mündliche
 * Leistungen, Sitzpläne, Gruppen, Kompetenz-Beobachtungen) werden
 * deterministisch erzeugt (fester Zufalls-Seed), damit jeder Demo-Reset
 * denselben Stand liefert.
 * --------------------------------------------------------------------- */

const DEMO_INSTALLATION_RANDOM_SEED = 4711;

function demo_installation_subject_definitions(): array {
  // weights: [Mitarbeit, besondere mündliche, besondere schriftliche] in %
  return [
    'BW'   => ['name' => 'Betriebswirtschaft', 'sa' => 1, 'weights' => [40, 10, 50]],
    'RWCO' => ['name' => 'Rechnungswesen und Controlling', 'sa' => 1, 'weights' => [40, 10, 50]],
    'APM'  => ['name' => 'Angewandtes Projektmanagement', 'sa' => 0, 'weights' => [50, 25, 25]],
  ];
}

function demo_installation_class_definitions(): array {
  return [
    '2HLW' => [
      'year' => 2,
      'label' => '2HLW - Demo',
      'subjects' => ['BW', 'RWCO', 'APM'],
      'students' => [
        ['Lena','Aigner'], ['Jonas','Bauer'], ['Sophie','Brandstätter'], ['Lukas','Eder'],
        ['Hannah','Fuchs'], ['Elias','Gruber'], ['Marie','Haas'], ['Tobias','Hofer'],
        ['Laura','Huber'], ['David','Kainz'], ['Julia','Koller'], ['Paul','Lechner'],
        ['Emma','Mayr'], ['Felix','Moser'], ['Sarah','Pichler'], ['Simon','Reiter'],
        ['Lea','Schmid'], ['Florian','Schwarz'], ['Valentina','Steiner'], ['Matteo','Wagner'],
        ['Nina','Wimmer'],
      ],
    ],
    '3HLW' => [
      'year' => 3,
      'label' => '3HLW - Demo',
      'subjects' => ['BW', 'RWCO'],
      'students' => [
        ['Alina','Auer'], ['Benjamin','Berger'], ['Clara','Danner'], ['Daniel','Ebner'],
        ['Elena','Fischer'], ['Fabian','Glaser'], ['Greta','Hackl'], ['Jakob','Holzer'],
        ['Isabella','Jäger'], ['Julian','Kern'], ['Katharina','Lang'], ['Leon','Maier'],
        ['Magdalena','Neubauer'], ['Maximilian','Ortner'], ['Nora','Pfeiffer'], ['Noah','Rauch'],
        ['Olivia','Sommer'], ['Raphael','Strasser'], ['Selina','Thaler'], ['Sebastian','Unger'],
        ['Theresa','Vogl'], ['Valentin','Weber'], ['Viktoria','Zach'], ['Moritz','Zöchling'],
      ],
    ],
  ];
}

/**
 * Leistungsprofil je Schüler:in (1 = sehr stark ... 5 = gefährdet) und ein
 * optionaler Trend im 2. Semester (-1 = verbessert sich, +1 = lässt nach),
 * damit Auswertungen und Entscheidungshilfen sichtbar unterschiedliche
 * Verläufe zeigen.
 */
function demo_installation_student_profile(string $classCode, int $pos): array {
  $levels = [2,3,1,3,2,4,2,3,5,2,3,1,4,3,2,3,2,4,1,3,3,2,4,3];
  $offset = $classCode === '3HLW' ? 5 : 0;
  $level = $levels[($pos + $offset) % count($levels)];
  $trend = 0;
  if($classCode === '2HLW' && in_array($pos, [5, 12], true)) $trend = -1;
  if($classCode === '2HLW' && $pos === 16) $trend = 1;
  if($classCode === '3HLW' && in_array($pos, [3, 18], true)) $trend = -1;
  if($classCode === '3HLW' && $pos === 9) $trend = 1;
  return ['level' => $level, 'trend' => $trend];
}

function demo_installation_student_level(array $profile, bool $secondSemester): int {
  $level = (int)$profile['level'] + ($secondSemester ? (int)$profile['trend'] : 0);
  return max(1, min(5, $level));
}

/** UE-Raster der Demoschule (Admin > Unterrichtszeiten). */
function demo_installation_unit_times(): array {
  return [
    1 => ['07:45', '08:35'],
    2 => ['08:35', '09:25'],
    3 => ['09:40', '10:30'],
    4 => ['10:30', '11:20'],
    5 => ['11:30', '12:20'],
    6 => ['12:20', '13:10'],
    7 => ['13:40', '14:30'],
    8 => ['14:30', '15:20'],
    9 => ['15:30', '16:20'],
    10 => ['16:20', '17:10'],
  ];
}

/**
 * Wochenstundenplan der Demo-Lehrkraft im WebUntis-Schema:
 * [Wochentag (1=Mo..5=Fr), UE-Liste, Klasse, Fach, Raum].
 * 2HLW: BW 2, RWCO 3, APM 2 Wochenstunden; 3HLW: BW 2, RWCO 3 Wochenstunden.
 */
function demo_installation_timetable(): array {
  return [
    [1, [1,2], '2HLW', 'RWCO', 'EDV 1'],
    [1, [4],   '3HLW', 'BW',   'R 2.04'],
    [2, [3],   '2HLW', 'BW',   'R 1.12'],
    [2, [5,6], '3HLW', 'RWCO', 'EDV 1'],
    [3, [2],   '3HLW', 'BW',   'R 2.04'],
    [3, [7,8], '2HLW', 'APM',  'R 1.12'],
    [4, [1],   '2HLW', 'BW',   'R 1.12'],
    [4, [4],   '3HLW', 'RWCO', 'R 2.04'],
    [5, [3],   '2HLW', 'RWCO', 'R 1.12'],
  ];
}

/** Stoffverteilung über das Schuljahr je Klasse/Fach (Stundenthemen). */
function demo_installation_topics(): array {
  return [
    '2HLW' => [
      'BW' => ['Unternehmen und Umfeld','Rechtsformen','Kaufvertrag','Kaufvertragsstörungen','Zahlungsverkehr','Marktforschung','Marketing-Mix','Beschaffung und Lagerhaltung','Personalmanagement: Grundlagen','Arbeitsrecht: Grundlagen','Jahreswiederholung'],
      'RWCO' => ['Belege und Grundbuch','Bestandskonten','Erfolgskonten','Umsatzsteuer','Wareneinkauf und -verkauf','Skonto, Rabatt, Rücksendungen','Anlagenbuchhaltung','Personalverrechnung: Einführung','Inventur','Einnahmen-Ausgaben-Rechnung','Jahreswiederholung'],
      'APM' => ['Projektidee und Projektauftrag','Projektumfeld- und Stakeholderanalyse','Projektziele (SMART)','Projektstrukturplan','Rollen und Kommunikation im Team','Meilenstein- und Terminplanung','Risikoanalyse','Projektdurchführung und Statusberichte','Projektpräsentation vorbereiten','Projektabschluss und Reflexion'],
    ],
    '3HLW' => [
      'BW' => ['Finanzierung','Investitionsrechnung','Unternehmensgründung und Businessplan','Aufbauorganisation','Ablauforganisation','Personalplanung und -auswahl','Personalentwicklung','Logistik','Qualitätsmanagement','Jahreswiederholung'],
      'RWCO' => ['Doppelte Buchhaltung: Wiederholung','Personalverrechnung','Anlagenbewertung und Abschreibung','Rechnungsabgrenzung','Rückstellungen','Jahresabschluss','Kostenarten','Betriebsabrechnungsbogen','Kalkulation','Deckungsbeitragsrechnung','Jahreswiederholung'],
    ],
  ];
}

/* ------------------------------------------------------------------------
 * Schulkalender (Niederösterreich, vereinfacht)
 * --------------------------------------------------------------------- */

function demo_installation_easter(int $year): DateTimeImmutable {
  $a = $year % 19; $b = intdiv($year, 100); $c = $year % 100;
  $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
  $h = (19 * $a + $b - $d - $g + 15) % 30;
  $i = intdiv($c, 4); $k = $c % 4;
  $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
  $m = intdiv($a + 11 * $h + 22 * $l, 451);
  $month = intdiv($h + $l - 7 * $m + 114, 31);
  $day = (($h + $l - 7 * $m + 114) % 31) + 1;
  return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
}

/** Unterrichtsfreie Tage als Set ['Y-m-d' => true]. */
function demo_installation_school_free_days(array $period): array {
  $startYear = (int)substr((string)$period['semester1_from'], 0, 4);
  $endYear = $startYear + 1;
  $free = [];
  $addRange = static function(DateTimeImmutable $from, DateTimeImmutable $to) use (&$free): void {
    for($d = $from; $d <= $to; $d = $d->modify('+1 day')) $free[$d->format('Y-m-d')] = true;
  };
  $date = static fn(int $y, string $md): DateTimeImmutable => new DateTimeImmutable(sprintf('%04d-%s', $y, $md));

  $addRange($date($startYear, '10-26'), $date($startYear, '11-02')); // Nationalfeiertag, Herbstferien, Allerheiligen/Allerseelen
  $free[$date($startYear, '11-15')->format('Y-m-d')] = true;          // Hl. Leopold (NÖ)
  $free[$date($startYear, '12-08')->format('Y-m-d')] = true;          // Mariä Empfängnis
  $addRange($date($startYear, '12-24'), $date($endYear, '01-06'));    // Weihnachtsferien

  $febFirst = $date($endYear, '02-01');
  $semesterBreak = $febFirst->modify('+'.((8 - (int)$febFirst->format('N')) % 7).' days'); // erster Montag im Februar
  $addRange($semesterBreak, $semesterBreak->modify('+4 days'));      // Semesterferien NÖ

  $easter = demo_installation_easter($endYear);
  $addRange($easter->modify('-8 days'), $easter->modify('+1 day'));  // Osterferien
  $free[$date($endYear, '05-01')->format('Y-m-d')] = true;            // Staatsfeiertag
  $free[$easter->modify('+39 days')->format('Y-m-d')] = true;         // Christi Himmelfahrt
  $addRange($easter->modify('+48 days'), $easter->modify('+51 days')); // Pfingstferien
  $free[$easter->modify('+60 days')->format('Y-m-d')] = true;         // Fronleichnam
  return $free;
}

/** Alle Unterrichtstage (Mo-Fr) des Demoschuljahres, chronologisch. */
function demo_installation_school_days(array $period): array {
  $start = new DateTimeImmutable((string)$period['semester1_from']);
  $start = $start->modify('+'.((8 - (int)$start->format('N')) % 7).' days'); // erster Montag im September

  // Letzter Schultag: Freitag vor dem ersten Samstag zwischen 28.6. und 4.7.
  $endYear = (int)substr((string)$period['semester2_to'], 0, 4);
  $end = new DateTimeImmutable(sprintf('%04d-06-28', $endYear));
  while((int)$end->format('N') !== 6) $end = $end->modify('+1 day');
  $end = $end->modify('-1 day');

  $free = demo_installation_school_free_days($period);
  $days = [];
  for($d = $start; $d <= $end; $d = $d->modify('+1 day')){
    if((int)$d->format('N') > 5) continue;
    if(isset($free[$d->format('Y-m-d')])) continue;
    $days[] = $d;
  }
  return $days;
}

/** Erstes Datum aus $dates (aufsteigend sortiert, 'Y-m-d'), das >= $target ist; sonst das letzte. */
function demo_installation_snap_date(array $dates, string $target): string {
  foreach($dates as $date){
    if($date >= $target) return $date;
  }
  return (string)end($dates);
}

/** Gewichtete Zufallsauswahl: $weights = [key => weight]. */
function demo_installation_pick_weighted(array $weights) {
  $total = array_sum($weights);
  if($total <= 0) return array_key_first($weights);
  $r = mt_rand(1, (int)$total);
  foreach($weights as $key => $weight){
    $r -= (int)$weight;
    if($r <= 0) return $key;
  }
  return array_key_last($weights);
}

function demo_installation_pick(array $list) {
  return $list[mt_rand(0, count($list) - 1)];
}

/* ------------------------------------------------------------------------
 * Seed
 * --------------------------------------------------------------------- */

function demo_installation_seed(PDO $pdo, string $schoolYearLabel): array {
  $period = demo_installation_period_from_label($schoolYearLabel);
  $password = 'DemoZugang47!';
  $pdo->beginTransaction();
  mt_srand(DEMO_INSTALLATION_RANDOM_SEED);
  try{
    demo_installation_clear($pdo);

    // Idempotent: reset can recover from partially completed demo installs
    // where the demo accounts already exist but later seed steps failed.
    $adminId = demo_installation_create_user($pdo, 'demoadmin', 'Demo', 'Admin', 'admin', $password, false, true);
    $teacherId = demo_installation_create_user($pdo, 'demolehrer', 'Demo', 'Lehrer:in', 'teacher', $password, false, true);
    demo_installation_set_teacher_preferences($pdo, $teacherId);
    demo_installation_set_teacher_preferences($pdo, $adminId);

    $now = now_iso();
    $schoolId = demo_installation_upsert_school($pdo, 'Demoschule HLW', "Beispielstraße 1\n3500 Musterstadt");
    $schoolFormId = demo_installation_upsert_school_form($pdo, $schoolId, 'HLW', 'Höhere Lehranstalt für wirtschaftliche Berufe');
    $periodSetId = demo_installation_upsert_period_set($pdo, $schoolId, $period);
    $period['id'] = $periodSetId;
    demo_installation_normalize_school_year_scope($pdo, $schoolId, $periodSetId, $period);
    demo_installation_seed_unit_times($pdo, $schoolId);

    $subjectIds = [];
    foreach(demo_installation_subject_definitions() as $code => $subject){
      $subjectIds[$code] = demo_installation_upsert_subject($pdo, $code, $subject['name'], (int)$subject['sa']);
      $pdo->prepare("INSERT IGNORE INTO subject_school_forms(subject_id,school_form_id) VALUES(?,?)")
          ->execute([$subjectIds[$code], $schoolFormId]);
    }

    $pdo->prepare("INSERT IGNORE INTO teacher_schools(teacher_id,school_id) VALUES(?,?)")->execute([$adminId, $schoolId]);
    $pdo->prepare("INSERT IGNORE INTO teacher_schools(teacher_id,school_id) VALUES(?,?)")->execute([$teacherId, $schoolId]);

    $classes = [];
    foreach(demo_installation_class_definitions() as $classCode => $def){
      $classId = demo_installation_upsert_class($pdo, $periodSetId, $schoolFormId, $classCode, (int)$def['year'], (string)$def['label']);
      $classSubjectIds = [];
      foreach($def['subjects'] as $code) $classSubjectIds[$code] = $subjectIds[$code];
      demo_installation_clean_context($pdo, $classId, $classSubjectIds, $teacherId);
      foreach($classSubjectIds as $subjectId){
        $pdo->prepare("INSERT INTO teacher_assignments(teacher_id,class_id,subject_id,status)
                       VALUES(?,?,?,'active')
                       ON DUPLICATE KEY UPDATE status='active', ended_at=NULL, ended_by=NULL, end_note=NULL")
            ->execute([$teacherId, $classId, $subjectId]);
      }

      $students = [];
      $insStudent = $pdo->prepare("INSERT INTO students(class_id,first_name,last_name,is_active) VALUES(?,?,?,1)");
      $insEnrollment = $pdo->prepare("INSERT INTO class_enrollments(student_id,class_id,school_period_set_id,status,entry_date,created_at,updated_at)
                                      VALUES(?,?,?,?,?,?,?)");
      foreach($def['students'] as $pos => $name){
        $insStudent->execute([$classId, $name[0], $name[1]]);
        $studentId = (int)$pdo->lastInsertId();
        $insEnrollment->execute([$studentId, $classId, $periodSetId, 'active', $period['semester1_from'], $now, $now]);
        $students[] = [
          'id' => $studentId,
          'pos' => $pos,
          'first_name' => $name[0],
          'last_name' => $name[1],
          'profile' => demo_installation_student_profile($classCode, $pos),
        ];
      }
      $classes[$classCode] = ['id' => $classId, 'subjects' => $classSubjectIds, 'students' => $students];
    }

    demo_installation_clean_picklist_options($pdo);
    demo_installation_seed_criteria_suggestions($pdo, $schoolFormId);
    $options = demo_installation_seed_picklists($pdo, $teacherId, $subjectIds);
    $criteriaIdsBySubject = demo_installation_seed_criteria($pdo, $subjectIds);

    foreach($classes as $class){
      foreach($class['subjects'] as $code => $subjectId){
        $weights = demo_installation_subject_definitions()[$code]['weights'];
        $pdo->prepare("INSERT INTO assessment_weight_settings(teacher_id,class_id,subject_id,school_period_set_id,assessment_model,participation_weight,special_oral_weight,special_written_weight,first_semester_to_annual_weight,current_year_to_annual_weight,created_at,updated_at)
                       VALUES(?,?,?,?,?,?,?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE
                         assessment_model=VALUES(assessment_model),
                         participation_weight=VALUES(participation_weight),
                         special_oral_weight=VALUES(special_oral_weight),
                         special_written_weight=VALUES(special_written_weight),
                         first_semester_to_annual_weight=VALUES(first_semester_to_annual_weight),
                         current_year_to_annual_weight=VALUES(current_year_to_annual_weight),
                         updated_at=VALUES(updated_at)")
            ->execute([$teacherId, $class['id'], $subjectId, $periodSetId, 'yearly', $weights[0], $weights[1], $weights[2], 40, 60, $now, $now]);
      }
    }

    $lessons = demo_installation_seed_timetable($pdo, $teacherId, $classes, $subjectIds, $period);
    demo_installation_seed_webuntis_mappings($pdo, $teacherId, $subjectIds);
    demo_installation_seed_participation($pdo, $teacherId, $classes, $lessons, $options, $criteriaIdsBySubject, $period);
    demo_installation_seed_written_assessments($pdo, $teacherId, $classes, $lessons, $period);
    demo_installation_seed_oral_assessments($pdo, $teacherId, $classes, $lessons, $period);
    demo_installation_seed_student_groups($pdo, $teacherId, $classes);
    demo_installation_seed_competence_observations($pdo, $teacherId, $classes, $lessons);
    demo_installation_seed_learning_feedback($pdo, $teacherId, $classes, $lessons);
    demo_installation_seed_seating_plans($pdo, $teacherId, $classes);
    // Bewusst KEINE Abschlussbeurteilungen (final_assessments): Das Demoschuljahr
    // ist noch offen, damit Lehrkräfte Schulnachricht und Jahresbeurteilung
    // selbst aus den vorhandenen Daten erstellen und ausprobieren können.

    $classIds = [];
    $studentCount = 0;
    foreach($classes as $classCode => $class){
      $classIds[$classCode] = $class['id'];
      $studentCount += count($class['students']);
    }

    demo_installation_setting_set($pdo, 'installation_mode', 'demo');
    demo_installation_setting_set($pdo, 'demo_installation_active', '1');
    demo_installation_setting_set($pdo, 'demo_installation_school_year', $period['label']);
    demo_installation_setting_set($pdo, 'demo_installation_last_reset_at', now_iso());
    demo_installation_setting_set($pdo, 'demo_installation_seed_json', json_encode([
      'school_id' => $schoolId,
      'school_form_id' => $schoolFormId,
      'school_period_set_id' => $periodSetId,
      'class_ids' => $classIds,
      'teacher_id' => $teacherId,
      'admin_id' => $adminId,
      'subject_ids' => $subjectIds,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $pdo->commit();
    mt_srand();
    return [
      'school_year' => $period['label'],
      'admin_username' => 'demoadmin',
      'teacher_username' => 'demolehrer',
      'password' => $password,
      'school' => 'Demoschule HLW',
      'class' => implode(', ', array_keys($classIds)),
      'classes' => array_keys($classIds),
      'subjects' => array_keys($subjectIds),
      'students' => $studentCount,
      'admin_id' => $adminId,
      'teacher_id' => $teacherId,
    ];
  }catch(Throwable $e){
    if($pdo->inTransaction()) $pdo->rollBack();
    mt_srand();
    throw $e;
  }
}

function demo_installation_seed_unit_times(PDO $pdo, int $schoolId): void {
  $now = now_iso();
  $pdo->prepare("DELETE FROM lesson_unit_times WHERE school_id=?")->execute([$schoolId]);
  $ins = $pdo->prepare("INSERT INTO lesson_unit_times(school_id,unit,start_time,end_time,updated_at) VALUES(?,?,?,?,?)");
  foreach(demo_installation_unit_times() as $unit => [$start, $end]){
    $ins->execute([$schoolId, $unit, $start.':00', $end.':00', $now]);
  }
}

function demo_installation_seed_picklists(PDO $pdo, int $teacherId, array $subjectIds): array {
  $g = static fn(string $type, string $label, int $sort, ?string $mode = null, ?string $impactKind = null): int
    => demo_installation_add_option($pdo, $type, $label, $sort, 'global', null, null, $mode, $impactKind);
  $t = static fn(string $type, string $label, int $sort, ?string $subjectCode = null, ?string $mode = null): int
    => demo_installation_add_option($pdo, $type, $label, $sort, 'teacher', $teacherId, $subjectCode !== null ? ($subjectIds[$subjectCode] ?? null) : null, $mode, null);

  // --- Vorgaben der Administration (scope 'global') ---
  $options = [
    'reason' => [
      'discussion' => ['id' => $g('reason', 'Diskussion / Unterrichtsgespräch', 10, 'formative'), 'label' => 'Diskussion / Unterrichtsgespräch', 'mode' => 'formative'],
      'exercise' => ['id' => $g('reason', 'Übungsphase', 20, 'formative'), 'label' => 'Übungsphase', 'mode' => 'formative'],
      'homework' => ['id' => $g('reason', 'Hausübung / Sicherung', 30, 'summative'), 'label' => 'Hausübung / Sicherung', 'mode' => 'summative'],
      'group' => ['id' => $g('reason', 'Gruppenarbeit / Projekt', 40, 'formative'), 'label' => 'Gruppenarbeit / Projekt', 'mode' => 'formative'],
      'presentation' => ['id' => $g('reason', 'Präsentation / Kurzbeitrag', 50, 'summative'), 'label' => 'Präsentation / Kurzbeitrag', 'mode' => 'summative'],
    ],
    'impact' => [
      'strong' => ['id' => $g('impact', 'stark positiv (++)', 10, null, 'positive'), 'label' => 'stark positiv (++)', 'kind' => 'positive'],
      'positive' => ['id' => $g('impact', 'positiv (+)', 20, null, 'positive'), 'label' => 'positiv (+)', 'kind' => 'positive'],
      'neutral' => ['id' => $g('impact', 'unauffällig (~)', 30, null, 'neutral'), 'label' => 'unauffällig (~)', 'kind' => 'neutral'],
      'negative' => ['id' => $g('impact', 'negativ (-)', 40, null, 'negative'), 'label' => 'negativ (-)', 'kind' => 'negative'],
      'weak' => ['id' => $g('impact', 'kaum nachweisbar (-)', 50, null, 'negative'), 'label' => 'kaum nachweisbar (-)', 'kind' => 'negative'],
    ],
    'performance' => [
      'oral' => $g('performance', 'mündlich', 10),
      'written' => $g('performance', 'schriftlich', 20),
      'practical' => $g('performance', 'praktisch', 30),
      'graphic' => $g('performance', 'graphisch', 40),
    ],
    'social_form' => [
      'single' => $g('social_form', 'Einzelarbeit', 10),
      'pair' => $g('social_form', 'Partnerarbeit', 20),
      'group' => $g('social_form', 'Gruppenarbeit', 30),
      'plenum' => $g('social_form', 'Plenum / Klassengespräch', 40),
    ],
    'phase' => [
      'intro' => $g('phase', 'Einstieg', 10),
      'work' => $g('phase', 'Erarbeitung', 20),
      'practice' => $g('phase', 'Übung', 30),
      'secure' => $g('phase', 'Sicherung', 40),
      'present' => $g('phase', 'Präsentation', 50),
      'reflect' => $g('phase', 'Reflexion', 60),
    ],
    'homework' => [
      'done' => $g('homework', 'erledigt', 10),
      'partial' => $g('homework', 'teilweise erledigt', 20),
      'missing' => $g('homework', 'nicht erledigt', 30),
      'late' => $g('homework', 'nachgereicht', 40),
    ],
    'observation_group' => [
      $g('observation_group', 'Verstehen / Erfassen', 10),
      $g('observation_group', 'Anwenden / Transfer', 20),
      $g('observation_group', 'Argumentieren / Erklären', 30),
      $g('observation_group', 'Gestalten / Eigene Lösung', 40),
    ],
  ];

  // --- Erweiterungen der Demo-Lehrkraft (scope 'teacher') ---
  // Zeigen, dass Lehrkräfte die Vorgaben ergänzen können: allgemein oder nur für ein Fach.
  $options['reason']['booking'] = ['id' => $t('reason', 'Buchungsübung am Beleg', 60, 'RWCO', 'formative'), 'label' => 'Buchungsübung am Beleg', 'mode' => 'formative'];
  $options['reason']['meeting'] = ['id' => $t('reason', 'Projektmeeting / Stand-up', 60, 'APM', 'formative'), 'label' => 'Projektmeeting / Stand-up', 'mode' => 'formative'];
  $options['performance']['digital'] = $t('performance', 'digital (am PC)', 50, 'RWCO');
  $options['social_form']['cool'] = $t('social_form', 'COOL-Arbeitsauftrag (selbstständig)', 50);
  $options['phase']['project'] = $t('phase', 'Projektarbeit im Team', 70, 'APM');

  // Beobachtungsbereiche gehören zur (verbliebenen) Achse 1 "kognitiver
  // Fokus"; Achse 2 wurde zugunsten der Kompetenz-Beobachtung archiviert.
  try{
    demo_installation_delete_by_ids($pdo, 'UPDATE participation_options SET observation_axis=1 WHERE id IN', $options['observation_group']);
  }catch(Throwable $e){
    // Spalte noch nicht migriert - unkritisch.
  }
  return $options;
}

function demo_installation_seed_criteria(PDO $pdo, array $subjectIds): array {
  $criteriaBySubject = [
    'BW' => ['Fachbegriffe korrekt verwenden', 'Fallbeispiele betriebswirtschaftlich analysieren', 'Entscheidungen begründen', 'Rechtliche Rahmenbedingungen berücksichtigen', 'Unterlagen vollständig führen'],
    'RWCO' => ['Buchungssätze korrekt bilden', 'Belege richtig zuordnen', 'Rechenwege nachvollziehbar darstellen', 'Kennzahlen interpretieren', 'Ergebnisse auf Plausibilität prüfen'],
    'APM' => ['Projektauftrag klären', 'Zeitplan realistisch erstellen', 'Teambeitrag sichtbar machen', 'Ergebnisse nachvollziehbar dokumentieren', 'Stakeholder angemessen informieren'],
  ];
  $result = [];
  $insSet = $pdo->prepare("INSERT INTO criteria_sets(name,scope,subject_id,teacher_id) VALUES(?,?,?,NULL)");
  $insCriterion = $pdo->prepare("INSERT INTO criteria(criteria_set_id,label,category,active) VALUES(?,?,?,1)");
  foreach($criteriaBySubject as $code => $labels){
    if(empty($subjectIds[$code])) continue;
    $insSet->execute([$code.' Beurteilungskriterien', 'subject', $subjectIds[$code]]);
    $setId = (int)$pdo->lastInsertId();
    $result[$code] = [];
    foreach($labels as $label){
      $insCriterion->execute([$setId, $label, 'Fachkompetenz']);
      $result[$code][] = (int)$pdo->lastInsertId();
    }
  }
  return $result;
}

/**
 * Legt die Unterrichtsstunden des ganzen Schuljahres so an, wie sie ein
 * WebUntis-Import erzeugen würde (source='webuntis', Uhrzeit, Raum, UE,
 * external_uid). Rückgabe: [Klasse][Fach] => Liste von
 * ['id','date','unit','units','topic'] in zeitlicher Reihenfolge.
 */
function demo_installation_seed_timetable(PDO $pdo, int $teacherId, array $classes, array $subjectIds, array $period): array {
  $unitTimes = demo_installation_unit_times();
  $topics = demo_installation_topics();
  $timetable = demo_installation_timetable();
  $days = demo_installation_school_days($period);

  // Zuerst alle Termine je Klasse/Fach sammeln, damit die Stoffverteilung
  // gleichmäßig über das Jahr gelegt werden kann.
  $slots = [];
  foreach($days as $day){
    $dow = (int)$day->format('N');
    foreach($timetable as [$weekday, $units, $classCode, $subjectCode, $room]){
      if($weekday !== $dow || !isset($classes[$classCode]['subjects'][$subjectCode])) continue;
      $slots[$classCode][$subjectCode][] = [$day->format('Y-m-d'), $units, $room];
    }
  }

  $ins = $pdo->prepare("INSERT INTO lesson_sessions(teacher_id,class_id,subject_id,lesson_date,lesson_unit,start_time,end_time,room,source,external_uid,topic,created_at)
                        VALUES(?,?,?,?,?,?,?,?,'webuntis',?,?,?)");
  $lessons = [];
  $now = now_iso();
  foreach($slots as $classCode => $bySubject){
    foreach($bySubject as $subjectCode => $list){
      $topicList = $topics[$classCode][$subjectCode] ?? ['Unterricht'];
      $total = count($list);
      $lessons[$classCode][$subjectCode] = [];
      foreach($list as $idx => [$date, $units, $room]){
        $topic = $topicList[min(count($topicList) - 1, intdiv($idx * count($topicList), max(1, $total)))];
        $unitLabel = implode(',', $units);
        $start = $unitTimes[$units[0]][0].':00';
        $end = $unitTimes[$units[count($units) - 1]][1].':00';
        $uid = sprintf('demo-%s-%s-%s-%s@webuntis.demo', str_replace('-', '', $date), strtolower($classCode), strtolower($subjectCode), str_replace(',', '-', $unitLabel));
        $ins->execute([$teacherId, $classes[$classCode]['id'], $subjectIds[$subjectCode], $date, $unitLabel, $start, $end, $room, $uid, $topic, $now]);
        $lessons[$classCode][$subjectCode][] = [
          'id' => (int)$pdo->lastInsertId(),
          'date' => $date,
          'unit' => $unitLabel,
          'units' => count($units),
          'topic' => $topic,
        ];
      }
    }
  }
  return $lessons;
}

function demo_installation_seed_webuntis_mappings(PDO $pdo, int $teacherId, array $subjectIds): void {
  $now = now_iso();
  $ins = $pdo->prepare("INSERT INTO webuntis_subject_mappings(teacher_id,webuntis_code,action,subject_id,note,created_at,updated_at)
                        VALUES(?,?,?,?,?,?,?)
                        ON DUPLICATE KEY UPDATE action=VALUES(action), subject_id=VALUES(subject_id), note=VALUES(note), updated_at=VALUES(updated_at)");
  $ins->execute([$teacherId, 'RW', 'subject', $subjectIds['RWCO'] ?? null, 'Demo: WebUntis-Kürzel RW entspricht RWCO.', $now, $now]);
  $ins->execute([$teacherId, 'KV', 'ignore', null, 'Demo: Klassenvorstandsstunde - keine Unterrichtsstunde für die Mitarbeitserfassung.', $now, $now]);
}

function demo_installation_observation_texts(): array {
  return [
    'strong' => ['Komplexe Aufgabe souverän gelöst und der Klasse erklärt', 'Sehr präziser, weiterführender Beitrag', 'Transfer auf einen neuen Fall eigenständig geschafft', 'Fehler in der Musterlösung selbst entdeckt und begründet'],
    'positive' => ['Beitrag fachlich korrekt und gut begründet', 'Lösungsweg selbstständig erklärt', 'Mitschüler:in beim Lösen unterstützt', 'Fachbegriffe sicher verwendet', 'Eigene Beispiele aus der Praxis eingebracht'],
    'neutral' => ['Mitgearbeitet, Beitrag ohne besondere Auffälligkeit', 'Aufgabe im Wesentlichen gelöst', 'Auf Nachfrage richtig geantwortet', 'Arbeitsauftrag erledigt, wenig eigene Beiträge'],
    'negative' => ['Aufgabe nur teilweise bearbeitet', 'Fachbegriffe noch unsicher', 'Hausübung unvollständig', 'Lösungsweg nicht nachvollziehbar dargestellt'],
    'weak' => ['Kaum Beitrag in der Arbeitsphase', 'Arbeitsauftrag nicht begonnen', 'Unterlagen fehlten', 'Auf Nachfrage keine Antwort'],
  ];
}

function demo_installation_seed_participation(PDO $pdo, int $teacherId, array $classes, array $lessons, array $options, array $criteriaIdsBySubject, array $period): void {
  $impactWeightsByLevel = [
    1 => ['strong' => 35, 'positive' => 45, 'neutral' => 15, 'negative' => 5, 'weak' => 0],
    2 => ['strong' => 15, 'positive' => 45, 'neutral' => 30, 'negative' => 8, 'weak' => 2],
    3 => ['strong' => 5, 'positive' => 30, 'neutral' => 45, 'negative' => 15, 'weak' => 5],
    4 => ['strong' => 2, 'positive' => 15, 'neutral' => 40, 'negative' => 28, 'weak' => 15],
    5 => ['strong' => 0, 'positive' => 8, 'neutral' => 30, 'negative' => 35, 'weak' => 27],
  ];
  $reasonWeightsBySubject = [
    'BW' => ['discussion' => 35, 'exercise' => 25, 'homework' => 15, 'group' => 15, 'presentation' => 10],
    'RWCO' => ['discussion' => 10, 'exercise' => 30, 'homework' => 25, 'group' => 10, 'presentation' => 5, 'booking' => 20],
    'APM' => ['discussion' => 10, 'exercise' => 10, 'homework' => 5, 'group' => 40, 'presentation' => 20, 'meeting' => 15],
  ];
  // Unterrichtsphase und Sozialform passend zum Anlass.
  $phaseWeightsByReason = [
    'discussion' => ['intro' => 40, 'work' => 40, 'reflect' => 20],
    'exercise' => ['practice' => 80, 'work' => 20],
    'homework' => ['secure' => 75, 'intro' => 25],
    'group' => ['work' => 65, 'practice' => 25, 'reflect' => 10],
    'presentation' => ['present' => 85, 'reflect' => 15],
    'booking' => ['practice' => 70, 'secure' => 30],
    'meeting' => ['project' => 60, 'reflect' => 40],
  ];
  $socialWeightsByReason = [
    'discussion' => ['plenum' => 80, 'pair' => 20],
    'exercise' => ['single' => 40, 'pair' => 35, 'cool' => 25],
    'homework' => ['single' => 70, 'plenum' => 30],
    'group' => ['group' => 85, 'pair' => 15],
    'presentation' => ['plenum' => 50, 'group' => 30, 'single' => 20],
    'booking' => ['single' => 45, 'pair' => 30, 'cool' => 25],
    'meeting' => ['group' => 100],
  ];
  // Hausübung-Status: immer beim Anlass "Hausübung", sonst nur in Stunden mit
  // Hausübungskontrolle; der Status passt zum Eindruck.
  $homeworkCheckChance = ['BW' => 30, 'RWCO' => 45, 'APM' => 10];
  $homeworkWeightsByKind = [
    'positive' => ['done' => 85, 'late' => 10, 'partial' => 5],
    'neutral' => ['done' => 60, 'partial' => 25, 'late' => 10, 'missing' => 5],
    'negative' => ['missing' => 45, 'partial' => 35, 'late' => 20],
  ];
  $performanceBySubject = [
    'BW' => ['oral' => 55, 'written' => 30, 'practical' => 5, 'graphic' => 10],
    'RWCO' => ['oral' => 20, 'written' => 55, 'digital' => 20, 'practical' => 5],
    'APM' => ['oral' => 30, 'written' => 15, 'practical' => 40, 'graphic' => 15],
  ];
  $texts = demo_installation_observation_texts();
  $semester2From = (string)$period['semester2_from'];
  $now = now_iso();

  $insEvent = $pdo->prepare("INSERT INTO participation_events(student_id,teacher_id,class_id,subject_id,lesson_id,event_date,reason_option_id,reason_label,impact_option_id,rating,impact_kind,social_form_option_id,phase_option_id,homework_option_id,reason_text,pedagogical_mode,created_at)
                             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
  $insOption = $pdo->prepare("INSERT INTO participation_event_options(event_id,option_id) VALUES(?,?)");
  $insCriterion = $pdo->prepare("INSERT INTO participation_event_criteria(event_id,criteria_id) VALUES(?,?)");
  $insLbvo = $pdo->prepare("INSERT IGNORE INTO participation_event_lbvo(event_id,tag,source,created_at) VALUES(?,?,?,?)");

  foreach($classes as $classCode => $class){
    foreach($class['subjects'] as $subjectCode => $subjectId){
      $entryCount = [];
      foreach($class['students'] as $student) $entryCount[$student['id']] = 0;
      $studentsById = [];
      foreach($class['students'] as $student) $studentsById[$student['id']] = $student;

      foreach($lessons[$classCode][$subjectCode] ?? [] as $lesson){
        // Nicht jede Stunde wird dokumentiert (Schularbeit, Film, Ausfall ...).
        if(mt_rand(1, 100) <= 12) continue;
        $secondSemester = $lesson['date'] >= $semester2From;
        $count = mt_rand(4, 7) + ($lesson['units'] > 1 ? 2 : 0);
        $homeworkCheck = mt_rand(1, 100) <= ($homeworkCheckChance[$subjectCode] ?? 20);

        // Wie der Quick-Pick: bevorzugt Schüler:innen mit wenigen Einträgen.
        $ranking = [];
        foreach($entryCount as $studentId => $n) $ranking[$studentId] = $n * 10 + mt_rand(0, 25);
        asort($ranking);
        $chosen = array_slice(array_keys($ranking), 0, min($count, count($ranking)));

        foreach($chosen as $studentId){
          $entryCount[$studentId]++;
          $student = $studentsById[$studentId];
          $level = demo_installation_student_level($student['profile'], $secondSemester);
          $impactKey = demo_installation_pick_weighted($impactWeightsByLevel[$level]);
          $impact = $options['impact'][$impactKey];
          $reasonKey = demo_installation_pick_weighted($reasonWeightsBySubject[$subjectCode]);
          $reason = $options['reason'][$reasonKey];
          $reasonText = $lesson['topic'].' · '.demo_installation_pick($texts[$impactKey]);

          $phaseWeights = $phaseWeightsByReason[$reasonKey];
          if($subjectCode === 'APM' && $reasonKey === 'group') $phaseWeights = ['project' => 70, 'work' => 20, 'reflect' => 10];
          $phaseId = $options['phase'][demo_installation_pick_weighted($phaseWeights)];
          $socialId = $options['social_form'][demo_installation_pick_weighted($socialWeightsByReason[$reasonKey])];
          $homeworkId = null;
          if($reasonKey === 'homework' || $homeworkCheck){
            $homeworkId = $options['homework'][demo_installation_pick_weighted($homeworkWeightsByKind[$impact['kind']])];
          }

          $insEvent->execute([
            $studentId, $teacherId, $class['id'], $subjectId, $lesson['id'], $lesson['date'],
            $reason['id'], $reason['label'], $impact['id'], $impact['label'], $impact['kind'],
            $socialId, $phaseId, $homeworkId,
            $reasonText, $reason['mode'], $now,
          ]);
          $eventId = (int)$pdo->lastInsertId();

          $insOption->execute([$eventId, $options['performance'][demo_installation_pick_weighted($performanceBySubject[$subjectCode])]]);
          $insOption->execute([$eventId, demo_installation_pick($options['observation_group'])]);
          $criteriaIds = $criteriaIdsBySubject[$subjectCode] ?? [];
          if($criteriaIds && mt_rand(1, 100) <= 75){
            $insCriterion->execute([$eventId, demo_installation_pick($criteriaIds)]);
          }
          $lbvTags = $impact['kind'] === 'positive' ? ['d','e'] : ($impact['kind'] === 'negative' ? ['b','d'] : ['c']);
          foreach($lbvTags as $tag){
            $insLbvo->execute([$eventId, $tag, 'auto', $now]);
          }
        }
      }
    }
  }
}

/** Note aus Leistungsprofil plus leichter Streuung. */
function demo_installation_grade_for(array $student, bool $secondSemester): int {
  $level = demo_installation_student_level($student['profile'], $secondSemester);
  $delta = demo_installation_pick_weighted(['-1' => 20, '0' => 60, '1' => 20]);
  return max(1, min(5, $level + (int)$delta));
}

function demo_installation_tendency(): ?string {
  return demo_installation_pick_weighted(['plus' => 20, '' => 60, 'minus' => 20]) ?: null;
}

function demo_installation_seed_written_assessments(PDO $pdo, int $teacherId, array $classes, array $lessons, array $period): void {
  $plans = [
    'BW' => [
      ['TEST', '10-19', 'Test', 1.0],
      ['SA', '12-01', '1. Schularbeit', 2.0],
      ['TEST', '03-08', 'Test', 1.0],
      ['SA', '05-03', '2. Schularbeit', 2.0],
    ],
    'RWCO' => [
      ['REVIEW', '10-12', 'Schriftliche Wiederholung', 1.0],
      ['SA', '11-23', '1. Schularbeit', 2.0],
      ['TASK', '03-15', 'Arbeitsauftrag Fallbeispiel', 1.0],
      ['SA', '05-10', '2. Schularbeit', 2.0],
    ],
    'APM' => [
      ['TASK', '10-14', 'Schriftlicher Projektauftrag', 1.0],
      ['OTHER', '01-20', 'Projekthandbuch Teil 1', 1.5],
      ['TASK', '03-17', 'Statusbericht', 1.0],
      ['OTHER', '06-09', 'Projektdokumentation', 1.5],
    ],
  ];
  $semester2From = (string)$period['semester2_from'];
  $insExam = $pdo->prepare("INSERT INTO exams(class_id,subject_id,teacher_id,exam_type,weight_multiplier,exam_date,title,created_at)
                            VALUES(?,?,?,?,?,?,?,?)");
  $insGrade = $pdo->prepare("INSERT INTO exam_grades(exam_id,student_id,grade,tendency,remark) VALUES(?,?,?,?,?)");

  foreach($classes as $classCode => $class){
    foreach($class['subjects'] as $subjectCode => $subjectId){
      $lessonList = $lessons[$classCode][$subjectCode] ?? [];
      if(!$lessonList) continue;
      $dates = array_column($lessonList, 'date');
      $topicByDate = array_column($lessonList, 'topic', 'date');
      foreach($plans[$subjectCode] ?? [] as [$type, $monthDay, $title, $weight]){
        $date = demo_installation_snap_date($dates, demo_installation_school_date($period, $monthDay));
        $fullTitle = $title;
        if($type !== 'SA' && $subjectCode !== 'APM' && !empty($topicByDate[$date])) $fullTitle .= ': '.$topicByDate[$date];
        $insExam->execute([$class['id'], $subjectId, $teacherId, $type, $weight, $date, $fullTitle, now_iso()]);
        $examId = (int)$pdo->lastInsertId();
        $secondSemester = $date >= $semester2From;
        foreach($class['students'] as $student){
          // Gelegentlich fehlt jemand (noch nicht nachgeschrieben).
          if($type !== 'SA' && mt_rand(1, 100) <= 4) continue;
          $grade = demo_installation_grade_for($student, $secondSemester);
          $remark = null;
          if($grade >= 5) $remark = 'Förderbedarf besprechen.';
          elseif($grade === 1 && mt_rand(1, 100) <= 40) $remark = 'Ausgezeichnete Arbeit.';
          $insGrade->execute([$examId, $student['id'], $grade, demo_installation_tendency(), $remark]);
        }
      }
    }
  }
}

function demo_installation_seed_oral_assessments(PDO $pdo, int $teacherId, array $classes, array $lessons, array $period): void {
  $semester2From = (string)$period['semester2_from'];
  $insOral = $pdo->prepare("INSERT INTO oral_assessments(class_id,subject_id,teacher_id,student_id,assessment_type,assessment_date,grade,tendency,remark,weight_multiplier,topic_area,questions,category,title,feedback,created_at)
                            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
  $examQuestions = [
    'BW' => 'Fallbeispiel analysieren, Fachbegriffe erklären, Entscheidung begründen.',
    'RWCO' => 'Buchungssätze zu Belegen bilden, Rechenweg erläutern, Ergebnis interpretieren.',
  ];
  $exerciseFeedback = [
    1 => 'Klar strukturiert, fachlich sicher und frei vorgetragen; Rückfragen souverän beantwortet.',
    2 => 'Gut aufbereitet und verständlich präsentiert; kleinere Unsicherheiten bei Detailfragen.',
    3 => 'Inhaltlich im Wesentlichen korrekt, Vortrag stellenweise abgelesen.',
    4 => 'Kernaussagen erkennbar, aber lückenhaft; Fachbegriffe noch unsicher.',
    5 => 'Wesentliche Inhalte fehlten; Präsentation nicht ausreichend vorbereitet.',
  ];

  foreach($classes as $classCode => $class){
    foreach($class['subjects'] as $subjectCode => $subjectId){
      $lessonList = $lessons[$classCode][$subjectCode] ?? [];
      if(!$lessonList) continue;
      $students = $class['students'];

      if($subjectCode === 'APM'){
        // Mündliche Übung: Projektpräsentationen aller Teams im Juni.
        $june = array_values(array_filter($lessonList, static fn($l) => $l['date'] >= demo_installation_school_date($period, '06-01')));
        if(!$june) $june = array_slice($lessonList, -3);
        foreach($students as $i => $student){
          $lesson = $june[intdiv($i, 7) % count($june)];
          $grade = demo_installation_grade_for($student, true);
          $insOral->execute([
            $class['id'], $subjectId, $teacherId, $student['id'], 'ORAL_EXERCISE', $lesson['date'],
            $grade, demo_installation_tendency(), null, 1.0,
            'Projektpräsentation', null, 'Mündliche Übung', 'Projektpräsentation APM',
            $exerciseFeedback[$grade], now_iso(),
          ]);
        }
        continue;
      }

      // Mündliche Übung (Kurzreferat) für einen Teil der Klasse, über das Jahr verteilt.
      $referatStudents = array_values(array_filter($students, static fn($s) => $s['pos'] % 3 === 0));
      foreach($referatStudents as $i => $student){
        $lesson = $lessonList[min(count($lessonList) - 1, 6 + $i * intdiv(count($lessonList) - 8, max(1, count($referatStudents))))];
        $grade = demo_installation_grade_for($student, $lesson['date'] >= $semester2From);
        $insOral->execute([
          $class['id'], $subjectId, $teacherId, $student['id'], 'ORAL_EXERCISE', $lesson['date'],
          $grade, demo_installation_tendency(), null, 1.0,
          $lesson['topic'], null, 'Mündliche Übung', 'Kurzreferat: '.$lesson['topic'],
          $exerciseFeedback[$grade], now_iso(),
        ]);
      }

      // Mündliche Prüfung (auf Wunsch / zur Notensicherung) für einige Schüler:innen.
      $examStudents = array_values(array_filter($students, static fn($s) => in_array($s['pos'] % 5, [1, 3], true)));
      $examStudents = array_slice($examStudents, 0, 6);
      foreach($examStudents as $i => $student){
        $target = $i < 2 ? '01-15' : '05-20';
        $date = demo_installation_snap_date(array_column($lessonList, 'date'), demo_installation_school_date($period, $target));
        $grade = demo_installation_grade_for($student, $date >= $semester2From);
        $topicByDate = array_column($lessonList, 'topic', 'date');
        $insOral->execute([
          $class['id'], $subjectId, $teacherId, $student['id'], 'ORAL_EXAM', $date,
          $grade, demo_installation_tendency(), $i < 2 ? 'Auf Wunsch der Schülerin/des Schülers.' : 'Zur Absicherung der Jahresbeurteilung.',
          1.0, $topicByDate[$date] ?? 'Stoff des Semesters', $examQuestions[$subjectCode] ?? null,
          'Besondere mündliche Leistungsfeststellung', 'Mündliche Prüfung '.$subjectCode, null, now_iso(),
        ]);
      }
    }
  }
}

function demo_installation_seed_student_groups(PDO $pdo, int $teacherId, array $classes): void {
  $now = now_iso();
  $insGroup = $pdo->prepare("INSERT INTO teacher_student_groups(teacher_id,class_id,subject_id,name,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?)");
  $insMember = $pdo->prepare("INSERT INTO teacher_student_group_members(group_id,student_id,sort) VALUES(?,?,?)");

  if(isset($classes['2HLW']['subjects']['APM'])){
    $class = $classes['2HLW'];
    $teams = ['Projektteam Charity-Lauf', 'Projektteam Schulcafé', 'Projektteam Tag der offenen Tür', 'Projektteam Generationen-Treff', 'Projektteam Nachhaltigkeitswoche'];
    $chunks = [];
    foreach($class['students'] as $i => $student) $chunks[$i % count($teams)][] = $student['id'];
    foreach($teams as $t => $name){
      $insGroup->execute([$teacherId, $class['id'], $class['subjects']['APM'], $name, 'Projektgruppe für das Jahresprojekt in APM.', $now, $now]);
      $groupId = (int)$pdo->lastInsertId();
      foreach($chunks[$t] ?? [] as $sort => $studentId) $insMember->execute([$groupId, $studentId, $sort]);
    }
  }

  if(isset($classes['3HLW']['subjects']['RWCO'])){
    $class = $classes['3HLW'];
    $members = array_values(array_filter($class['students'], static fn($s) => (int)$s['profile']['level'] >= 4));
    $insGroup->execute([$teacherId, $class['id'], $class['subjects']['RWCO'], 'Förderkurs Kostenrechnung', 'Zusätzliche Übungseinheiten vor der 2. Schularbeit.', $now, $now]);
    $groupId = (int)$pdo->lastInsertId();
    foreach($members as $sort => $student) $insMember->execute([$groupId, $student['id'], $sort]);
  }
}

function demo_installation_seed_competence_observations(PDO $pdo, int $teacherId, array $classes, array $lessons): void {
  $tagIds = [];
  try{
    foreach($pdo->query("SELECT id, category FROM competence_tags WHERE active=1")->fetchAll() as $row){
      $tagIds[(string)$row['category']][] = (int)$row['id'];
    }
  }catch(Throwable $e){
    return; // Kompetenz-Beobachtung noch nicht migriert.
  }
  if(!$tagIds) return;
  $allTags = array_merge(...array_values($tagIds));
  $now = now_iso();
  $insObs = $pdo->prepare("INSERT INTO competence_observations(teacher_id,student_id,class_id,subject_id,observation_date,created_at,updated_at) VALUES(?,?,?,?,?,?,?)");
  $insTag = $pdo->prepare("INSERT INTO competence_observation_tags(observation_id,tag_id) VALUES(?,?)");

  $targets = [['2HLW', 'APM', 3], ['3HLW', 'BW', 6], ['2HLW', 'BW', 8]]; // jede n-te Stunde
  foreach($targets as [$classCode, $subjectCode, $every]){
    if(!isset($classes[$classCode]['subjects'][$subjectCode])) continue;
    $class = $classes[$classCode];
    foreach(($lessons[$classCode][$subjectCode] ?? []) as $idx => $lesson){
      if($idx % $every !== 1) continue;
      $picked = [];
      $n = mt_rand(2, 4);
      while(count($picked) < $n){
        $student = demo_installation_pick($class['students']);
        $picked[$student['id']] = true;
      }
      foreach(array_keys($picked) as $studentId){
        $insObs->execute([$teacherId, $studentId, $class['id'], $class['subjects'][$subjectCode], $lesson['date'], $now, $now]);
        $obsId = (int)$pdo->lastInsertId();
        $tags = [demo_installation_pick($allTags)];
        if(mt_rand(1, 100) <= 40) $tags[] = demo_installation_pick($allTags);
        foreach(array_unique($tags) as $tagId) $insTag->execute([$obsId, $tagId]);
      }
    }
  }
}

/**
 * Formative Lernrückmeldungen (Issue #4): einige Lernziele je Klasse/Fach mit
 * Rückmeldungen, deren Lernstand im Laufe des Jahres steigt, sowie ein kleiner
 * Teil der Mitarbeitseinträge als "nur Lernrückmeldung" bzw. "private Notiz"
 * gekennzeichnet. So zeigt die Demo den getrennten Abschnitt in der
 * Auswertung und die Wirkung auf den MA-Vorschlag.
 */
function demo_installation_seed_learning_feedback(PDO $pdo, int $teacherId, array $classes, array $lessons): void {
  try{ $pdo->query("SELECT 1 FROM learning_feedback LIMIT 1"); }catch(Throwable $e){ return; }
  $goalsBySubject = [
    'RWCO' => [
      ['Bezugskalkulation durchführen', 'Einstandspreis ohne Hilfe richtig berechnet', ['Rabatt vor Skonto abziehen', 'Bezugskosten nicht vergessen', 'Ein Beispiel selbst erklären']],
      ['Belege richtig kontieren', 'Konto und Gegenkonto stimmen', ['Belegart zuerst bestimmen', 'Vorsteuer getrennt buchen', 'Kontenplan selbstständig nutzen']],
    ],
    'BW' => [
      ['Rechtsformen vergleichen', 'Haftung und Gründung je Rechtsform richtig begründet', ['Haftung von OG und KG unterscheiden', 'Mindestkapital der GmbH wiederholen', 'Fallbeispiel selbst lösen']],
      ['Marketing-Mix anwenden', 'Alle vier Ps an einem Produkt erklärt', ['Preispolitik an einem Beispiel zeigen', 'Zielgruppe genauer beschreiben', 'Eigene Kampagne skizzieren']],
    ],
    'APM' => [
      ['Projektauftrag formulieren', 'Ziele SMART formuliert, Nicht-Ziele genannt', ['Ziele messbar formulieren', 'Nicht-Ziele ergänzen', 'Auftrag im Team vorstellen']],
      ['Meilensteinplan erstellen', 'Realistische Meilensteine mit Datum', ['Abhängigkeiten prüfen', 'Pufferzeiten einplanen', 'Plan mit dem Team abstimmen']],
    ],
  ];
  $levels = ['not_yet', 'partly', 'mostly', 'secure'];
  $now = now_iso();
  $insGoal = $pdo->prepare("INSERT INTO learning_goals(teacher_id,class_id,subject_id,title,success_criterion,archived,created_at,updated_at,last_used_at) VALUES(?,?,?,?,?,0,?,?,?)");
  $insFb = $pdo->prepare("INSERT INTO learning_feedback(teacher_id,student_id,class_id,subject_id,lesson_id,feedback_date,learning_goal_id,learning_goal_label,success_criterion,level,observed_text,next_step,comment,author_role,visible_to_student,created_at,updated_at)
                          VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NULL,'teacher',0,?,?)");
  $observations = ['Arbeitet schon sehr sicher.', 'Braucht noch Unterstützung beim Ansatz.', 'Hat den Lösungsweg gut erklärt.', 'Fehler selbst gefunden und korrigiert.', ''];

  foreach($classes as $classCode => $class){
    foreach($class['subjects'] as $subjectCode => $subjectId){
      $goals = $goalsBySubject[$subjectCode] ?? null;
      $subjectLessons = $lessons[$classCode][$subjectCode] ?? [];
      if(!$goals || !$subjectLessons) continue;
      $goalIds = [];
      foreach($goals as $gi => [$title, $criterion]){
        $insGoal->execute([$teacherId, $class['id'], $subjectId, $title, $criterion, $now, $now, $now]);
        $goalIds[$gi] = (int)$pdo->lastInsertId();
      }
      $count = count($subjectLessons);
      foreach($subjectLessons as $idx => $lesson){
        if($idx % 5 !== 2) continue;
        $gi = ($idx < $count / 2) ? 0 : 1;
        [$title, $criterion, $steps] = $goals[$gi];
        $progress = ($idx % max(1, (int)floor($count / 2))) / max(1, $count / 2); // 0..1 innerhalb der Lernziel-Phase
        $picked = [];
        $n = mt_rand(2, 3);
        while(count($picked) < $n) $picked[demo_installation_pick($class['students'])['id']] = true;
        foreach(array_keys($picked) as $studentId){
          $lv = $levels[max(0, min(3, (int)floor($progress * 4) + mt_rand(-1, 1)))];
          $obs = demo_installation_pick($observations);
          $insFb->execute([$teacherId, $studentId, $class['id'], $subjectId, $lesson['id'] ?? null, $lesson['date'], $goalIds[$gi], $title, $criterion, $lv, ($obs !== '' ? $obs : null), $steps[min(2, (int)floor($progress * 3))], $now, $now]);
        }
      }
    }
  }

  // Ein kleiner Teil der Mitarbeit als Lernrückmeldung bzw. private Notiz.
  $ids = array_map('intval', $pdo->query("SELECT id FROM participation_events ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
  $upd = $pdo->prepare("UPDATE participation_events SET assessment_relevance=? WHERE id=?");
  foreach($ids as $id){
    $r = mt_rand(1, 100);
    if($r <= 6) $upd->execute(['formative', $id]);
    elseif($r === 7) $upd->execute(['private', $id]);
  }
}

/* ------------------------------------------------------------------------
 * Sitzpläne (Sitzplan-Editor, layout_type 'free')
 *
 * Die Geometrie entspricht den Vorlagen in assets/seating_layout.js
 * (buildTemplate), damit die Demo-Sitzpläne genau so aussehen, als hätte
 * die Lehrkraft sie im Editor aus einer Vorlage erzeugt.
 * --------------------------------------------------------------------- */

function demo_installation_js_round(float $v): int {
  return (int)floor($v + 0.5);
}

function demo_installation_layout_table(string $type, float $x, float $y, float $rot = 0): array {
  return ['type' => $type, 'x' => demo_installation_js_round($x), 'y' => demo_installation_js_round($y), 'rot' => demo_installation_js_round($rot)];
}

function demo_installation_seating_layout(string $template, int $n, array $params = []): array {
  $pitch = 74;
  $rowWidth = static fn(int $k): int => $k * $pitch + 4;
  $tables = [
    demo_installation_layout_table('board', 500, 28),
    demo_installation_layout_table('lt', 190, 104),
  ];
  $uShape = static function(array &$T, int $b, int $s, float $cx, float $y0): void {
    $step = 158; $x0 = $cx - ($b - 1) * $step / 2; $lx = $x0 - $step / 2 + 22; $rx = $cx + ($cx - $lx);
    for($i = 0; $i < $s; $i++){
      $T[] = demo_installation_layout_table('t2', $lx, $y0 + $i * $step, 90);
      $T[] = demo_installation_layout_table('t2', $rx, $y0 + $i * $step, -90);
    }
    $by = $y0 + max($s, 1) * $step - 30;
    for($i = 0; $i < $b; $i++) $T[] = demo_installation_layout_table('t2', $x0 + $i * $step, $by, 0);
  };

  if($template === 'reihen'){
    $size = max(1, min(3, (int)($params['size'] ?? 2)));
    $cols = max(1, min(8, (int)($params['cols'] ?? 3)));
    $rows = max(1, min(12, (int)($params['rows'] ?? max(1, min(10, (int)ceil($n / 6))))));
    $type = 't'.$size; $px = $rowWidth($size) + 70; $py = 100; $x0 = 500 - ($cols - 1) * $px / 2;
    for($r = 0; $r < $rows; $r++) for($c = 0; $c < $cols; $c++) $tables[] = demo_installation_layout_table($type, $x0 + $c * $px, 205 + $r * $py);
  } elseif($template === 'u'){
    $t2 = (int)ceil($n / 2);
    $b = max(1, min($t2, (int)($params['back'] ?? max(2, (int)round($t2 / 3)))));
    $sides = max(0, $t2 - $b);
    $uShape($tables, $b, (int)ceil($sides / 2), 500, 240);
  } elseif($template === 'inseln'){
    $k = max(3, min(8, (int)($params['isl'] ?? 4)));
    $count = (int)ceil($n / $k); $type = 'i'.$k; $w = max((int)floor($k / 2), 1) * $pitch + 4;
    $cols = $count <= 4 ? 2 : 3; $px = $w + 150; $x0 = 500 - ($cols - 1) * $px / 2;
    for($i = 0; $i < $count; $i++) $tables[] = demo_installation_layout_table($type, $x0 + ($i % $cols) * $px, 255 + intdiv($i, $cols) * 220);
  } elseif($template === 'edv'){
    $side = (int)ceil($n / 3); $back = max(0, $n - 2 * $side);
    $half = max($back * 84 / 2 + 130, 380); $lx = 500 - $half; $rx = 500 + $half;
    for($i = 0; $i < $side; $i++){
      $tables[] = demo_installation_layout_table('t1', $lx, 220 + $i * 84, -90);
      $tables[] = demo_installation_layout_table('t1', $rx, 220 + $i * 84, 90);
    }
    $by = 220 + $side * 84 + 70; $bx0 = 500 - ($back - 1) * 42;
    for($i = 0; $i < $back; $i++) $tables[] = demo_installation_layout_table('t1', $bx0 + $i * 84, $by, 180);
  }
  return ['version' => 1, 'tables' => $tables];
}

/** Belegt die Plätze eines Layouts der Reihe nach mit den (gemischten) Schüler:innen. */
function demo_installation_seating_seats(array $layout, array $studentIds): array {
  $seats = [];
  $queue = array_values($studentIds);
  foreach($layout['tables'] as $index => $table){
    $capacity = (int)seating_layout_type_seats((string)$table['type']);
    for($seat = 1; $seat <= $capacity && $queue; $seat++){
      $seats[] = [array_shift($queue), $index + 1, $seat];
    }
  }
  return $seats;
}

function demo_installation_seed_seating_plans(PDO $pdo, int $teacherId, array $classes): void {
  require_once __DIR__.'/seating_plans.php';
  // [Klasse, Fach, Name, Vorlage, Parameter]
  $plans = [
    ['2HLW', 'BW', 'Klassenraum R 1.12', 'reihen', []],
    ['2HLW', 'RWCO', 'EDV-Raum', 'edv', []],
    ['2HLW', 'RWCO', 'Klassenraum R 1.12', 'reihen', []],
    ['2HLW', 'APM', 'Projektinseln', 'inseln', ['isl' => 4]],
    ['3HLW', 'BW', 'Klassenraum R 2.04', 'reihen', []],
    ['3HLW', 'BW', 'Schularbeit', 'reihen', ['size' => 1, 'cols' => 5, 'rows' => 5]],
    ['3HLW', 'RWCO', 'U-Form', 'u', []],
  ];
  foreach($plans as $i => [$classCode, $subjectCode, $name, $template, $params]){
    if(!isset($classes[$classCode]['subjects'][$subjectCode])) continue;
    $class = $classes[$classCode];
    $studentIds = array_column($class['students'], 'id');
    // Die "Klassenraum"-Pläne einer Klasse teilen sich dieselbe Sitzordnung
    // (wie bei "Sitzplan aus anderem Fach übernehmen"), die übrigen werden gemischt.
    if(str_starts_with($name, 'Klassenraum')){
      mt_srand(DEMO_INSTALLATION_RANDOM_SEED + crc32($classCode));
    }
    shuffle($studentIds);
    $layout = demo_installation_seating_layout($template, count($studentIds), $params);
    save_free_seating_plan($pdo, $teacherId, $class['id'], $class['subjects'][$subjectCode], $name, $layout, demo_installation_seating_seats($layout, $studentIds));
  }
}

function demo_installation_reset(PDO $pdo, ?string $schoolYearLabel = null): array {
  if(!demo_installation_is_active($pdo)){
    throw new RuntimeException('Diese Installation ist nicht als Demoinstallation markiert.');
  }
  $label = $schoolYearLabel ?: demo_installation_setting_get($pdo, 'demo_installation_school_year', demo_installation_default_year_label());
  return demo_installation_seed($pdo, $label);
}

function demo_installation_remove(PDO $pdo, array $newAdmin): int {
  if(!demo_installation_is_active($pdo)){
    throw new RuntimeException('Diese Installation ist nicht als Demoinstallation markiert.');
  }
  $username = trim((string)($newAdmin['username'] ?? ''));
  $firstName = trim((string)($newAdmin['first_name'] ?? ''));
  $lastName = trim((string)($newAdmin['last_name'] ?? ''));
  $password = (string)($newAdmin['password'] ?? '');
  if($username === '' || $firstName === '' || $lastName === ''){
    throw new RuntimeException('Bitte Benutzername, Vorname und Nachname für das neue Administrationskonto angeben.');
  }

  $pdo->beginTransaction();
  try{
    $newAdminId = demo_installation_create_user($pdo, $username, $firstName, $lastName, 'admin', $password, true);
    demo_installation_clear($pdo, [$newAdminId]);
    demo_installation_setting_set($pdo, 'installation_mode', 'production');
    demo_installation_setting_set($pdo, 'demo_installation_active', '0');
    demo_installation_setting_set($pdo, 'demo_installation_removed_at', now_iso());
    demo_installation_setting_set($pdo, 'demo_installation_seed_json', '');
    $pdo->commit();
    return $newAdminId;
  }catch(Throwable $e){
    if($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}
