-- Add a persistent status to each student booking.
-- Run once on the existing Subtext database; do not re-import 001_schema.sql.
ALTER TABLE schedule_entries
  ADD COLUMN status ENUM('booked','cancelled','missed') NOT NULL DEFAULT 'booked' AFTER source_id,
  ADD KEY idx_schedule_status_date (status, starts_at);
