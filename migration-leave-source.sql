-- leave_requests.source only accepted 'app' and 'whatsapp': a WFH check-in without a request is saved as 'checkin'. Safe to run again.
-- sudo mysql socialflow < /var/www/socialflow/migration-leave-source.sql
SELECT COLUMN_TYPE AS source_before FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leave_requests' AND COLUMN_NAME = 'source';
ALTER TABLE leave_requests MODIFY COLUMN source VARCHAR(20) NOT NULL DEFAULT 'app';
SELECT 'OK' AS result;
