<?php
if(PHP_VERSION_ID < 80000){
  if(!headers_sent()) http_response_code(500);
  echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>PHP-Version nicht unterstützt</title></head><body>';
  echo '<p>COOL-Grades benötigt PHP 8.0 oder neuer. Auf diesem Server läuft PHP '.htmlspecialchars(PHP_VERSION, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'.</p>';
  echo '</body></html>';
  exit;
}
require_once __DIR__.'/logger.php';

function cfg(): array {
  static $cfg=null;
  if ($cfg!==null) return $cfg;
  $file=__DIR__.'/../config.php';
  if (!file_exists($file)) die('Missing config.php (copy config.example.php to config.php).');
  $loaded=require_once $file;
  if(is_array($loaded)){
    $cfg=$loaded;
    // Fällt auf Europe/Vienna zurück, wenn config.php (z. B. bei älteren,
    // vor Version 1.79 angelegten Installationen) keinen eigenen
    // "timezone"-Eintrag hat. Ohne diesen Fallback übernimmt PHP das
    // Zeitzonen-Default aus php.ini - das kann sich zwischen der Web-SAPI
    // (Apache/PHP-FPM) und der CLI-SAPI (z. B. für den WebUntis-Cron-Import)
    // unterscheiden und dadurch gespeicherte Zeitstempel wie "zuletzt
    // importiert am" je nach Aufrufweg um Stunden verschoben anzeigen.
    $timezone = trim((string)($cfg['timezone'] ?? ''));
    if($timezone === ''){ $timezone = 'Europe/Vienna'; }
    try{
      new DateTimeZone($timezone);
      date_default_timezone_set($timezone);
    }catch(Throwable $e){
      // Ungültige Zeitzone in config.php: PHP-Server-Default beibehalten.
    }
    return $cfg;
  }
  if(defined('DB_DSN')){
    $cfg=[
      'db'=>[
        'dsn'=>(string)DB_DSN,
        'user'=>defined('DB_USER') ? (string)DB_USER : '',
        'pass'=>defined('DB_PASS') ? (string)DB_PASS : '',
        'charset'=>'utf8mb4',
      ],
      'base_path'=>'',
      'session_name'=>'coolgrades_sid',
    ];
    $timezone = defined('APP_TIMEZONE') ? trim((string)APP_TIMEZONE) : '';
    if($timezone === ''){ $timezone = 'Europe/Vienna'; }
    try{
      new DateTimeZone($timezone);
      date_default_timezone_set($timezone);
    }catch(Throwable $e){
      // Ungültige Zeitzone: PHP-Server-Default beibehalten.
    }
    return $cfg;
  }
  die('Invalid config.php (expected returned array or DB_* constants).');
}

function _ensure_schema(PDO $pdo): void {
  static $done=false;
  if($done) return;
  $done=true;

  // Global app settings (key/value)
  try{
    $st=$pdo->query("SHOW TABLES LIKE 'app_settings'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE app_settings (
        `key` VARCHAR(64) NOT NULL PRIMARY KEY,
        `value` LONGTEXT NOT NULL,
        updated_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
    $st=$pdo->query("SHOW COLUMNS FROM app_settings LIKE 'value'");
    $col=$st->fetch();
    if($col && stripos((string)($col['Type'] ?? ''), 'longtext') === false){
      $pdo->exec("ALTER TABLE app_settings MODIFY COLUMN `value` LONGTEXT NOT NULL");
    }
    // Default: 30 minutes inactivity timeout
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('session_timeout_minutes','30',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('brand_primary_color','#2F6F3A',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('event_retention_days','30',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('legal_imprint_html','<p>Das Impressum wurde noch nicht hinterlegt.</p>',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('legal_privacy_html','<p>Die Datenschutzbestimmung wurde noch nicht hinterlegt.</p>',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('login_rate_limit_max_attempts','5',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('login_rate_limit_delay_seconds','2',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('login_rate_limit_lockout_minutes','15',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('password_min_length','12',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('password_require_upper','1',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('password_require_lower','1',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('password_require_digit','1',NOW(),NOW())");
    $pdo->exec("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('password_require_special','1',NOW(),NOW())");
    $year=(int)date('Y');
    $month=(int)date('n');
    $startYear=($month >= 9) ? $year : ($year - 1);
    $defaultPeriods=[
      'semester1'=>[
        'from'=>sprintf('%04d-09-01', $startYear),
        'to'=>sprintf('%04d-01-31', $startYear + 1),
      ],
      'semester2'=>[
        'from'=>sprintf('%04d-02-01', $startYear + 1),
        'to'=>sprintf('%04d-08-31', $startYear + 1),
      ],
    ];
    $st=$pdo->prepare("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES(?,?,NOW(),NOW())");
    $st->execute(['semester1_from',$defaultPeriods['semester1']['from']]);
    $st->execute(['semester1_to',$defaultPeriods['semester1']['to']]);
    $st->execute(['semester2_from',$defaultPeriods['semester2']['from']]);
    $st->execute(['semester2_to',$defaultPeriods['semester2']['to']]);
  }catch(Exception $e){ /* ignore */ }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
      id INT AUTO_INCREMENT PRIMARY KEY,
      username VARCHAR(128) NOT NULL,
      ip_hash CHAR(64) NOT NULL,
      success TINYINT(1) NOT NULL DEFAULT 0,
      attempted_at DATETIME NOT NULL,
      INDEX idx_login_attempt_lookup (username, ip_hash, success, attempted_at),
      INDEX idx_login_attempt_cleanup (attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
  }catch(Exception $e){ /* ignore */ }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_period_sets (
      id INT AUTO_INCREMENT PRIMARY KEY,
      school_id INT NULL,
      label VARCHAR(32) NOT NULL,
      semester1_from DATE NOT NULL,
      semester1_to DATE NOT NULL,
      semester2_from DATE NOT NULL,
      semester2_to DATE NOT NULL,
      archived TINYINT(1) NOT NULL DEFAULT 0,
      is_current TINYINT(1) NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      INDEX idx_school_period_archived_dates (archived, semester1_from, semester2_to),
      INDEX idx_school_period_school (school_id, archived, semester1_from)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $st=$pdo->query("SHOW COLUMNS FROM school_period_sets LIKE 'is_current'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE school_period_sets ADD COLUMN is_current TINYINT(1) NOT NULL DEFAULT 0 AFTER archived");
    }
    $st=$pdo->query("SHOW COLUMNS FROM school_period_sets LIKE 'school_id'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE school_period_sets ADD COLUMN school_id INT NULL AFTER id");
      $pdo->exec("ALTER TABLE school_period_sets ADD INDEX idx_school_period_school (school_id, archived, semester1_from)");
    }

    $periodCount = (int)$pdo->query("SELECT COUNT(*) FROM school_period_sets")->fetchColumn();
    if($periodCount === 0){
      $defaults = $defaultPeriods ?? [
        'semester1'=>['from'=>date('Y').'-09-01','to'=>(date('Y') + 1).'-01-31'],
        'semester2'=>['from'=>(date('Y') + 1).'-02-01','to'=>(date('Y') + 1).'-08-31'],
      ];
      $fetchSetting = $pdo->prepare("SELECT value FROM app_settings WHERE `key`=? LIMIT 1");
      $fetchSetting->execute(['semester1_from']);
      $semester1From = (string)($fetchSetting->fetchColumn() ?: $defaults['semester1']['from']);
      $fetchSetting->execute(['semester1_to']);
      $semester1To = (string)($fetchSetting->fetchColumn() ?: $defaults['semester1']['to']);
      $fetchSetting->execute(['semester2_from']);
      $semester2From = (string)($fetchSetting->fetchColumn() ?: $defaults['semester2']['from']);
      $fetchSetting->execute(['semester2_to']);
      $semester2To = (string)($fetchSetting->fetchColumn() ?: $defaults['semester2']['to']);
      $startYear = (int)substr($semester1From, 0, 4);
      $endYear = (int)substr($semester2To, 0, 4);
      $label = ($startYear > 0 && $endYear === ($startYear + 1))
        ? sprintf('%04d/%02d', $startYear, $endYear % 100)
        : (string)$startYear;
      $st = $pdo->prepare("INSERT INTO school_period_sets(label,semester1_from,semester1_to,semester2_from,semester2_to,archived,created_at,updated_at)
                           VALUES(?,?,?,?,?,0,NOW(),NOW())");
      $st->execute([$label,$semester1From,$semester1To,$semester2From,$semester2To]);
    }
    // Globales Schuljahr und schulbezogene Schuljahre haben jeweils einen eigenen „aktuell“-Status.
    $globalCurrent=(int)$pdo->query("SELECT COUNT(*) FROM school_period_sets WHERE is_current=1 AND school_id IS NULL")->fetchColumn();
    if($globalCurrent===0){
      $pdo->exec("UPDATE school_period_sets SET is_current=1 WHERE id=(SELECT id FROM (SELECT id FROM school_period_sets WHERE archived=0 AND school_id IS NULL ORDER BY semester1_from DESC, id DESC LIMIT 1) x)");
    } elseif($globalCurrent>1){
      $pdo->exec("UPDATE school_period_sets SET is_current=0 WHERE school_id IS NULL AND id NOT IN (SELECT id FROM (SELECT id FROM school_period_sets WHERE is_current=1 AND school_id IS NULL ORDER BY semester1_from DESC, id DESC LIMIT 1) x)");
    }
    foreach($pdo->query("SELECT DISTINCT school_id FROM school_period_sets WHERE school_id IS NOT NULL") as $schoolRow){
      $schoolId=(int)$schoolRow['school_id'];
      $count=(int)$pdo->query("SELECT COUNT(*) FROM school_period_sets WHERE is_current=1 AND school_id=".$schoolId)->fetchColumn();
      if($count>1){
        $pdo->exec("UPDATE school_period_sets SET is_current=0 WHERE school_id=".$schoolId." AND id NOT IN (SELECT id FROM (SELECT id FROM school_period_sets WHERE is_current=1 AND school_id=".$schoolId." ORDER BY semester1_from DESC, id DESC LIMIT 1) x)");
      }
    }
  }catch(Exception $e){ /* ignore */ }

  // Lightweight, idempotent schema tweaks (keeps updates resilient)
  try{
    $st=$pdo->query("SHOW COLUMNS FROM teacher_assignments LIKE 'status'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE teacher_assignments ADD COLUMN status ENUM('active','ended') NOT NULL DEFAULT 'active' AFTER subject_id");
    }
    $st=$pdo->query("SHOW COLUMNS FROM teacher_assignments LIKE 'ended_at'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE teacher_assignments ADD COLUMN ended_at DATETIME NULL AFTER status");
    }
    $st=$pdo->query("SHOW COLUMNS FROM teacher_assignments LIKE 'ended_by'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE teacher_assignments ADD COLUMN ended_by INT NULL AFTER ended_at");
    }
    $st=$pdo->query("SHOW COLUMNS FROM teacher_assignments LIKE 'end_note'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE teacher_assignments ADD COLUMN end_note TEXT NULL AFTER ended_by");
    }
    $st=$pdo->query("SHOW INDEX FROM teacher_assignments WHERE Key_name='idx_teacher_assignment_status'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE teacher_assignments ADD INDEX idx_teacher_assignment_status (teacher_id,status,class_id,subject_id)");
    }
    $st=$pdo->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='teacher_assignments' AND CONSTRAINT_NAME='fk_teacher_assignments_ended_by' LIMIT 1");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE teacher_assignments ADD CONSTRAINT fk_teacher_assignments_ended_by FOREIGN KEY (ended_by) REFERENCES users(id) ON DELETE SET NULL");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM criteria LIKE 'archived'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE criteria ADD COLUMN archived TINYINT(1) NOT NULL DEFAULT 0 AFTER active");
    }
  }catch(Exception $e){ /* ignore (no privileges / already exists / etc.) */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM participation_options LIKE 'archived'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE participation_options ADD COLUMN archived TINYINT(1) NOT NULL DEFAULT 0 AFTER active");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW INDEX FROM lesson_sessions WHERE Key_name='uniq_lesson_slot'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE lesson_sessions ADD UNIQUE KEY uniq_lesson_slot (class_id, subject_id, lesson_date, lesson_unit)");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // WebUntis iCal import (issue #2): lessons are matched/deduplicated by
    // real clock time instead of a UE number, since the feed has no period
    // field. start_time/end_time stay NULL for ordinary manually-entered
    // lessons, so this never collides with the existing uniq_lesson_slot key.
    $st=$pdo->query("SHOW COLUMNS FROM lesson_sessions LIKE 'start_time'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE lesson_sessions ADD COLUMN start_time TIME NULL AFTER lesson_unit");
    }
    $st=$pdo->query("SHOW COLUMNS FROM lesson_sessions LIKE 'end_time'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE lesson_sessions ADD COLUMN end_time TIME NULL AFTER start_time");
    }
    $st=$pdo->query("SHOW COLUMNS FROM lesson_sessions LIKE 'room'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE lesson_sessions ADD COLUMN room VARCHAR(64) NULL AFTER end_time");
    }
    $st=$pdo->query("SHOW COLUMNS FROM lesson_sessions LIKE 'source'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE lesson_sessions ADD COLUMN source VARCHAR(16) NOT NULL DEFAULT 'manual' AFTER room");
    }
    $st=$pdo->query("SHOW COLUMNS FROM lesson_sessions LIKE 'external_uid'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE lesson_sessions ADD COLUMN external_uid VARCHAR(128) NULL AFTER source");
    }
    // Set only when a WebUntis event names exactly one of a class's a/b
    // subgroups (e.g. "3FSBa" alone) rather than both together – lets the
    // participation form auto-apply the matching teacher_student_groups
    // group ("a"/"b") instead of showing the whole class.
    $st=$pdo->query("SHOW COLUMNS FROM lesson_sessions LIKE 'webuntis_subgroup'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE lesson_sessions ADD COLUMN webuntis_subgroup CHAR(1) NULL AFTER external_uid");
    }
    $st=$pdo->query("SHOW INDEX FROM lesson_sessions WHERE Key_name='uniq_lesson_time_slot'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE lesson_sessions ADD UNIQUE KEY uniq_lesson_time_slot (class_id, subject_id, lesson_date, start_time)");
    }
    $st=$pdo->query("SHOW INDEX FROM lesson_sessions WHERE Key_name='idx_lesson_sessions_source'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE lesson_sessions ADD INDEX idx_lesson_sessions_source (teacher_id, source, lesson_date)");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // Per-teacher decision for a WebUntis SUMMARY code that doesn't match
    // any subjects.code exactly: either alias it onto an existing subject,
    // or mark it as not a real teaching lesson (e.g. "SPRE" = Sprechstunde).
    $st=$pdo->query("SHOW TABLES LIKE 'webuntis_subject_mappings'");
    if(!$st->fetch()){
      $pdo->exec("CREATE TABLE webuntis_subject_mappings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        teacher_id INT NOT NULL,
        webuntis_code VARCHAR(32) NOT NULL,
        action VARCHAR(16) NOT NULL,
        subject_id INT NULL,
        note VARCHAR(255) NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uniq_webuntis_subject_mapping (teacher_id, webuntis_code),
        FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // Raw WebUntis events that did not become a lesson_sessions row because
    // their subject code was unrecognized ('unmapped_subject') or was
    // explicitly marked as not a real lesson ('ignored') – the data behind
    // the review/correction page, and (for 'ignored') future timetable
    // display, since these events are otherwise nowhere else in the DB.
    $st=$pdo->query("SHOW TABLES LIKE 'webuntis_unmapped_events'");
    if(!$st->fetch()){
      $pdo->exec("CREATE TABLE webuntis_unmapped_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        teacher_id INT NOT NULL,
        external_uid VARCHAR(128) NULL,
        webuntis_code VARCHAR(32) NOT NULL,
        webuntis_description VARCHAR(255) NULL,
        lesson_date DATE NOT NULL,
        start_time TIME NULL,
        end_time TIME NULL,
        room VARCHAR(64) NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'unmapped_subject',
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uniq_webuntis_unmapped_event (teacher_id, external_uid),
        INDEX idx_webuntis_unmapped_lookup (teacher_id, status, webuntis_code),
        FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'criteria_suggestions'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE criteria_suggestions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        school_type ENUM('FSB','HLS','BOTH') NOT NULL DEFAULT 'BOTH',
        subject_code VARCHAR(8) NOT NULL,
        category VARCHAR(64) NOT NULL,
        label VARCHAR(200) NOT NULL,
        description VARCHAR(255) NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        archived TINYINT(1) NOT NULL DEFAULT 0,
        sort INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NULL,
        INDEX idx_subject (subject_code),
        INDEX idx_active (active, archived),
        UNIQUE KEY uniq_suggestion (school_type, subject_code, category, label)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM exams LIKE 'exam_type'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE exams ADD COLUMN exam_type VARCHAR(16) NOT NULL DEFAULT 'SA' AFTER teacher_id");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM exam_grades LIKE 'tendency'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE exam_grades ADD COLUMN tendency VARCHAR(120) NULL AFTER grade");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM exam_grades LIKE 'remark'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE exam_grades ADD COLUMN remark TEXT NULL AFTER tendency");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM exams LIKE 'weight_multiplier'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE exams ADD COLUMN weight_multiplier DECIMAL(3,1) NOT NULL DEFAULT 1.0 AFTER exam_type");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'oral_assessments'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE oral_assessments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        class_id INT NOT NULL,
        subject_id INT NOT NULL,
        teacher_id INT NOT NULL,
        student_id INT NOT NULL,
        assessment_type VARCHAR(24) NOT NULL DEFAULT 'ORAL_EXAM',
        assessment_date DATE NOT NULL,
        impact_option_id INT NULL,
        impact_label VARCHAR(128) NULL,
        impact_kind VARCHAR(16) NULL,
        topic_area VARCHAR(255) NULL,
        questions TEXT NULL,
        category VARCHAR(120) NULL,
        title VARCHAR(255) NULL,
        created_at DATETIME NOT NULL,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
        FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        FOREIGN KEY (impact_option_id) REFERENCES participation_options(id) ON DELETE SET NULL,
        INDEX idx_oral_teacher_date (teacher_id, assessment_date),
        INDEX idx_oral_class_subject_date (class_id, subject_id, assessment_date)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM oral_assessments LIKE 'weight_multiplier'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE oral_assessments ADD COLUMN weight_multiplier DECIMAL(3,1) NOT NULL DEFAULT 1.0 AFTER impact_kind");
    }
  }catch(Exception $e){ /* ignore */ }

  // User preferences (UI mode, theme, participation quick-pick)
  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_quick_entry_ui'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_quick_entry_ui VARCHAR(16) NULL AFTER must_change_password");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_theme'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_theme VARCHAR(16) NULL AFTER pref_quick_entry_ui");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_participation_quick_pick_enabled'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_participation_quick_pick_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER pref_theme");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_participation_quick_pick_limit'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_participation_quick_pick_limit INT NOT NULL DEFAULT 10 AFTER pref_participation_quick_pick_enabled");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_legal_hints_enabled'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_legal_hints_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER pref_participation_quick_pick_limit");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_compact_forms_enabled'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_compact_forms_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER pref_legal_hints_enabled");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_visual_contrast'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_visual_contrast VARCHAR(16) NOT NULL DEFAULT 'normal' AFTER pref_compact_forms_enabled");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_simple_participation_entry'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_simple_participation_entry TINYINT(1) NOT NULL DEFAULT 0 AFTER pref_visual_contrast");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_nav_style'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_nav_style VARCHAR(16) NOT NULL DEFAULT 'text' AFTER pref_simple_participation_entry");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_participation_tile_order'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_participation_tile_order TEXT NULL AFTER pref_nav_style");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // WebUntis iCal import (issue #2): the link itself is stored encrypted
    // (security_encrypt_secret()) – see lib/webuntis_ical.php.
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'webuntis_ical_url_enc'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN webuntis_ical_url_enc TEXT NULL AFTER pref_participation_tile_order");
    }
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'webuntis_ical_saved_at'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN webuntis_ical_saved_at DATETIME NULL AFTER webuntis_ical_url_enc");
    }
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'webuntis_ical_last_import_at'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN webuntis_ical_last_import_at DATETIME NULL AFTER webuntis_ical_saved_at");
    }
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'webuntis_ical_last_import_summary'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN webuntis_ical_last_import_summary TEXT NULL AFTER webuntis_ical_last_import_at");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM classes LIKE 'assessment_system'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE classes ADD COLUMN assessment_system ENUM('sost','nost','yearly') NOT NULL DEFAULT 'yearly' AFTER label");
    }
    $pdo->exec("UPDATE classes SET assessment_system='yearly' WHERE assessment_system IS NULL OR assessment_system=''");
  }catch(Exception $e){ /* ignore */ }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS schools (
      id INT AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(180) NOT NULL,
      address TEXT NULL,
      active TINYINT(1) NOT NULL DEFAULT 1,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      UNIQUE KEY uniq_school_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $pdo->exec("CREATE TABLE IF NOT EXISTS school_forms (
      id INT AUTO_INCREMENT PRIMARY KEY,
      school_id INT NOT NULL,
      code VARCHAR(32) NOT NULL,
      name VARCHAR(180) NOT NULL,
      active TINYINT(1) NOT NULL DEFAULT 1,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      UNIQUE KEY uniq_school_form_code (school_id, code),
      INDEX idx_school_form_active (active, code),
      FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $schoolCount=(int)$pdo->query("SELECT COUNT(*) FROM schools")->fetchColumn();
    if($schoolCount === 0){
      $pdo->exec("INSERT INTO schools(name,address,active,created_at,updated_at) VALUES('Standardschule','',1,NOW(),NOW())");
    }
    $defaultSchoolId=(int)$pdo->query("SELECT id FROM schools ORDER BY active DESC, id ASC LIMIT 1")->fetchColumn();
    if($defaultSchoolId > 0){
      $ins=$pdo->prepare("INSERT IGNORE INTO school_forms(school_id,code,name,active,created_at,updated_at) VALUES(?,?,?,?,NOW(),NOW())");
      $ins->execute([$defaultSchoolId,'HLS','Höhere Lehranstalt',1]);
      $ins->execute([$defaultSchoolId,'FSB','Fachschule',1]);
    }

    try{ $pdo->exec("ALTER TABLE classes MODIFY school_type VARCHAR(32) NOT NULL DEFAULT 'HLS'"); }catch(Exception $ignored){}
    $st=$pdo->query("SHOW COLUMNS FROM classes LIKE 'school_form_id'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE classes ADD COLUMN school_form_id INT NULL AFTER school_type");
      $pdo->exec("ALTER TABLE classes ADD INDEX idx_classes_school_form (school_form_id)");
      try{ $pdo->exec("ALTER TABLE classes ADD CONSTRAINT fk_classes_school_form FOREIGN KEY (school_form_id) REFERENCES school_forms(id) ON DELETE SET NULL"); }catch(Exception $ignored){}
    }
    $forms=$pdo->query("SELECT id, code FROM school_forms ORDER BY active DESC, id ASC")->fetchAll();
    foreach($forms as $form){
      $st=$pdo->prepare("UPDATE classes SET school_form_id=? WHERE (school_form_id IS NULL OR school_form_id=0) AND school_type=?");
      $st->execute([(int)$form['id'], (string)$form['code']]);
    }
    try{
      $st=$pdo->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='school_period_sets' AND CONSTRAINT_NAME='fk_school_period_sets_school' LIMIT 1");
      if(!$st->fetch()) $pdo->exec("ALTER TABLE school_period_sets ADD CONSTRAINT fk_school_period_sets_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE RESTRICT");
    }catch(Exception $ignored){}

    $pdo->exec("CREATE TABLE IF NOT EXISTS teacher_schools (
      teacher_id INT NOT NULL,
      school_id INT NOT NULL,
      PRIMARY KEY (teacher_id,school_id),
      INDEX idx_teacher_schools_school (school_id,teacher_id),
      FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    $pdo->exec("CREATE TABLE IF NOT EXISTS subject_school_forms (
      subject_id INT NOT NULL,
      school_form_id INT NOT NULL,
      PRIMARY KEY (subject_id,school_form_id),
      INDEX idx_subject_school_forms_form (school_form_id,subject_id),
      FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
      FOREIGN KEY (school_form_id) REFERENCES school_forms(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    $pdo->exec("CREATE TABLE IF NOT EXISTS criteria_suggestion_school_forms (
      suggestion_id INT NOT NULL,
      school_form_id INT NOT NULL,
      PRIMARY KEY (suggestion_id,school_form_id),
      INDEX idx_criteria_suggestion_school_form (school_form_id,suggestion_id),
      FOREIGN KEY (suggestion_id) REFERENCES criteria_suggestions(id) ON DELETE CASCADE,
      FOREIGN KEY (school_form_id) REFERENCES school_forms(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $teacherSeeded=(string)$pdo->query("SELECT value FROM app_settings WHERE `key`='teacher_schools_legacy_seeded' LIMIT 1")->fetchColumn();
    if($teacherSeeded!=='1'){
      $pdo->exec("INSERT IGNORE INTO teacher_schools(teacher_id,school_id)
                  SELECT DISTINCT ta.teacher_id,sf.school_id
                  FROM teacher_assignments ta
                  JOIN classes c ON c.id=ta.class_id
                  JOIN school_forms sf ON sf.id=c.school_form_id");
      if($defaultSchoolId>0){
        $st=$pdo->prepare("INSERT IGNORE INTO teacher_schools(teacher_id,school_id)
                           SELECT u.id,? FROM users u
                           LEFT JOIN teacher_schools ts ON ts.teacher_id=u.id
                           WHERE u.role='teacher' AND ts.teacher_id IS NULL");
        $st->execute([$defaultSchoolId]);
      }
      $st=$pdo->prepare("INSERT INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('teacher_schools_legacy_seeded','1',NOW(),NOW())
                         ON DUPLICATE KEY UPDATE `value`='1',updated_at=NOW()");
      $st->execute();
    }

    $subjectSeeded=(string)$pdo->query("SELECT value FROM app_settings WHERE `key`='subject_school_forms_legacy_seeded' LIMIT 1")->fetchColumn();
    if($subjectSeeded!=='1'){
      $pdo->exec("INSERT IGNORE INTO subject_school_forms(subject_id,school_form_id)
                  SELECT su.id,sf.id FROM subjects su CROSS JOIN school_forms sf");
      $st=$pdo->prepare("INSERT INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('subject_school_forms_legacy_seeded','1',NOW(),NOW())
                         ON DUPLICATE KEY UPDATE `value`='1',updated_at=NOW()");
      $st->execute();
    }

    $suggestionSeeded=(string)$pdo->query("SELECT value FROM app_settings WHERE `key`='criteria_suggestion_school_form_legacy_seeded' LIMIT 1")->fetchColumn();
    if($suggestionSeeded!=='1'){
      // Alte HLS-/FSB-Empfehlungen werden auf alle passenden konkreten Schulformen übertragen; BOTH bleibt global.
      $pdo->exec("INSERT IGNORE INTO criteria_suggestion_school_forms(suggestion_id,school_form_id)
                  SELECT cs.id,sf.id
                  FROM criteria_suggestions cs
                  JOIN school_forms sf ON sf.code=cs.school_type
                  WHERE cs.school_type IN ('HLS','FSB')");
      $st=$pdo->prepare("INSERT INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('criteria_suggestion_school_form_legacy_seeded','1',NOW(),NOW())
                         ON DUPLICATE KEY UPDATE `value`='1',updated_at=NOW()");
      $st->execute();
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM classes LIKE 'school_period_set_id'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE classes ADD COLUMN school_period_set_id INT NULL AFTER id");
      $pdo->exec("ALTER TABLE classes ADD INDEX idx_classes_school_period (school_period_set_id)");
    }
    $currentPeriod = (int)$pdo->query("SELECT id FROM school_period_sets WHERE is_current=1 LIMIT 1")->fetchColumn();
    if($currentPeriod <= 0){
      $currentPeriod = (int)$pdo->query("SELECT id FROM school_period_sets ORDER BY semester1_from DESC, id DESC LIMIT 1")->fetchColumn();
    }
    if($currentPeriod > 0){
      $st=$pdo->prepare("UPDATE classes SET school_period_set_id=? WHERE school_period_set_id IS NULL OR school_period_set_id=0");
      $st->execute([$currentPeriod]);
    }
    foreach(['predecessor_class_id INT NULL AFTER assessment_system','is_archived TINYINT(1) NOT NULL DEFAULT 0 AFTER predecessor_class_id','is_departed TINYINT(1) NOT NULL DEFAULT 0 AFTER is_archived'] as $ddl){
      $col = strtok($ddl, ' ');
      $st=$pdo->query("SHOW COLUMNS FROM classes LIKE ".$pdo->quote($col));
      if(!$st->fetch()){
        $pdo->exec("ALTER TABLE classes ADD COLUMN ".$ddl);
      }
    }
    $st=$pdo->query("SHOW INDEX FROM classes WHERE Key_name='name'");
    if($st->fetch()){
      try{ $pdo->exec("ALTER TABLE classes DROP INDEX name"); }catch(Exception $ignored){}
    }
    $st=$pdo->query("SHOW INDEX FROM classes WHERE Key_name='uniq_class_school_year_name'");
    if($st->fetch()){
      try{ $pdo->exec("ALTER TABLE classes DROP INDEX uniq_class_school_year_name"); }catch(Exception $ignored){}
    }
    $st=$pdo->query("SHOW INDEX FROM classes WHERE Key_name='uniq_class_school_year_form_name'");
    if(!$st->fetch()){
      try{ $pdo->exec("ALTER TABLE classes ADD UNIQUE KEY uniq_class_school_year_form_name (school_period_set_id,school_form_id,name)"); }catch(Exception $ignored){}
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'class_enrollments'");
    if(!$st->fetch()){
      $pdo->exec("CREATE TABLE class_enrollments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        class_id INT NOT NULL,
        school_period_set_id INT NOT NULL,
        status ENUM('active','repeated','transferred','left','archived') NOT NULL DEFAULT 'active',
        entry_date DATE NULL,
        exit_date DATE NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uniq_student_class_enrollment (student_id,class_id),
        INDEX idx_class_enrollment_class (class_id,status),
        INDEX idx_class_enrollment_student (student_id,school_period_set_id),
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
        FOREIGN KEY (school_period_set_id) REFERENCES school_period_sets(id) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
    $pdo->exec("INSERT IGNORE INTO class_enrollments(student_id,class_id,school_period_set_id,status,entry_date,created_at,updated_at)
                SELECT s.id,s.class_id,COALESCE(c.school_period_set_id,(SELECT id FROM school_period_sets WHERE is_current=1 LIMIT 1)),'active',NULL,NOW(),NOW()
                FROM students s
                JOIN classes c ON c.id=s.class_id
                WHERE s.class_id IS NOT NULL");
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'teacher_participation_presets'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE teacher_participation_presets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        teacher_id INT NOT NULL,
        class_id INT NULL,
        subject_id INT NOT NULL,
        name VARCHAR(120) NOT NULL,
        payload_json LONGTEXT NOT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE SET NULL,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
        UNIQUE KEY uniq_teacher_preset_subject (teacher_id, subject_id, name),
        INDEX idx_teacher_preset_subject_lookup (teacher_id, subject_id, updated_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM teacher_participation_presets LIKE 'class_id'");
    $col=$st->fetch();
    if($col && strtoupper((string)($col['Null'] ?? ''))!=='YES'){
      $pdo->exec("ALTER TABLE teacher_participation_presets MODIFY class_id INT NULL");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $pdo->exec("DELETE p1 FROM teacher_participation_presets p1
                JOIN teacher_participation_presets p2
                  ON p1.teacher_id=p2.teacher_id
                 AND p1.subject_id=p2.subject_id
                 AND p1.name=p2.name
                 AND (p1.updated_at<p2.updated_at OR (p1.updated_at=p2.updated_at AND p1.id<p2.id))");
  }catch(Exception $e){ /* ignore */ }

  try{
    $pdo->exec("UPDATE teacher_participation_presets SET class_id=NULL WHERE class_id IS NOT NULL");
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW INDEX FROM teacher_participation_presets WHERE Key_name='uniq_teacher_preset_subject'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE teacher_participation_presets ADD UNIQUE KEY uniq_teacher_preset_subject (teacher_id, subject_id, name)");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW INDEX FROM teacher_participation_presets WHERE Key_name='idx_teacher_preset_subject_lookup'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE teacher_participation_presets ADD INDEX idx_teacher_preset_subject_lookup (teacher_id, subject_id, updated_at)");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'teacher_student_groups'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE teacher_student_groups (
        id INT AUTO_INCREMENT PRIMARY KEY,
        teacher_id INT NOT NULL,
        class_id INT NOT NULL,
        subject_id INT NOT NULL,
        name VARCHAR(120) NOT NULL,
        note TEXT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
        UNIQUE KEY uniq_teacher_student_group_name (teacher_id,class_id,subject_id,name),
        INDEX idx_teacher_student_group_lookup (teacher_id,class_id,subject_id,updated_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'teacher_student_group_members'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE teacher_student_group_members (
        group_id INT NOT NULL,
        student_id INT NOT NULL,
        sort INT NOT NULL DEFAULT 0,
        PRIMARY KEY (group_id, student_id),
        FOREIGN KEY (group_id) REFERENCES teacher_student_groups(id) ON DELETE CASCADE,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        INDEX idx_teacher_student_group_member_student (student_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'teacher_seating_plans'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE teacher_seating_plans (
        id INT AUTO_INCREMENT PRIMARY KEY,
        teacher_id INT NOT NULL,
        class_id INT NOT NULL,
        subject_id INT NOT NULL,
        name VARCHAR(120) NOT NULL DEFAULT 'Standard',
        layout_type VARCHAR(16) NOT NULL DEFAULT 'grid',
        columns INT NOT NULL DEFAULT 4,
        grid_rows INT NOT NULL DEFAULT 4,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uniq_teacher_seating_plan_name (teacher_id,class_id,subject_id,name),
        FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } else {
      // Nachrüsten für Installationen, die schon mit dem allerersten Stand
      // (genau ein Sitzplan pro Klasse/Fach, ohne Name) gestartet haben:
      // mehrere benannte Sitzpläne pro Klasse/Fach erlauben.
      $st=$pdo->query("SHOW COLUMNS FROM teacher_seating_plans LIKE 'name'");
      if(!$st->fetch()){
        $pdo->exec("ALTER TABLE teacher_seating_plans ADD COLUMN name VARCHAR(120) NOT NULL DEFAULT 'Standard' AFTER subject_id");
      }
      $st=$pdo->query("SHOW INDEX FROM teacher_seating_plans WHERE Key_name='uniq_teacher_seating_plan'");
      if($st->fetch()){
        try{ $pdo->exec("ALTER TABLE teacher_seating_plans DROP INDEX uniq_teacher_seating_plan"); }catch(Exception $ignored){}
      }
      $st=$pdo->query("SHOW INDEX FROM teacher_seating_plans WHERE Key_name='uniq_teacher_seating_plan_name'");
      if(!$st->fetch()){
        try{ $pdo->exec("ALTER TABLE teacher_seating_plans ADD UNIQUE KEY uniq_teacher_seating_plan_name (teacher_id,class_id,subject_id,name)"); }catch(Exception $ignored){}
      }
    }
  }catch(Exception $e){
    if(function_exists('app_log')) app_log('error','_ensure_schema: could not create/upgrade teacher_seating_plans',['message'=>$e->getMessage()]);
  }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'teacher_seating_plan_seats'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE teacher_seating_plan_seats (
        id INT AUTO_INCREMENT PRIMARY KEY,
        plan_id INT NOT NULL,
        student_id INT NOT NULL,
        seat_col INT NOT NULL,
        seat_row INT NOT NULL,
        UNIQUE KEY uniq_seating_plan_seat_position (plan_id,seat_col,seat_row),
        UNIQUE KEY uniq_seating_plan_seat_student (plan_id,student_id),
        FOREIGN KEY (plan_id) REFERENCES teacher_seating_plans(id) ON DELETE CASCADE,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){
    if(function_exists('app_log')) app_log('error','_ensure_schema: could not create teacher_seating_plan_seats',['message'=>$e->getMessage()]);
  }

  try{
    // Sitzplan-Editor (1.81.6): freie Tischanordnung. layout_type 'free'
    // nutzt layout_json (Tische mit Typ/Position/Drehung); die Belegung
    // bleibt in teacher_seating_plan_seats (seat_col = Tisch-Nr.,
    // seat_row = Platz am Tisch). Siehe migrations/2026-10-07_seating_plan_editor.sql.
    $st=$pdo->query("SHOW COLUMNS FROM teacher_seating_plans LIKE 'layout_json'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE teacher_seating_plans ADD COLUMN layout_json MEDIUMTEXT NULL AFTER grid_rows");
    }
  }catch(Exception $e){
    if(function_exists('app_log')) app_log('error','_ensure_schema: could not add teacher_seating_plans.layout_json',['message'=>$e->getMessage()]);
  }

  try{
    // Persönliche Einstellung "Sitzplan": klassisches Raster oder Sitzplan-Editor
    // sowie die im Editor angebotenen Vorlagen (Komma-Liste, NULL = alle).
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_seating_design'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_seating_design VARCHAR(16) NOT NULL DEFAULT 'classic'");
    }
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_seating_templates'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_seating_templates TEXT NULL AFTER pref_seating_design");
    }
  }catch(Exception $e){
    if(function_exists('app_log')) app_log('error','_ensure_schema: could not add seating plan preferences',['message'=>$e->getMessage()]);
  }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS assessment_weight_settings (
      id INT AUTO_INCREMENT PRIMARY KEY,
      teacher_id INT NOT NULL,
      class_id INT NOT NULL,
      subject_id INT NOT NULL,
      school_period_set_id INT NOT NULL,
      assessment_model ENUM('sost','nost','yearly') NOT NULL,
      participation_weight DECIMAL(5,2) NULL,
      special_oral_weight DECIMAL(5,2) NULL,
      special_written_weight DECIMAL(5,2) NULL,
      first_semester_to_annual_weight DECIMAL(5,2) NULL,
      current_year_to_annual_weight DECIMAL(5,2) NULL,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      UNIQUE KEY uniq_assessment_weight_context (teacher_id,class_id,subject_id,school_period_set_id),
      INDEX idx_assessment_weight_teacher_year (teacher_id,school_period_set_id),
      FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
      FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
      FOREIGN KEY (school_period_set_id) REFERENCES school_period_sets(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'final_assessments'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE final_assessments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        class_id INT NOT NULL,
        subject_id INT NOT NULL,
        student_id INT NOT NULL,
        school_period_set_id INT NOT NULL,
        assessment_scope VARCHAR(16) NOT NULL,
        assessment_label VARCHAR(80) NOT NULL,
        school_year_label VARCHAR(32) NOT NULL,
        period_from DATE NOT NULL,
        period_to DATE NOT NULL,
        subject_is_schularbeit TINYINT(1) NULL,
        suggestion_value TINYINT NULL,
        suggestion_label VARCHAR(64) NULL,
        suggestion_explanation TEXT NULL,
        final_grade TINYINT NULL,
        deviation_flag TINYINT(1) NOT NULL DEFAULT 0,
        deviation_note TEXT NULL,
        teacher_comment TEXT NULL,
        data_basis_level VARCHAR(16) NOT NULL,
        data_basis_label VARCHAR(64) NOT NULL,
        data_basis_explanation VARCHAR(255) NULL,
        participation_count INT NOT NULL DEFAULT 0,
        documented_day_count INT NOT NULL DEFAULT 0,
        positive_count INT NOT NULL DEFAULT 0,
        neutral_count INT NOT NULL DEFAULT 0,
        negative_count INT NOT NULL DEFAULT 0,
        unrated_count INT NOT NULL DEFAULT 0,
        participation_quality_label VARCHAR(64) NULL,
        participation_quality_avg DECIMAL(5,2) NULL,
        top_criteria VARCHAR(255) NULL,
        comments_summary TEXT NULL,
        oral_count INT NOT NULL DEFAULT 0,
        oral_positive_count INT NOT NULL DEFAULT 0,
        oral_neutral_count INT NOT NULL DEFAULT 0,
        oral_negative_count INT NOT NULL DEFAULT 0,
        oral_summary_text VARCHAR(255) NULL,
        written_count INT NOT NULL DEFAULT 0,
        written_avg DECIMAL(5,2) NULL,
        written_summary_text VARCHAR(255) NULL,
        written_type_summary_json LONGTEXT NULL,
        semester_hint VARCHAR(255) NULL,
        year_trend_label VARCHAR(128) NULL,
        status ENUM('draft','final') NOT NULL DEFAULT 'draft',
        snapshot_json LONGTEXT NOT NULL,
        last_change_note TEXT NULL,
        created_by INT NOT NULL,
        updated_by INT NOT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        finalized_at DATETIME NULL,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        FOREIGN KEY (school_period_set_id) REFERENCES school_period_sets(id) ON DELETE CASCADE,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE CASCADE,
        UNIQUE KEY uniq_final_assessment_slot (class_id,subject_id,student_id,school_period_set_id,assessment_scope),
        INDEX idx_final_assessment_lookup (class_id,subject_id,school_period_set_id,assessment_scope,status),
        INDEX idx_final_assessment_student (student_id,school_period_set_id,assessment_scope)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW TABLES LIKE 'final_assessment_history'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("CREATE TABLE final_assessment_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        final_assessment_id INT NOT NULL,
        changed_by INT NOT NULL,
        change_type VARCHAR(24) NOT NULL,
        status_before VARCHAR(16) NULL,
        status_after VARCHAR(16) NOT NULL,
        final_grade_before TINYINT NULL,
        final_grade_after TINYINT NULL,
        change_note TEXT NULL,
        snapshot_json LONGTEXT NOT NULL,
        created_at DATETIME NOT NULL,
        FOREIGN KEY (final_assessment_id) REFERENCES final_assessments(id) ON DELETE CASCADE,
        FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE CASCADE,
        INDEX idx_final_assessment_history_lookup (final_assessment_id,created_at),
        INDEX idx_final_assessment_history_user (changed_by,created_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS events (
      id INT AUTO_INCREMENT PRIMARY KEY,
      type VARCHAR(64) NOT NULL,
      actor_user_id INT NULL,
      school_id INT NULL,
      created_at DATETIME NOT NULL,
      payload_json JSON NOT NULL,
      FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL,
      FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL,
      INDEX idx_events_school_created (school_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    $st=$pdo->query("SHOW COLUMNS FROM events LIKE 'school_id'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE events ADD COLUMN school_id INT NULL AFTER actor_user_id");
      $pdo->exec("ALTER TABLE events ADD INDEX idx_events_school_created (school_id,created_at)");
      try{ $pdo->exec("ALTER TABLE events ADD CONSTRAINT fk_events_school FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL"); }catch(Exception $ignored){}
    }
    $backfillDone=(string)$pdo->query("SELECT value FROM app_settings WHERE `key`='events_school_backfill_v1' LIMIT 1")->fetchColumn();
    if($backfillDone!=='1'){
      $rows=$pdo->query("SELECT id,payload_json FROM events WHERE school_id IS NULL")->fetchAll();
      $lookup=$pdo->prepare("SELECT sf.school_id FROM classes c JOIN school_forms sf ON sf.id=c.school_form_id WHERE c.id=? LIMIT 1");
      $update=$pdo->prepare("UPDATE events SET school_id=? WHERE id=?");
      foreach($rows as $row){
        $payload=json_decode((string)($row['payload_json'] ?? ''),true);
        if(!is_array($payload)) continue;
        $classId=0;
        foreach(['class_id','source_class_id','target_class_id'] as $field){ if((int)($payload[$field] ?? 0)>0){ $classId=(int)$payload[$field]; break; } }
        if($classId<=0) continue;
        $lookup->execute([$classId]);
        $schoolId=(int)($lookup->fetchColumn() ?: 0);
        if($schoolId>0) $update->execute([$schoolId,(int)$row['id']]);
      }
      $st=$pdo->prepare("INSERT INTO app_settings(`key`,`value`,updated_at,created_at) VALUES('events_school_backfill_v1','1',NOW(),NOW()) ON DUPLICATE KEY UPDATE `value`='1',updated_at=NOW()");
      $st->execute();
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $done = $pdo->prepare("SELECT 1 FROM app_settings WHERE `key`=? LIMIT 1");
    $done->execute(['migration_2026_06_16_yearly_semester2_to_year_done']);
    if(!$done->fetchColumn()){
      $pdo->exec("INSERT INTO events(type, actor_user_id, created_at, payload_json)
                  SELECT
                    'migration_yearly_semester2_to_year_conflict',
                    NULL,
                    NOW(),
                    JSON_OBJECT(
                      'message', 'Jahresmodell-Konflikt: 2. Semesterbeurteilung und Jahresbeurteilung existieren bereits. Keine automatische Änderung.',
                      'class_id', sem2.class_id,
                      'subject_id', sem2.subject_id,
                      'student_id', sem2.student_id,
                      'school_period_set_id', sem2.school_period_set_id,
                      'semester2_assessment_id', sem2.id,
                      'year_assessment_id', yearfa.id
                    )
                  FROM final_assessments sem2
                  JOIN classes c ON c.id=sem2.class_id AND c.assessment_system='yearly'
                  JOIN final_assessments yearfa
                    ON yearfa.class_id=sem2.class_id
                   AND yearfa.subject_id=sem2.subject_id
                   AND yearfa.student_id=sem2.student_id
                   AND yearfa.school_period_set_id=sem2.school_period_set_id
                   AND yearfa.assessment_scope='year'
                  WHERE sem2.assessment_scope='semester2'");

      $pdo->exec("INSERT INTO final_assessments(
                    class_id,subject_id,student_id,school_period_set_id,assessment_scope,assessment_label,school_year_label,
                    period_from,period_to,subject_is_schularbeit,suggestion_value,suggestion_label,suggestion_explanation,
                    final_grade,deviation_flag,deviation_note,teacher_comment,data_basis_level,data_basis_label,data_basis_explanation,
                    participation_count,documented_day_count,positive_count,neutral_count,negative_count,unrated_count,
                    participation_quality_label,participation_quality_avg,top_criteria,comments_summary,
                    oral_count,oral_positive_count,oral_neutral_count,oral_negative_count,oral_summary_text,
                    written_count,written_avg,written_summary_text,written_type_summary_json,semester_hint,year_trend_label,
                    status,snapshot_json,last_change_note,created_by,updated_by,created_at,updated_at,finalized_at
                  )
                  SELECT
                    sem2.class_id,sem2.subject_id,sem2.student_id,sem2.school_period_set_id,'year',
                    CONCAT('Jahresbeurteilung ', sem2.school_year_label),
                    sem2.school_year_label,
                    sp.semester1_from,sp.semester2_to,sem2.subject_is_schularbeit,sem2.suggestion_value,sem2.suggestion_label,sem2.suggestion_explanation,
                    sem2.final_grade,sem2.deviation_flag,sem2.deviation_note,sem2.teacher_comment,sem2.data_basis_level,sem2.data_basis_label,sem2.data_basis_explanation,
                    sem2.participation_count,sem2.documented_day_count,sem2.positive_count,sem2.neutral_count,sem2.negative_count,sem2.unrated_count,
                    sem2.participation_quality_label,sem2.participation_quality_avg,sem2.top_criteria,sem2.comments_summary,
                    sem2.oral_count,sem2.oral_positive_count,sem2.oral_neutral_count,sem2.oral_negative_count,sem2.oral_summary_text,
                    sem2.written_count,sem2.written_avg,sem2.written_summary_text,sem2.written_type_summary_json,sem2.semester_hint,sem2.year_trend_label,
                    sem2.status,sem2.snapshot_json,
                    CONCAT_WS('\n', NULLIF(sem2.last_change_note,''), 'Automatisch aus 2. Semesterbeurteilung in Jahresbeurteilung übertragen, da Klasse im Jahresmodell geführt wird.'),
                    sem2.created_by,sem2.updated_by,sem2.created_at,NOW(),sem2.finalized_at
                  FROM final_assessments sem2
                  JOIN classes c ON c.id=sem2.class_id AND c.assessment_system='yearly'
                  JOIN school_period_sets sp ON sp.id=sem2.school_period_set_id
                  WHERE sem2.assessment_scope='semester2'
                    AND NOT EXISTS (
                      SELECT 1 FROM final_assessments yearfa
                      WHERE yearfa.class_id=sem2.class_id
                        AND yearfa.subject_id=sem2.subject_id
                        AND yearfa.student_id=sem2.student_id
                        AND yearfa.school_period_set_id=sem2.school_period_set_id
                        AND yearfa.assessment_scope='year'
                    )");

      $st = $pdo->prepare("INSERT IGNORE INTO app_settings(`key`,`value`,updated_at,created_at) VALUES(?,?,NOW(),NOW())");
      $st->execute(['migration_2026_06_16_yearly_semester2_to_year_done', date('Y-m-d H:i:s')]);
    }
  }catch(Exception $e){
    app_log('error', 'yearly final assessment migration failed', ['error' => $e->getMessage()]);
  }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS participation_event_lbvo (
      event_id INT NOT NULL,
      tag CHAR(1) NOT NULL,
      source VARCHAR(16) NOT NULL,
      created_at DATETIME NOT NULL,
      PRIMARY KEY (event_id, tag, source),
      INDEX idx_lbvo_event_source (event_id, source),
      FOREIGN KEY (event_id) REFERENCES participation_events(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  }catch(Exception $e){ /* ignore */ }

  try{
    // Nicht per INSERT IGNORE: NULL in subject_id/teacher_id verhindert bei MySQL
    // eine zuverlässige Dubletten-Erkennung über den Unique-Key.
    $defaultObservationGroups = [
      ['Verstehen / Erfassen', 10],
      ['Anwenden / Transfer', 20],
      ['Argumentieren / Erklären', 30],
      ['Gestalten / Eigene Lösung', 35],
      ['Arbeitsweise / Genauigkeit', 40],
      ['Kooperation / Selbstständigkeit', 50],
    ];
    $findDefaultOption = $pdo->prepare("SELECT id FROM participation_options
                                        WHERE opt_type='observation_group'
                                          AND scope='global'
                                          AND subject_id IS NULL
                                          AND teacher_id IS NULL
                                          AND label=?
                                        ORDER BY id ASC
                                        LIMIT 1");
    $insertDefaultOption = $pdo->prepare("INSERT INTO participation_options
      (opt_type,scope,subject_id,teacher_id,label,active,sort,created_at)
      VALUES('observation_group','global',NULL,NULL,?,1,?,NOW())");
    $updateDefaultOption = $pdo->prepare("UPDATE participation_options
                                          SET active=1, archived=0, sort=?
                                          WHERE id=?");
    foreach($defaultObservationGroups as $row){
      [$label, $sort] = $row;
      $findDefaultOption->execute([$label]);
      $existingId = (int)$findDefaultOption->fetchColumn();
      if($existingId > 0){
        $updateDefaultOption->execute([(int)$sort, $existingId]);
      } else {
        $insertDefaultOption->execute([$label, (int)$sort]);
      }
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // Zwei-Achsen-Modell fuer den Beobachtungsbereich: Achse 1 = kognitiver
    // Fokus (Pflicht, genau einer waehlbar), Achse 2 = Arbeits-/Sozialform
    // (optional, hoechstens einer zusaetzlich). Rein additiv - bestehende
    // Zuordnungen in participation_event_options bleiben unveraendert, es wird
    // nur ein Metadatenfeld pro Option ergaenzt/nachgezogen.
    $st=$pdo->query("SHOW COLUMNS FROM participation_options LIKE 'observation_axis'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE participation_options ADD COLUMN observation_axis TINYINT NULL AFTER impact_kind");
    }
    $pdo->exec("UPDATE participation_options
                SET observation_axis=1
                WHERE opt_type='observation_group' AND observation_axis IS NULL
                  AND (label LIKE 'Verstehen%' OR label LIKE 'Anwenden%' OR label LIKE 'Argumentieren%' OR label LIKE 'Gestalten%')");
    $pdo->exec("UPDATE participation_options
                SET observation_axis=2
                WHERE opt_type='observation_group' AND observation_axis IS NULL
                  AND (label LIKE 'Arbeitsweise%' OR label LIKE 'Kooperation%')");
  }catch(Exception $e){ /* ignore */ }

  try{
    // Achse 2 (Arbeits-/Sozialform) wieder entfernt - abgeloest durch die
    // eigenstaendige "Kompetenz-Beobachtung" (siehe
    // migrations/2026-10-01_retire_observation_axis2.sql). Nur archivieren,
    // nicht loeschen: bestehende Zuordnungen in participation_event_options
    // bleiben unveraendert und werden im Bearbeitungsformular weiterhin ueber
    // den Legacy-Kompatibilitaetsmodus angezeigt.
    $pdo->exec("UPDATE participation_options
                SET archived=1
                WHERE opt_type='observation_group' AND observation_axis=2 AND IFNULL(archived,0)=0");
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM participation_events LIKE 'pedagogical_mode'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE participation_events ADD COLUMN pedagogical_mode VARCHAR(16) NULL AFTER note");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM participation_options LIKE 'pedagogical_hint_mode'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE participation_options ADD COLUMN pedagogical_hint_mode VARCHAR(16) NULL AFTER label");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM participation_options LIKE 'impact_kind'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE participation_options ADD COLUMN impact_kind VARCHAR(16) NULL AFTER pedagogical_hint_mode");
    }
    $pdo->exec("UPDATE participation_options
                SET impact_kind=CASE
                  WHEN LOWER(label) LIKE '%kaum nachweisbar%' OR LOWER(label) LIKE '%nicht nachweisbar%' OR LOWER(label) LIKE '%negativ%' OR LOWER(label) LIKE '%kritisch%' OR LOWER(label) LIKE '%unsicher%' OR LOWER(label) LIKE '%nicht genügend%' OR label REGEXP '(^|[^[:alnum:]])-+([^[:alnum:]]|$)' THEN 'negative'
                  WHEN LOWER(label) LIKE '%nur beobachtet%' OR LOWER(label) LIKE '%ohne wertung%' THEN 'unrated'
                  WHEN LOWER(label) LIKE '%positiv%' OR LOWER(label) LIKE '%sehr gut%' OR LOWER(label) LIKE '%sicher%' OR label REGEXP '\\\\+' THEN 'positive'
                  ELSE 'neutral'
                END
                WHERE opt_type='impact' AND (impact_kind IS NULL OR impact_kind='')");
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM participation_events LIKE 'impact_kind'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE participation_events ADD COLUMN impact_kind VARCHAR(16) NULL AFTER rating");
    }
    $pdo->exec("UPDATE participation_events
                SET impact_kind=CASE
                  WHEN LOWER(rating) LIKE '%kaum nachweisbar%' OR LOWER(rating) LIKE '%nicht nachweisbar%' OR LOWER(rating) LIKE '%negativ%' OR LOWER(rating) LIKE '%kritisch%' OR LOWER(rating) LIKE '%unsicher%' OR LOWER(rating) LIKE '%nicht genügend%' OR rating REGEXP '(^|[^[:alnum:]])-+([^[:alnum:]]|$)' THEN 'negative'
                  WHEN LOWER(rating) LIKE '%nur beobachtet%' OR LOWER(rating) LIKE '%ohne wertung%' THEN 'unrated'
                  WHEN LOWER(rating) LIKE '%positiv%' OR LOWER(rating) LIKE '%sehr gut%' OR LOWER(rating) LIKE '%sicher%' OR rating REGEXP '\\\\+' THEN 'positive'
                  ELSE 'neutral'
                END
                WHERE impact_kind IS NULL OR impact_kind=''");
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM oral_assessments LIKE 'impact_kind'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE oral_assessments ADD COLUMN impact_kind VARCHAR(16) NULL AFTER impact_label");
    }
    $pdo->exec("UPDATE oral_assessments
                SET impact_kind=CASE
                  WHEN LOWER(impact_label) LIKE '%kaum nachweisbar%' OR LOWER(impact_label) LIKE '%nicht nachweisbar%' OR LOWER(impact_label) LIKE '%negativ%' OR LOWER(impact_label) LIKE '%kritisch%' OR LOWER(impact_label) LIKE '%unsicher%' OR LOWER(impact_label) LIKE '%nicht genügend%' OR impact_label REGEXP '(^|[^[:alnum:]])-+([^[:alnum:]]|$)' THEN 'negative'
                  WHEN LOWER(impact_label) LIKE '%nur beobachtet%' OR LOWER(impact_label) LIKE '%ohne wertung%' THEN 'unrated'
                  WHEN LOWER(impact_label) LIKE '%positiv%' OR LOWER(impact_label) LIKE '%sehr gut%' OR LOWER(impact_label) LIKE '%sicher%' OR impact_label REGEXP '\\\\+' THEN 'positive'
                  ELSE 'neutral'
                END
                WHERE impact_kind IS NULL OR impact_kind=''");
  }catch(Exception $e){ /* ignore */ }

  try{
    $st=$pdo->query("SHOW COLUMNS FROM subjects LIKE 'is_schularbeit_subject'");
    $has=$st->fetch();
    if(!$has){
      $pdo->exec("ALTER TABLE subjects ADD COLUMN is_schularbeit_subject TINYINT(1) NULL AFTER name");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // Besondere mündliche Leistungsfeststellungen (§ 5/6 LBV) are, like
    // Schularbeiten/Tests, discrete graded assessments and must be beurteilt
    // with a real Note (1-5) rather than the Eindruck/Relevanz impression
    // scale used for ongoing Mitarbeit (§ 4 LBV never grades single
    // contributions). Existing impact_option_id/impact_label/impact_kind rows
    // stay untouched as historical data; entry masks stop writing to them and
    // use grade/tendency/remark (mirroring exam_grades) from here on.
    $st=$pdo->query("SHOW COLUMNS FROM oral_assessments LIKE 'grade'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE oral_assessments ADD COLUMN grade TINYINT NULL AFTER impact_kind");
    }
    $st=$pdo->query("SHOW COLUMNS FROM oral_assessments LIKE 'tendency'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE oral_assessments ADD COLUMN tendency VARCHAR(120) NULL AFTER grade");
    }
    $st=$pdo->query("SHOW COLUMNS FROM oral_assessments LIKE 'remark'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE oral_assessments ADD COLUMN remark TEXT NULL AFTER tendency");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // Snapshot storage for the recomputed grade-based oral area (see above),
    // mirroring written_avg/written_type_summary_json.
    $st=$pdo->query("SHOW COLUMNS FROM final_assessments LIKE 'oral_avg'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE final_assessments ADD COLUMN oral_avg DECIMAL(5,2) NULL AFTER oral_negative_count");
    }
    $st=$pdo->query("SHOW COLUMNS FROM final_assessments LIKE 'oral_type_summary_json'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE final_assessments ADD COLUMN oral_type_summary_json LONGTEXT NULL AFTER oral_summary_text");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // "Notiz (optional)" was a second free-text field alongside "Kurze
    // Beobachtung / Anlass" (reason_text) on Mitarbeit-Einträge. To simplify
    // entry, the two are consolidated into one field going forward: entry
    // masks stop offering Notiz entirely, so its content is merged into
    // reason_text once here for every existing row, and the note column is
    // then cleared (nothing is lost - it now lives in reason_text). Guarded
    // by an app_settings flag so this one-time merge never re-runs; a
    // participation_events row can therefore never end up with note content
    // again afterwards (entry masks no longer write to it).
    $st=$pdo->prepare("SELECT `value` FROM app_settings WHERE `key`=? LIMIT 1");
    $st->execute(['participation_note_merged_into_reason_text']);
    $alreadyMerged=(string)($st->fetchColumn() ?: '')==='1';
    if(!$alreadyMerged){
      $st=$pdo->query("SELECT id, reason_text, note FROM participation_events WHERE note IS NOT NULL AND TRIM(note) <> ''");
      $upd=$pdo->prepare("UPDATE participation_events SET reason_text=?, note=NULL WHERE id=?");
      foreach($st->fetchAll() as $row){
        $existing=trim((string)($row['reason_text'] ?? ''));
        $noteText=trim((string)($row['note'] ?? ''));
        if($noteText==='') continue;
        if($existing===''){
          $merged=$noteText;
        } elseif(stripos($existing,$noteText)!==false){
          // Already contains this text (e.g. a re-run before the flag was
          // set) - avoid duplicating it.
          $merged=$existing;
        } else {
          $merged=$existing.' · '.$noteText;
        }
        $upd->execute([$merged,(int)$row['id']]);
      }
      $now=date('Y-m-d H:i:s');
      $pdo->prepare("INSERT INTO app_settings(`key`,`value`,updated_at,created_at) VALUES(?,?,?,?)
                     ON DUPLICATE KEY UPDATE value=VALUES(value), updated_at=VALUES(updated_at)")
          ->execute(['participation_note_merged_into_reason_text','1',$now,$now]);
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // Stundenthema (lesson_sessions.topic) and "Kurze Beobachtung / Anlass"
    // (participation_events.reason_text) were VARCHAR(255). In practice both
    // hold several sentences (e.g. "Thema abgeschlossen. Reflexion des
    // Rollenspiels. Ausblick. Hausübung ..."), so 255 characters was too
    // tight - widened to TEXT. Neither column is part of an index, and the
    // change only widens, so existing rows stay untouched. Checked via the
    // current column type so it only ever runs once per install.
    foreach([['lesson_sessions','topic'],['participation_events','reason_text']] as [$tbl,$colName]){
      $st=$pdo->query("SHOW COLUMNS FROM `$tbl` LIKE '$colName'");
      $col=$st ? $st->fetch() : false;
      if($col && stripos((string)($col['Type'] ?? ''),'varchar')!==false){
        $pdo->exec("ALTER TABLE `$tbl` MODIFY COLUMN `$colName` TEXT NULL");
      }
    }
  }catch(Exception $e){
    if(function_exists('app_log')) app_log('error','_ensure_schema: could not widen topic/reason_text to TEXT',['message'=>$e->getMessage()]);
  }

  try{
    // A mündliche Übung (§ 6 LBV) is a closed, prepared performance (e.g. a
    // Referat) that teachers must justify with a short written Rückmeldung
    // documenting how the grade was reached - unlike a mündliche Prüfung,
    // which already documents itself via topic_area/questions. Entry masks
    // require this for ORAL_EXERCISE rows; it stays NULL for ORAL_EXAM rows.
    $st=$pdo->query("SHOW COLUMNS FROM oral_assessments LIKE 'feedback'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE oral_assessments ADD COLUMN feedback TEXT NULL AFTER title");
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // Admin-configurable clock time per UE (Unterrichtseinheit, 1..12), per
    // school (different schools can have different period-time grids), so
    // WebUntis imports (which only carry start_time/end_time) can be
    // auto-translated into a school's existing UE numbering. See
    // lib/lesson_unit_times.php. Left empty (no rows) until an admin fills
    // it in on admin/lesson_unit_times.php - lesson_unit stays untouched
    // until then, exactly like before this feature existed.
    $st=$pdo->query("SHOW TABLES LIKE 'lesson_unit_times'");
    if(!$st->fetch()){
      $pdo->exec("CREATE TABLE lesson_unit_times (
        id INT AUTO_INCREMENT PRIMARY KEY,
        school_id INT NOT NULL,
        unit TINYINT UNSIGNED NOT NULL,
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uniq_lesson_unit_time (school_id, unit),
        FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } else {
      // Pre-release shape (this feature was never shipped, so no real
      // deployment can have production data in it yet) - recreate with the
      // school-scoped shape. Only ever holds a handful of admin-entered
      // rows, trivially re-entered on admin/lesson_unit_times.php.
      $colSt=$pdo->query("SHOW COLUMNS FROM lesson_unit_times LIKE 'school_id'");
      if(!$colSt->fetch()){
        $pdo->exec("DROP TABLE lesson_unit_times");
        $pdo->exec("CREATE TABLE lesson_unit_times (
          id INT AUTO_INCREMENT PRIMARY KEY,
          school_id INT NOT NULL,
          unit TINYINT UNSIGNED NOT NULL,
          start_time TIME NOT NULL,
          end_time TIME NOT NULL,
          updated_at DATETIME NOT NULL,
          UNIQUE KEY uniq_lesson_unit_time (school_id, unit),
          FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
      }
    }
  }catch(Exception $e){ /* ignore */ }

  try{
    // Per-teacher default for teacher/lesson.php's sort dropdown. The best
    // default changes over the school year (date_asc early on, something
    // else later), so it's a saved preference rather than a fixed default.
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_lesson_sort_default'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_lesson_sort_default VARCHAR(16) NOT NULL DEFAULT 'date_asc' AFTER pref_participation_tile_order");
    }
  }catch(Exception $e){
    // Not fatal (the app falls back to a sensible default), but a failed
    // auto-migration here previously went completely unnoticed until a
    // later query referencing the missing column failed with a confusing
    // "Unknown column" error (2026-09 report on a demo install with a
    // restricted DB user lacking ALTER rights) - log it so it's at least
    // visible in app_log() from the moment it happens.
    app_log('error','_ensure_schema: could not add pref_lesson_sort_default',['message'=>$e->getMessage()]);
  }

  try{
    // How many days back a teacher can still pick up an existing lesson in
    // the "Stundenkontext" of teacher/participation_new.php - entries are
    // often made after the fact, so the dropdown must not silently drop
    // lessons that are already a bit old. See teacher/participation_new.php.
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'pref_lesson_lookback_days'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN pref_lesson_lookback_days SMALLINT UNSIGNED NOT NULL DEFAULT 14 AFTER pref_lesson_sort_default");
    }
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not add pref_lesson_lookback_days',['message'=>$e->getMessage()]);
  }

  try{
    // Per-teacher choice (account.php "WebUntis-Stundenplan"): whether the
    // WebUntis import may also be triggered automatically in the background
    // (see tools/webuntis_cron_import.php) instead of only via the "Jetzt
    // importieren" button. Defaults to off so existing/new teachers are
    // never auto-imported without having opted in.
    $st=$pdo->query("SHOW COLUMNS FROM users LIKE 'webuntis_auto_import_enabled'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE users ADD COLUMN webuntis_auto_import_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER webuntis_ical_last_import_summary");
    }
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not add webuntis_auto_import_enabled',['message'=>$e->getMessage()]);
  }

  try{
    // Kompetenz-Beobachtung: schlankes, von der Mitarbeitserfassung getrenntes
    // Schnellnotiz-Werkzeug fuer Methoden-/Sozial-/Selbst-Personalkompetenz
    // (siehe migrations/2026-10-01_competence_observations.sql). Feste,
    // global gepflegte Tag-Taxonomie - bewusst ohne die Lehrkraft-/Fach-
    // Override-Logik von participation_options, da hier keine individuelle
    // Anpassung pro Lehrkraft vorgesehen ist.
    $pdo->exec("CREATE TABLE IF NOT EXISTS competence_tags (
      id INT AUTO_INCREMENT PRIMARY KEY,
      category VARCHAR(16) NOT NULL,
      label VARCHAR(120) NOT NULL,
      sort INT NOT NULL DEFAULT 0,
      active TINYINT(1) NOT NULL DEFAULT 1,
      UNIQUE KEY uniq_competence_tag (category, label)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not create competence_tags',['message'=>$e->getMessage()]);
  }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS competence_observations (
      id INT AUTO_INCREMENT PRIMARY KEY,
      teacher_id INT NOT NULL,
      student_id INT NOT NULL,
      class_id INT NOT NULL,
      subject_id INT NOT NULL,
      observation_date DATE NOT NULL,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      UNIQUE KEY uniq_competence_observation (teacher_id, student_id, class_id, subject_id, observation_date),
      FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
      FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
      FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
      INDEX idx_competence_obs_lookup (class_id, subject_id, observation_date),
      INDEX idx_competence_obs_student (student_id, observation_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not create competence_observations',['message'=>$e->getMessage()]);
  }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS competence_observation_tags (
      observation_id INT NOT NULL,
      tag_id INT NOT NULL,
      PRIMARY KEY (observation_id, tag_id),
      FOREIGN KEY (observation_id) REFERENCES competence_observations(id) ON DELETE CASCADE,
      FOREIGN KEY (tag_id) REFERENCES competence_tags(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not create competence_observation_tags',['message'=>$e->getMessage()]);
  }

  try{
    // Seed idempotent je Zeile nachziehen (nicht nur bei leerer Tabelle),
    // damit auch ein Upgrade von einem Zwischenstand aus fehlende Tags
    // automatisch ergaenzt, ohne vom Administrator deaktivierte/umbenannte
    // Tags anzutasten.
    $competenceTagSeed=[
      ['methoden','Strukturiertes Vorgehen',10],
      ['methoden','Vorgehen/Ablauf erklärt',20],
      ['methoden','Eigenständige Zeitplanung',30],
      ['methoden','Informationen zielgerichtet beschafft',40],
      ['methoden','Lösungsweg nachvollziehbar dokumentiert',50],
      ['sozial','Mitschüler:in unterstützt',10],
      ['sozial','Verantwortung übernommen',20],
      ['sozial','Konstruktiv im Team mitgearbeitet',30],
      ['sozial','Auf andere eingegangen / zugehört',40],
      ['sozial','Konflikt sachlich gelöst',50],
      ['selbst','Erstmals vor der Klasse gesprochen',10],
      ['selbst','Eigeninitiative gezeigt',20],
      ['selbst','Mit Rückschlag konstruktiv umgegangen',30],
      ['selbst','Eigene Fehler erkannt und korrigiert',40],
      ['selbst','Über sich hinausgewachsen',50],
    ];
    $checkSt=$pdo->prepare("SELECT 1 FROM competence_tags WHERE category=? AND label=?");
    $insSt=$pdo->prepare("INSERT INTO competence_tags (category,label,sort,active) VALUES (?,?,?,1)");
    foreach($competenceTagSeed as [$cat,$label,$sort]){
      $checkSt->execute([$cat,$label]);
      if(!$checkSt->fetch()){
        $insSt->execute([$cat,$label,$sort]);
      }
    }
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not seed competence_tags',['message'=>$e->getMessage()]);
  }

  try{
    // Admin-Verwaltungsseite (admin/competence_tags.php): ein bereits in
    // competence_observation_tags verwendeter Tag darf nicht hart geloescht
    // werden (wuerde historische Beobachtungen per ON DELETE CASCADE
    // mitloeschen) - daher analog zu participation_options.archived ein
    // eigenes Archiv-Flag statt eines harten Deletes.
    $st=$pdo->query("SHOW COLUMNS FROM competence_tags LIKE 'archived'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE competence_tags ADD COLUMN archived TINYINT(1) NOT NULL DEFAULT 0 AFTER active");
    }
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not add competence_tags.archived',['message'=>$e->getMessage()]);
  }

  try{
    // Formative Lernrückmeldung (#4, migrations/2026-11-28_formative_feedback.sql):
    // Kennzeichnung der Bewertungsrelevanz je Mitarbeitseintrag. Bestehende
    // Einträge erhalten über den DEFAULT 'graded' (bewertungsrelevant), damit
    // sich bereits berechnete Notenvorschläge durch das Update nicht ändern.
    $st=$pdo->query("SHOW COLUMNS FROM participation_events LIKE 'assessment_relevance'");
    if(!$st->fetch()){
      $pdo->exec("ALTER TABLE participation_events ADD COLUMN assessment_relevance VARCHAR(16) NOT NULL DEFAULT 'graded' AFTER pedagogical_mode");
    }
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not add participation_events.assessment_relevance',['message'=>$e->getMessage()]);
  }

  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS learning_goals (
      id INT AUTO_INCREMENT PRIMARY KEY,
      teacher_id INT NOT NULL,
      class_id INT NOT NULL,
      subject_id INT NOT NULL,
      title VARCHAR(190) NOT NULL,
      success_criterion TEXT NULL,
      archived TINYINT(1) NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      last_used_at DATETIME NULL,
      UNIQUE KEY uniq_learning_goal (teacher_id, class_id, subject_id, title),
      FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
      FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
      INDEX idx_learning_goals_recent (teacher_id, class_id, subject_id, archived, last_used_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not create learning_goals',['message'=>$e->getMessage()]);
  }

  try{
    // author_role und visible_to_student sind für #8 (Selbst-/Peer-Feedback)
    // vorbereitet, haben aber noch keine Funktion: es gibt keinen Zugang für
    // Schüler:innen, daher immer 'teacher' bzw. 0.
    $pdo->exec("CREATE TABLE IF NOT EXISTS learning_feedback (
      id INT AUTO_INCREMENT PRIMARY KEY,
      teacher_id INT NOT NULL,
      student_id INT NOT NULL,
      class_id INT NOT NULL,
      subject_id INT NOT NULL,
      lesson_id INT NULL,
      feedback_date DATE NOT NULL,
      learning_goal_id INT NULL,
      learning_goal_label VARCHAR(190) NOT NULL,
      success_criterion TEXT NULL,
      level VARCHAR(16) NULL,
      observed_text TEXT NULL,
      next_step TEXT NULL,
      comment TEXT NULL,
      author_role VARCHAR(16) NOT NULL DEFAULT 'teacher',
      visible_to_student TINYINT(1) NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
      FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
      FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
      FOREIGN KEY (lesson_id) REFERENCES lesson_sessions(id) ON DELETE SET NULL,
      FOREIGN KEY (learning_goal_id) REFERENCES learning_goals(id) ON DELETE SET NULL,
      INDEX idx_learning_feedback_lookup (class_id, subject_id, feedback_date),
      INDEX idx_learning_feedback_student (student_id, feedback_date),
      INDEX idx_learning_feedback_goal (learning_goal_id, feedback_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
  }catch(Exception $e){
    app_log('error','_ensure_schema: could not create learning_feedback',['message'=>$e->getMessage()]);
  }

}

function db(): PDO {
  static $pdo=null;
  if ($pdo) return $pdo;
  $c=cfg()['db'];

  // DEV-ONLY local testing path: config.php may set db.driver = 'sqlite' to run
  // against a local SQLite file instead of MySQL/MariaDB (see docs/local-dev-sqlite.md).
  // Production installs never set this and are unaffected.
  if((string)($c['driver'] ?? 'mysql') === 'sqlite'){
    require_once __DIR__.'/db_sqlite_compat.php';
    $path=(string)($c['path'] ?? (__DIR__.'/../data/dev.sqlite'));
    $pdo=new SqliteCompatPdo("sqlite:$path", null, null, [
      PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    ]);
    _ensure_schema($pdo);
    return $pdo;
  }

  $dsn=(string)($c['dsn'] ?? '');
  if($dsn===''){
    $dsn="mysql:host={$c['host']};dbname={$c['name']};charset={$c['charset']}";
  }
  $pdo=new PDO($dsn,$c['user'],$c['pass'],[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,
  ]);

  _ensure_schema($pdo);
  return $pdo;
}
