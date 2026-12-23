-- 097 — Agency link of a personal ITI program: the public page without prices, T&C and office contacts (23 Dec 2026).
-- Token of its own (iti_agency_url(), modules/iti/includes/iti_functions.php), made the first time the link is needed.
-- Also added on first use by iti_ensure_doc_columns(); safe to run twice (MySQL has no ADD COLUMN IF NOT EXISTS).
SET @ddl = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'iti_programs' AND COLUMN_NAME = 'agency_token') = 0,
              'ALTER TABLE iti_programs ADD COLUMN agency_token CHAR(36) NULL DEFAULT NULL, ADD UNIQUE KEY uq_agency_token (agency_token)',
              'DO 0');
PREPARE s FROM @ddl;
EXECUTE s;
DEALLOCATE PREPARE s;
