-- Mark completed lessons explicitly while keeping them in the student's booking history.
-- Run once on the existing Subtext database. Do not re-import earlier migrations.
ALTER TABLE schedule_entries
  MODIFY COLUMN status ENUM('booked','completed','cancelled','missed') NOT NULL DEFAULT 'booked';
