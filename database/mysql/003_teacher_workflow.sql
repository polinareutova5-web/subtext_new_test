-- Subtext teacher workflow: approved homework is attached to a lesson and rewarded once.
ALTER TABLE homework_submissions
  ADD COLUMN accepted_lesson_id CHAR(36) NULL AFTER status,
  ADD COLUMN coins_awarded INT NOT NULL DEFAULT 0 AFTER accepted_lesson_id,
  ADD KEY idx_homework_accepted_lesson (accepted_lesson_id),
  ADD CONSTRAINT fk_homework_accepted_lesson
    FOREIGN KEY (accepted_lesson_id) REFERENCES lessons(id) ON DELETE SET NULL;
