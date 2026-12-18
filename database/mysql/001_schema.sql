-- Subtext MySQL schema v1
-- Source-of-truth model follows the existing Apps Script behavior:
-- student access and teaching content are course-based, not guessed teacher/student pairs.
-- Target: MySQL 8.0.16+ / InnoDB / utf8mb4. Fresh staging database only.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS teacher_profiles (
  id CHAR(36) PRIMARY KEY,
  display_name VARCHAR(190) NOT NULL,
  legacy_login VARCHAR(190) NULL UNIQUE,
  role ENUM('teacher','admin','owner') NOT NULL DEFAULT 'teacher',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_profiles (
  id CHAR(36) PRIMARY KEY,
  legacy_id VARCHAR(100) NOT NULL UNIQUE,
  display_name VARCHAR(190) NOT NULL,
  avatar_url TEXT NULL,
  joined_at DATE NULL,
  lessons_remaining INT NULL,
  coins INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  legacy_lesson_link TEXT NULL,
  legacy_schedule_text TEXT NULL,
  legacy_joined_text VARCHAR(190) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  INDEX idx_student_active (is_active, legacy_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_catalog (
  id CHAR(36) PRIMARY KEY,
  code VARCHAR(64) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  sort_order INT NOT NULL DEFAULT 100,
  is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_aliases (
  alias_normalized VARCHAR(120) PRIMARY KEY,
  course_id CHAR(36) NOT NULL,
  CONSTRAINT fk_alias_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A student can study several subjects. No teacher is inferred from the subject.
CREATE TABLE IF NOT EXISTS student_courses (
  id CHAR(36) PRIMARY KEY,
  student_id CHAR(36) NOT NULL,
  course_id CHAR(36) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'active',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_student_course (student_id, course_id),
  KEY idx_student_course_status (student_id, status),
  CONSTRAINT fk_sc_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE,
  CONSTRAINT fk_sc_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Teacher permissions are separate from student enrolment and course content.
CREATE TABLE IF NOT EXISTS teacher_courses (
  id CHAR(36) PRIMARY KEY,
  teacher_id CHAR(36) NOT NULL,
  course_id CHAR(36) NOT NULL,
  access_level VARCHAR(32) NOT NULL DEFAULT 'edit',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_teacher_course (teacher_id, course_id),
  CONSTRAINT fk_tc_teacher FOREIGN KEY (teacher_id) REFERENCES teacher_profiles(id) ON DELETE CASCADE,
  CONSTRAINT fk_tc_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_progress (
  id CHAR(36) PRIMARY KEY,
  student_id CHAR(36) NOT NULL,
  course_id CHAR(36) NOT NULL,
  progress DECIMAL(5,2) NOT NULL DEFAULT 0,
  level VARCHAR(100) NULL,
  school_rank INT NULL,
  school_top_text VARCHAR(190) NULL,
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_student_course_progress (student_id, course_id),
  CONSTRAINT chk_progress_range CHECK (progress >= 0 AND progress <= 100),
  CONSTRAINT fk_progress_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE,
  CONSTRAINT fk_progress_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lessons (
  id CHAR(36) PRIMARY KEY,
  course_id CHAR(36) NOT NULL,
  legacy_id VARCHAR(120) NULL,
  lesson_number VARCHAR(80) NOT NULL,
  title VARCHAR(255) NULL,
  lesson_url TEXT NULL,
  homework_url TEXT NULL,
  subject_label VARCHAR(190) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_lesson_legacy (course_id, legacy_id),
  KEY idx_lesson_course (course_id, lesson_number),
  CONSTRAINT fk_lesson_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lesson_assignments (
  lesson_id CHAR(36) NOT NULL,
  student_id CHAR(36) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (lesson_id, student_id),
  CONSTRAINT fk_la_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE,
  CONSTRAINT fk_la_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS materials (
  id CHAR(36) PRIMARY KEY,
  course_id CHAR(36) NOT NULL,
  legacy_id VARCHAR(120) NULL,
  title VARCHAR(255) NOT NULL,
  url TEXT NOT NULL,
  category VARCHAR(190) NULL,
  sort_order INT NOT NULL DEFAULT 100,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_material_legacy (course_id, legacy_id),
  KEY idx_material_course (course_id, sort_order),
  CONSTRAINT fk_material_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schedule_entries (
  id CHAR(36) PRIMARY KEY,
  student_id CHAR(36) NOT NULL,
  course_id CHAR(36) NOT NULL,
  starts_at DATETIME(6) NOT NULL,
  display_date_text VARCHAR(64) NULL,
  display_time_text VARCHAR(64) NULL,
  title VARCHAR(255) NULL,
  description TEXT NULL,
  source ENUM('manual','individual_slot','group_slot','legacy') NOT NULL DEFAULT 'manual',
  source_id CHAR(36) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_schedule_source (student_id, source, source_id),
  KEY idx_schedule_student_date (student_id, starts_at),
  CONSTRAINT fk_schedule_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE,
  CONSTRAINT fk_schedule_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS individual_slots (
  id CHAR(36) PRIMARY KEY,
  course_id CHAR(36) NOT NULL,
  legacy_id VARCHAR(120) NULL,
  starts_at DATETIME(6) NOT NULL,
  legacy_date_text VARCHAR(64) NULL,
  legacy_time_text VARCHAR(64) NULL,
  status ENUM('available','booked','cancelled','completed') NOT NULL DEFAULT 'available',
  booked_by_student_id CHAR(36) NULL,
  booked_at DATETIME(6) NULL,
  contact VARCHAR(255) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_individual_legacy (course_id, legacy_id),
  KEY idx_individual_available (course_id, status, starts_at),
  CONSTRAINT fk_is_course FOREIGN KEY (course_id) REFERENCES course_catalog(id),
  CONSTRAINT fk_is_student FOREIGN KEY (booked_by_student_id) REFERENCES student_profiles(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_slots (
  id CHAR(36) PRIMARY KEY,
  course_id CHAR(36) NOT NULL,
  legacy_id VARCHAR(120) NULL,
  starts_at DATETIME(6) NOT NULL,
  legacy_date_text VARCHAR(64) NULL,
  legacy_time_text VARCHAR(64) NULL,
  title VARCHAR(255) NOT NULL,
  capacity INT NOT NULL DEFAULT 2,
  legacy_booked_count INT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'open',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_group_legacy (course_id, legacy_id),
  KEY idx_group_open (course_id, status, starts_at),
  CONSTRAINT chk_group_capacity CHECK (capacity > 0),
  CONSTRAINT fk_gs_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_bookings (
  group_slot_id CHAR(36) NOT NULL,
  student_id CHAR(36) NOT NULL,
  booked_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (group_slot_id, student_id),
  CONSTRAINT fk_gb_slot FOREIGN KEY (group_slot_id) REFERENCES group_slots(id) ON DELETE CASCADE,
  CONSTRAINT fk_gb_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS homework_submissions (
  id CHAR(36) PRIMARY KEY,
  student_id CHAR(36) NOT NULL,
  course_id CHAR(36) NOT NULL,
  legacy_id VARCHAR(120) NULL,
  legacy_source VARCHAR(80) NULL,
  lesson_number VARCHAR(80) NOT NULL,
  comment TEXT NULL,
  file_name VARCHAR(255) NULL,
  file_url TEXT NULL,
  storage_path VARCHAR(500) NULL,
  status VARCHAR(80) NOT NULL DEFAULT 'На проверке',
  submitted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  reviewed_at DATETIME(6) NULL,
  teacher_feedback TEXT NULL,
  UNIQUE KEY uq_homework_legacy (course_id, legacy_source, legacy_id),
  KEY idx_homework_student_date (student_id, submitted_at),
  CONSTRAINT fk_hw_student FOREIGN KEY (student_id) REFERENCES student_profiles(id),
  CONSTRAINT fk_hw_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Historical Google Form submissions may contain retired/invalid student IDs.
-- Keep every source row without inventing a student profile; matched rows may also enter homework_submissions.
CREATE TABLE IF NOT EXISTS legacy_homework_archive (
  id CHAR(36) PRIMARY KEY,
  legacy_id VARCHAR(120) NOT NULL UNIQUE,
  raw_student_id VARCHAR(120) NULL,
  student_name VARCHAR(190) NULL,
  matched_student_id CHAR(36) NULL,
  course_id CHAR(36) NOT NULL,
  lesson_number VARCHAR(80) NULL,
  comment TEXT NULL,
  file_url TEXT NULL,
  submitted_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY idx_legacy_homework_student (matched_student_id, submitted_at),
  CONSTRAINT fk_legacy_hw_student FOREIGN KEY (matched_student_id) REFERENCES student_profiles(id) ON DELETE SET NULL,
  CONSTRAINT fk_legacy_hw_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shop_items (
  id CHAR(36) PRIMARY KEY,
  course_id CHAR(36) NOT NULL,
  legacy_id VARCHAR(120) NULL,
  image_url TEXT NULL,
  title VARCHAR(255) NOT NULL,
  description TEXT NULL,
  price INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_shop_legacy (course_id, legacy_id),
  CONSTRAINT chk_shop_price CHECK (price >= 0),
  CONSTRAINT fk_shop_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS achievements (
  id CHAR(36) PRIMARY KEY,
  course_id CHAR(36) NOT NULL,
  legacy_id VARCHAR(120) NULL,
  title VARCHAR(255) NOT NULL,
  image_url TEXT NULL,
  description TEXT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_achievement_legacy (course_id, legacy_id),
  CONSTRAINT fk_ach_course FOREIGN KEY (course_id) REFERENCES course_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_achievements (
  achievement_id CHAR(36) NOT NULL,
  student_id CHAR(36) NOT NULL,
  awarded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (achievement_id, student_id),
  CONSTRAINT fk_sa_achievement FOREIGN KEY (achievement_id) REFERENCES achievements(id) ON DELETE CASCADE,
  CONSTRAINT fk_sa_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shop_orders (
  id CHAR(36) PRIMARY KEY,
  student_id CHAR(36) NOT NULL,
  course_id CHAR(36) NOT NULL,
  item_id CHAR(36) NULL,
  legacy_id VARCHAR(120) NULL,
  item_title VARCHAR(255) NOT NULL,
  price INT NOT NULL DEFAULT 0,
  status VARCHAR(80) NOT NULL DEFAULT 'Новый',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_order_legacy (course_id, legacy_id),
  KEY idx_orders_student_date (student_id, created_at),
  CONSTRAINT fk_order_student FOREIGN KEY (student_id) REFERENCES student_profiles(id),
  CONSTRAINT fk_order_course FOREIGN KEY (course_id) REFERENCES course_catalog(id),
  CONSTRAINT fk_order_item FOREIGN KEY (item_id) REFERENCES shop_items(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id CHAR(36) PRIMARY KEY,
  course_id CHAR(36) NULL,
  legacy_id VARCHAR(120) NULL UNIQUE,
  title VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  sound TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY idx_notifications_course_date (course_id, created_at),
  CONSTRAINT fk_notif_course FOREIGN KEY (course_id) REFERENCES course_catalog(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notification_recipients (
  notification_id CHAR(36) NOT NULL,
  student_id CHAR(36) NOT NULL,
  read_at DATETIME(6) NULL,
  PRIMARY KEY (notification_id, student_id),
  CONSTRAINT fk_nr_notification FOREIGN KEY (notification_id) REFERENCES notifications(id) ON DELETE CASCADE,
  CONSTRAINT fk_nr_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_messages (
  id CHAR(36) PRIMARY KEY,
  legacy_id VARCHAR(120) NULL UNIQUE,
  student_id CHAR(36) NOT NULL,
  course_id CHAR(36) NULL,
  question TEXT NOT NULL,
  answer TEXT NULL,
  answered_by_teacher_id CHAR(36) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  answered_at DATETIME(6) NULL,
  KEY idx_support_student_date (student_id, created_at),
  CONSTRAINT fk_support_student FOREIGN KEY (student_id) REFERENCES student_profiles(id),
  CONSTRAINT fk_support_course FOREIGN KEY (course_id) REFERENCES course_catalog(id) ON DELETE SET NULL,
  CONSTRAINT fk_support_answer_teacher FOREIGN KEY (answered_by_teacher_id) REFERENCES teacher_profiles(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_message_recipients (
  message_id CHAR(36) NOT NULL,
  teacher_id CHAR(36) NOT NULL,
  status ENUM('new','seen','answered') NOT NULL DEFAULT 'new',
  notified_at DATETIME(6) NULL,
  PRIMARY KEY (message_id, teacher_id),
  CONSTRAINT fk_smr_message FOREIGN KEY (message_id) REFERENCES support_messages(id) ON DELETE CASCADE,
  CONSTRAINT fk_smr_teacher FOREIGN KEY (teacher_id) REFERENCES teacher_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_accounts (
  id CHAR(36) PRIMARY KEY,
  login_normalized VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  account_type ENUM('student','teacher','admin','owner') NOT NULL,
  student_id CHAR(36) NULL UNIQUE,
  teacher_id CHAR(36) NULL UNIQUE,
  must_change_password TINYINT(1) NOT NULL DEFAULT 1,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  password_changed_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  CONSTRAINT chk_auth_profile CHECK (
    (account_type='student' AND student_id IS NOT NULL AND teacher_id IS NULL) OR
    (account_type IN ('teacher','admin','owner') AND teacher_id IS NOT NULL AND student_id IS NULL)
  ),
  CONSTRAINT fk_auth_student FOREIGN KEY (student_id) REFERENCES student_profiles(id) ON DELETE CASCADE,
  CONSTRAINT fk_auth_teacher FOREIGN KEY (teacher_id) REFERENCES teacher_profiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_sessions (
  id CHAR(36) PRIMARY KEY,
  account_id CHAR(36) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  csrf_hash CHAR(64) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  last_seen_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  INDEX idx_session_account_expiry (account_id, expires_at),
  CONSTRAINT fk_session_account FOREIGN KEY (account_id) REFERENCES auth_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_rate_limits (
  login_hash CHAR(64) NOT NULL,
  ip_hash CHAR(64) NOT NULL,
  window_started_at DATETIME(6) NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  blocked_until DATETIME(6) NULL,
  PRIMARY KEY (login_hash, ip_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_account_id CHAR(36) NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(80) NOT NULL,
  entity_id VARCHAR(100) NULL,
  metadata JSON NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  INDEX idx_audit_actor_date (actor_account_id, created_at),
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_account_id) REFERENCES auth_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS legacy_import_staging (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  batch_id VARCHAR(100) NOT NULL,
  source_file VARCHAR(255) NOT NULL,
  sheet_name VARCHAR(190) NOT NULL,
  source_row INT NOT NULL,
  payload JSON NOT NULL,
  processed_at DATETIME(6) NULL,
  processing_note TEXT NULL,
  UNIQUE KEY uq_staging_source (batch_id, source_file, sheet_name, source_row),
  INDEX idx_staging_batch (batch_id, processed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO course_catalog (id, code, name, sort_order, is_active) VALUES
(UUID(), 'english', 'Английский', 10, 1),
(UUID(), 'english2', 'Английский 2', 11, 1),
(UUID(), 'french', 'Французский', 20, 1),
(UUID(), 'french2', 'Французский 2', 21, 1),
(UUID(), 'spanish', 'Испанский', 30, 1),
(UUID(), 'physics', 'Физика', 40, 1),
(UUID(), 'math', 'Математика', 50, 1),
(UUID(), 'biology', 'Биология', 60, 1),
(UUID(), 'chemistry', 'Химия', 70, 1)
ON DUPLICATE KEY UPDATE name=VALUES(name), sort_order=VALUES(sort_order);

INSERT INTO course_aliases (alias_normalized, course_id)
SELECT 'english', id FROM course_catalog WHERE code='english'
UNION ALL SELECT 'английский', id FROM course_catalog WHERE code='english'
UNION ALL SELECT 'англ', id FROM course_catalog WHERE code='english'
UNION ALL SELECT 'английский язык', id FROM course_catalog WHERE code='english'
UNION ALL SELECT 'english2', id FROM course_catalog WHERE code='english2'
UNION ALL SELECT 'english 2', id FROM course_catalog WHERE code='english2'
UNION ALL SELECT 'english_2', id FROM course_catalog WHERE code='english2'
UNION ALL SELECT 'english-2', id FROM course_catalog WHERE code='english2'
UNION ALL SELECT 'английский 2', id FROM course_catalog WHERE code='english2'
UNION ALL SELECT 'french', id FROM course_catalog WHERE code='french'
UNION ALL SELECT 'французский', id FROM course_catalog WHERE code='french'
UNION ALL SELECT 'французский язык', id FROM course_catalog WHERE code='french'
UNION ALL SELECT 'french2', id FROM course_catalog WHERE code='french2'
UNION ALL SELECT 'french 2', id FROM course_catalog WHERE code='french2'
UNION ALL SELECT 'french_2', id FROM course_catalog WHERE code='french2'
UNION ALL SELECT 'french-2', id FROM course_catalog WHERE code='french2'
UNION ALL SELECT 'французский 2', id FROM course_catalog WHERE code='french2'
UNION ALL SELECT 'spanish', id FROM course_catalog WHERE code='spanish'
UNION ALL SELECT 'español', id FROM course_catalog WHERE code='spanish'
UNION ALL SELECT 'испанский', id FROM course_catalog WHERE code='spanish'
UNION ALL SELECT 'испанский язык', id FROM course_catalog WHERE code='spanish'
UNION ALL SELECT 'physics', id FROM course_catalog WHERE code='physics'
UNION ALL SELECT 'физика', id FROM course_catalog WHERE code='physics'
UNION ALL SELECT 'math', id FROM course_catalog WHERE code='math'
UNION ALL SELECT 'maths', id FROM course_catalog WHERE code='math'
UNION ALL SELECT 'математика', id FROM course_catalog WHERE code='math'
UNION ALL SELECT 'biology', id FROM course_catalog WHERE code='biology'
UNION ALL SELECT 'биология', id FROM course_catalog WHERE code='biology'
UNION ALL SELECT 'chemistry', id FROM course_catalog WHERE code='chemistry'
UNION ALL SELECT 'химия', id FROM course_catalog WHERE code='chemistry'
ON DUPLICATE KEY UPDATE course_id=VALUES(course_id);



-- Public Winter Wish Contest submissions. Only explicitly consented entries are published.
CREATE TABLE IF NOT EXISTS contest_wishes (
  id CHAR(36) PRIMARY KEY,
  signature VARCHAR(40) NOT NULL,
  signature_normalized VARCHAR(40) NOT NULL UNIQUE,
  wish VARCHAR(1200) NOT NULL,
  lesson_idea VARCHAR(800) NOT NULL,
  tree_type ENUM('pine','bauble','magic','snowy','cute','letter') NOT NULL,
  display_date VARCHAR(64) NOT NULL,
  map_x DECIMAL(8,2) NOT NULL,
  map_y DECIMAL(8,2) NOT NULL,
  consented_at DATETIME(6) NOT NULL,
  is_public TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  INDEX idx_contest_public_created (is_public, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contest_rate_limits (
  ip_hash CHAR(64) PRIMARY KEY,
  window_started_at DATETIME(6) NOT NULL,
  attempts INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
