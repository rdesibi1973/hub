-- 098 — Jeep demand: Dropbox ids are compared exactly, upper / lower case included (26 Dec 2026).
-- "id:…ACwCKw" and "id:…ACwcKw" are two folders; with the default collation (utf8mb4_general_ci) the second one was
-- refused by uq_jeep_dropbox_id (1062) and every scan since 22 Nov 2026 stopped there. No row changes.
-- Also done on first use by jeep_schema_case() (modules/operations/includes/jeep_service.php); safe to run twice.
ALTER TABLE ops_jeep_scan
  MODIFY dropbox_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL;
