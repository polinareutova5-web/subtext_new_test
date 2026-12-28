-- Subtext achievement medals
-- Run once on the existing MySQL database after the application files are uploaded.
CREATE TABLE IF NOT EXISTS student_badges (
  student_id CHAR(36) NOT NULL,
  badge_key VARCHAR(64) NOT NULL,
  title VARCHAR(120) NOT NULL,
  icon VARCHAR(16) NOT NULL DEFAULT '🏅',
  awarded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  awarded_by CHAR(36) NULL,
  PRIMARY KEY (student_id, badge_key),
  CONSTRAINT fk_student_badges_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE,
  CONSTRAINT fk_student_badges_teacher FOREIGN KEY (awarded_by) REFERENCES auth_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
