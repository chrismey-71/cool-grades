-- Formative Lernrückmeldung (GitHub-Issue #4): Kennzeichnung der
-- Bewertungsrelevanz je Mitarbeitseintrag sowie eigener Erfassungsweg für
-- strukturierte Lernrückmeldungen. Rein additiv; die App ergänzt Spalten und
-- Tabellen beim ersten Aufruf auch selbst (lib/db.php, _ensure_schema()).
--
-- 1) participation_events.assessment_relevance
--    'graded'    = bewertungsrelevant (fließt in den MA-Vorschlag ein)
--    'formative' = nur Lernrückmeldung (zählt nicht, erscheint im Abschnitt
--                  "Formative Lernrückmeldungen")
--    'private'   = private Notiz (zählt nicht, nur für die eigene Lehrkraft
--                  in der Webansicht, nie im PDF/Druck)
--    Bestehende Einträge erhalten den Standardwert 'graded'. pedagogical_mode
--    wird bewusst NICHT rückwirkend umgedeutet, damit sich bereits berechnete
--    Notenvorschläge und Abschlussbeurteilungen nicht verändern.
ALTER TABLE participation_events
  ADD COLUMN assessment_relevance VARCHAR(16) NOT NULL DEFAULT 'graded' AFTER pedagogical_mode;

-- 2) learning_goals: wiederverwendbare Lernziele je Lehrkraft/Klasse/Fach.
--    Eigene Tabelle (statt Freitext je Rückmeldung), damit
--    - die Erfassung zuletzt verwendete Lernziele anbieten kann,
--    - #10 (Lernentwicklungsansicht) den Lernstand je Lernziel über die Zeit
--      verfolgen kann und
--    - #8 (Selbstfeedback) später an dieselben Lernziele anknüpfen kann.
--    success_criterion merkt sich das zuletzt verwendete Erfolgskriterium als
--    Vorschlag; maßgeblich bleibt der Wert in der einzelnen Rückmeldung.
CREATE TABLE IF NOT EXISTS learning_goals (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3) learning_feedback: eine strukturierte Lernrückmeldung.
--    learning_goal_label ist ein Snapshot (wie reason_label bei der Mitarbeit),
--    damit Umbenennen/Archivieren eines Lernziels alte Rückmeldungen nicht
--    verändert. level ist eine ordinale Stufe ohne Notencharakter:
--    'not_yet' | 'partly' | 'mostly' | 'secure' (oder NULL).
--    Vorbereitet für #8, aber noch ohne Funktion:
--    - author_role: wer die Rückmeldung verfasst hat ('teacher'; später ggf.
--      'self' für Selbsteinschätzung bzw. 'peer').
--    - visible_to_student: Freigabe für Schüler:innen (immer 0, solange es
--      keinen Schüler:innen-Zugang gibt).
CREATE TABLE IF NOT EXISTS learning_feedback (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
