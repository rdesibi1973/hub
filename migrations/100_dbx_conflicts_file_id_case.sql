-- 100 — Dropbox conflicted copies: file ids are compared exactly, upper / lower case included (26 Dec 2026).
-- Same problem as 098 / 099: with utf8mb4_general_ci a copy whose id equals another one except for letter case would
-- overwrite that copy's row (INSERT … ON DUPLICATE KEY UPDATE on uq_dbxc_file). No row changes; the key stays.
-- Also done on first use by dbxc_schema() (modules/leads/includes/dbx_conflict_service.php); safe to run twice.
ALTER TABLE dbx_conflicts
  MODIFY file_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
