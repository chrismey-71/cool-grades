<?php
if(PHP_SAPI !== 'cli'){ http_response_code(404); exit; } // nur Kommandozeile
// Smoke-Test für Issue #4 (ohne App-Bootstrap): SQLite im Speicher, echte
// Funktionen aus lib/report_evaluation.php und lib/learning_feedback.php.
$app = dirname(__DIR__); // Aufruf: php tools/formative_feedback_smoke.php (benötigt pdo_sqlite)
require_once $app.'/lib/report_evaluation.php';
require_once $app.'/lib/learning_feedback.php';
require_once $app.'/lib/assessment_weights.php';

$fail = 0; $pass = 0;
function by_student(array $rows): array { $m=[]; foreach($rows as $r) $m[(int)$r['student_id']]=$r; return $m; }
function check(bool $cond, string $msg){ global $fail,$pass; if($cond){ $pass++; echo "  ok   $msg\n"; } else { $fail++; echo "  FAIL $msg\n"; } }

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("PRAGMA foreign_keys=ON");
$pdo->exec("
CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT);
CREATE TABLE school_period_sets(id INTEGER PRIMARY KEY, label TEXT, archived INT DEFAULT 0, is_current INT DEFAULT 1);
CREATE TABLE classes(id INTEGER PRIMARY KEY, name TEXT, school_period_set_id INT, is_archived INT DEFAULT 0, is_departed INT DEFAULT 0);
CREATE TABLE subjects(id INTEGER PRIMARY KEY, code TEXT, name TEXT, is_schularbeit_subject INT NULL);
CREATE TABLE students(id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, class_id INT, is_active INT DEFAULT 1);
CREATE TABLE class_enrollments(id INTEGER PRIMARY KEY, class_id INT, student_id INT, status TEXT, entry_date TEXT, exit_date TEXT);
CREATE TABLE lesson_sessions(id INTEGER PRIMARY KEY, teacher_id INT, class_id INT, subject_id INT, lesson_date TEXT, lesson_unit TEXT, topic TEXT);
CREATE TABLE participation_options(id INTEGER PRIMARY KEY, opt_type TEXT, label TEXT, sort INT DEFAULT 0);
CREATE TABLE participation_events(
  id INTEGER PRIMARY KEY, student_id INT, teacher_id INT, class_id INT, subject_id INT, lesson_id INT NULL, event_date TEXT,
  reason_option_id INT NULL, reason_label TEXT, impact_option_id INT NULL, rating TEXT, impact_kind TEXT NULL,
  social_form_option_id INT NULL, phase_option_id INT NULL, homework_option_id INT NULL,
  reason_text TEXT NULL, note TEXT NULL, pedagogical_mode TEXT NULL,
  assessment_relevance TEXT NOT NULL DEFAULT 'graded', created_at TEXT);
CREATE TABLE participation_event_options(event_id INT, option_id INT);
CREATE TABLE participation_event_criteria(event_id INT, criteria_id INT);
CREATE TABLE criteria(id INTEGER PRIMARY KEY, label TEXT, category TEXT);
CREATE TABLE participation_event_lbvo(event_id INT, tag TEXT, source TEXT, created_at TEXT);
CREATE TABLE exams(id INTEGER PRIMARY KEY, class_id INT, subject_id INT, exam_date TEXT, exam_type TEXT, title TEXT, weight_multiplier REAL DEFAULT 1);
CREATE TABLE exam_grades(id INTEGER PRIMARY KEY, exam_id INT, student_id INT, grade INT, tendency TEXT, remark TEXT);
CREATE TABLE oral_assessments(id INTEGER PRIMARY KEY, teacher_id INT, class_id INT, subject_id INT, student_id INT, assessment_date TEXT, assessment_type TEXT, impact_label TEXT, impact_kind TEXT, grade INT, tendency TEXT, weight_multiplier REAL, topic_area TEXT, questions TEXT, category TEXT, title TEXT);
CREATE TABLE learning_goals(id INTEGER PRIMARY KEY AUTOINCREMENT, teacher_id INT NOT NULL, class_id INT NOT NULL, subject_id INT NOT NULL, title VARCHAR(190) NOT NULL,
  success_criterion TEXT NULL, archived INT NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, last_used_at TEXT NULL,
  UNIQUE(teacher_id,class_id,subject_id,title));
CREATE TABLE learning_feedback(id INTEGER PRIMARY KEY AUTOINCREMENT, teacher_id INT NOT NULL, student_id INT NOT NULL, class_id INT NOT NULL, subject_id INT NOT NULL,
  lesson_id INT NULL, feedback_date TEXT NOT NULL, learning_goal_id INT NULL REFERENCES learning_goals(id) ON DELETE SET NULL, learning_goal_label VARCHAR(190) NOT NULL,
  success_criterion TEXT NULL, level TEXT NULL, observed_text TEXT NULL, next_step TEXT NULL, comment TEXT NULL,
  author_role TEXT NOT NULL DEFAULT 'teacher', visible_to_student INT NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);
");
$pdo->exec("INSERT INTO users(id,username) VALUES (1,'lehrer'),(2,'kollegin')");
$pdo->exec("INSERT INTO school_period_sets(id,label) VALUES (1,'2026/27')");
$pdo->exec("INSERT INTO classes(id,name,school_period_set_id) VALUES (10,'3FSB',1)");
$pdo->exec("INSERT INTO subjects(id,code,name,is_schularbeit_subject) VALUES (20,'BWR','Betriebswirtschaft',0)");
foreach([[100,'Anna','Berger'],[101,'Ben','Huber']] as [$id,$f,$l]){
  $pdo->exec("INSERT INTO students(id,first_name,last_name,class_id) VALUES ($id,'$f','$l',10)");
  $pdo->exec("INSERT INTO class_enrollments(class_id,student_id,status) VALUES (10,$id,'active')");
}
$ins = $pdo->prepare("INSERT INTO participation_events(student_id,teacher_id,class_id,subject_id,event_date,reason_label,rating,impact_kind,reason_text,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)");
// Altbestand ohne explizite Kennzeichnung (DEFAULT greift): 4 Tage, gemischt
$dates=['2026-10-01','2026-10-08','2026-10-15','2026-10-22'];
foreach($dates as $i=>$d){
  $ins->execute([100,1,10,20,$d,'Übungsphase', $i%2?'positiv (+)':'stark positiv (++)', 'positive', 'gut', now_iso()]);
  $ins->execute([101,1,10,20,$d,'Übungsphase', 'unauffällig (~)', 'neutral', null, now_iso()]);
}

echo "Schritt 1: Notenvorschlag nur aus bewertungsrelevanten Einträgen\n";
$before = by_student(report_build_student_summaries($pdo,10,20,'2026-09-01','2027-06-30'));
check($before[100]['participation_count']===4, 'Altbestand zählt unverändert (4 Einträge Anna)');
check(assessment_relevance_normalize(null)==='graded' && assessment_relevance_normalize('xyz')==='graded', 'unbekannte/leere Werte gelten als bewertungsrelevant');

// Neue nicht bewertungsrelevante Einträge, darunter ein negativer
$ins2 = $pdo->prepare("INSERT INTO participation_events(student_id,teacher_id,class_id,subject_id,event_date,reason_label,rating,impact_kind,reason_text,assessment_relevance,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
$ins2->execute([100,1,10,20,'2026-10-29','Übungsphase','kritisch (-)','negative','braucht Hilfe','formative',now_iso()]);
$ins2->execute([100,1,10,20,'2026-11-05','Übungsphase','kritisch (-)','negative','privat','private',now_iso()]);
$ins2->execute([101,1,10,20,'2026-11-05','Übungsphase','kritisch (-)','negative','x','formative',now_iso()]);
$after = by_student(report_build_student_summaries($pdo,10,20,'2026-09-01','2027-06-30'));
foreach([100,101] as $sid){
  check($after[$sid]['participation_count']===$before[$sid]['participation_count'], "Anzahl unverändert für $sid");
  check($after[$sid]['negative_count']===$before[$sid]['negative_count'], "keine zusätzlichen negativen Einträge für $sid");
  check($after[$sid]['note_proposal']===$before[$sid]['note_proposal'], "MA-Vorschlag identisch für $sid");
  check($after[$sid]['data_basis']===$before[$sid]['data_basis'], "Datenbasis identisch für $sid");
}
// Gegenprobe: dieselben Einträge als bewertungsrelevant verändern den Vorschlag
$pdo->exec("UPDATE participation_events SET assessment_relevance='graded' WHERE assessment_relevance<>'graded'");
$graded = by_student(report_build_student_summaries($pdo,10,20,'2026-09-01','2027-06-30'));
check($graded[100]['participation_count']===6 && $graded[100]['negative_count']===2, 'Gegenprobe: als bewertungsrelevant gekennzeichnet zählen sie mit');
$pdo->exec("UPDATE participation_events SET assessment_relevance='formative' WHERE reason_text='braucht Hilfe' OR reason_text='x'");
$pdo->exec("UPDATE participation_events SET assessment_relevance='private' WHERE reason_text='privat'");

$stats = assessment_weight_settings_activity($pdo,1,10,20,['semester1_from'=>'2026-09-01','semester2_to'=>'2027-06-30']);
check((int)$stats['participation_count']===8, 'Gewichtungs-Aktivität zählt nur bewertungsrelevante Mitarbeit (8)');

echo "Schritt 2: Lernziele und Lernrückmeldungen\n";
$ids = learning_feedback_create($pdo,1,10,20,[100,101],'2026-11-10',null,['goal_title'=>'  Bezugskalkulation durchführen ','success_criterion'=>'Einstandspreis richtig','level'=>'partly','next_step'=>'Rabatt vor Skonto']);
check(count($ids)===2, 'Gruppen-Rückmeldung legt je Person einen Datensatz an');
$goals = learning_goals_recent($pdo,1,10,20);
check(count($goals)===1 && $goals[0]['title']==='Bezugskalkulation durchführen', 'Lernziel getrimmt und einmal angelegt');
check($goals[0]['success_criterion']==='Einstandspreis richtig', 'Erfolgskriterium wird als Vorschlag gemerkt');
learning_feedback_create($pdo,1,10,20,[100],'2026-11-12',null,['goal_title'=>'Belege kontieren','level'=>'mostly']);
sleep(1);
learning_feedback_create($pdo,1,10,20,[100],'2026-11-13',null,['goal_title'=>'Bezugskalkulation durchführen','level'=>'secure']);
$goals = learning_goals_recent($pdo,1,10,20);
check(count($goals)===2 && $goals[0]['title']==='Bezugskalkulation durchführen', 'zuletzt verwendetes Lernziel steht vorne, kein Duplikat');
check(learning_goals_recent($pdo,2,10,20)===[], 'Lernziele sind je Lehrkraft getrennt');
$row = $pdo->query("SELECT * FROM learning_feedback WHERE id=".(int)$ids[0])->fetch();
check($row['author_role']==='teacher' && (int)$row['visible_to_student']===0, 'Vorbereitung #8: Urheber Lehrkraft, nicht für Schüler:innen sichtbar');
foreach([['goal_title'=>''],['goal_title'=>'Ziel']] as $bad){
  try{ learning_feedback_create($pdo,1,10,20,[100],'2026-11-14',null,$bad); check(false,'ungültige Eingabe abgelehnt'); }
  catch(InvalidArgumentException $e){ check(true,'ungültige Eingabe abgelehnt: '.$e->getMessage()); }
}
check(learning_feedback_level_rank('not_yet')===1 && learning_feedback_level_rank('secure')===4 && learning_feedback_level_rank('')===0, 'Vorbereitung #10: Lernstand-Reihenfolge');
$recent = learning_feedback_recent_by_student($pdo,1,10,20,3,100000);
check(count($recent[100])===3 && $recent[100][0]['level']==='secure', 'letzte Rückmeldungen je Person, neueste zuerst');
check(learning_feedback_update($pdo,1,$ids[0],['goal_title'=>'Bezugskalkulation durchführen','level'=>'mostly','comment'=>'nachgeschärft']), 'eigene Rückmeldung bearbeiten');
check(!learning_feedback_update($pdo,2,$ids[0],['goal_title'=>'X','level'=>'mostly']), 'fremde Rückmeldung nicht bearbeitbar');
check(!learning_feedback_delete($pdo,2,$ids[1]) && learning_feedback_delete($pdo,1,$ids[1]), 'Löschen nur durch die eigene Lehrkraft');
learning_goal_archive($pdo,1,$goals[1]['id']);
check(count(learning_goals_recent($pdo,1,10,20))===1, 'archiviertes Lernziel verschwindet aus den Vorschlägen');
check((int)$pdo->query("SELECT COUNT(*) FROM learning_feedback WHERE learning_goal_label='Belege kontieren'")->fetchColumn()===1, 'Rückmeldungen zum archivierten Lernziel bleiben erhalten');

echo "Schritt 3: getrennte Auswertung\n";
$fr = learning_feedback_report_rows($pdo,10,20,'2026-09-01','2027-06-30');
$sources = array_count_values(array_column($fr,'source'));
check(($sources['feedback'] ?? 0)===3 && ($sources['participation'] ?? 0)===2, 'formativer Abschnitt: 3 Rückmeldungen + 2 als Lernrückmeldung gekennzeichnete Mitarbeitseinträge');
check(!in_array('privat', array_column($fr,'observed'), true), 'private Notizen erscheinen nie im formativen Abschnitt');
check($fr[0]['date']>=$fr[count($fr)-1]['date'], 'neueste zuerst');
$fr100 = learning_feedback_report_rows($pdo,10,20,'2026-09-01','2027-06-30',100);
check(count(array_unique(array_column($fr100,'student_id')))===1, 'Filter auf eine Person');
check(count(participation_private_note_rows($pdo,1,10,20))===1, 'private Notiz für die eigene Lehrkraft sichtbar');
check(count(participation_private_note_rows($pdo,2,10,20))===0, 'private Notiz für andere Lehrkräfte unsichtbar');
check(str_contains(learning_feedback_row_summary($fr100[0]),'Lernstand: sicher erreicht'), 'Textfassung für das PDF');
$html = assessment_relevance_control('formative','t');
check(substr_count($html,'type="radio"')===3 && str_contains($html,'value="formative" data-effect') && preg_match('/value="formative"[^>]*checked/',$html)===1, 'Auswahl-Steuerelement rendert drei Optionen mit aktueller Auswahl');
$tabs = entry_mode_tabs('feedback','',10,20,5);
check(str_contains($tabs,'learning_feedback.php?class_id=10&amp;subject_id=20&amp;lesson_id=5') && str_contains($tabs,'aria-current="page"'), 'Umschalter nimmt Klasse/Fach/Stunde mit');

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
