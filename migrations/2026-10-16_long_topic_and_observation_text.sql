-- Stundenthema (lesson_sessions.topic, teacher/lesson.php) and "Kurze
-- Beobachtung / Anlass" (participation_events.reason_text,
-- teacher/participation_new.php, teacher/participation_edit.php) were
-- VARCHAR(255). Both regularly hold several sentences, e.g. "BW: Thema
-- Gesellschafterversammlung beendet. Reflexion des Rollenspiels. Ausblick
-- auf die kommende Woche. Hausübung ...", so they are widened to TEXT.
-- Widening only - no existing data changes, and neither column is indexed.
-- The application applies this itself (see _ensure_schema() in
-- lib/db.php); this file documents the equivalent statements for a
-- manual/production run.

ALTER TABLE lesson_sessions MODIFY COLUMN topic TEXT NULL;
ALTER TABLE participation_events MODIFY COLUMN reason_text TEXT NULL;
