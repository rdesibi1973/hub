-- 099 — CK tracker and requests: Dropbox ids are compared exactly, upper / lower case included (26 Dec 2026).
-- Same problem as 098 (jeep demand): two folders can have ids equal except for letter case. With utf8mb4_general_ci the
-- second one was left out of the CK tracker (INSERT IGNORE on uq_ck_folders_dbx), and a lookup by id could return the
-- other folder's row. No row changes; the keys uq_ck_folders_dbx and idx_requests_dropbox_id stay.
-- Also done on first use by ck_schema_case() (modules/leads/includes/ck_lib.php) and fl_schema()
-- (modules/leads/includes/folder_link_service.php); safe to run twice.
ALTER TABLE ck_folders
  MODIFY dropbox_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
ALTER TABLE requests
  MODIFY dropbox_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL;
