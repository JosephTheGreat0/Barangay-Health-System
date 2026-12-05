-- BHIMS migration 006: record actual client arrival time.
-- Safe to run on an existing database or a fresh database whose schema already has this field.
SET @bhims_arrival_column_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND COLUMN_NAME = 'arrived_at'
);
SET @bhims_arrival_column_sql = IF(
    @bhims_arrival_column_exists = 0,
    'ALTER TABLE appointments ADD COLUMN arrived_at DATETIME NULL AFTER scheduled_time',
    'SELECT 1'
);
PREPARE bhims_arrival_column_stmt FROM @bhims_arrival_column_sql;
EXECUTE bhims_arrival_column_stmt;
DEALLOCATE PREPARE bhims_arrival_column_stmt;

SET @bhims_arrival_index_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND INDEX_NAME = 'idx_appointments_arrived_at'
);
SET @bhims_arrival_index_sql = IF(
    @bhims_arrival_index_exists = 0,
    'CREATE INDEX idx_appointments_arrived_at ON appointments (arrived_at)',
    'SELECT 1'
);
PREPARE bhims_arrival_index_stmt FROM @bhims_arrival_index_sql;
EXECUTE bhims_arrival_index_stmt;
DEALLOCATE PREPARE bhims_arrival_index_stmt;

-- Historical appointments are intentionally NOT backfilled. scheduled_time is not proof of arrival.
