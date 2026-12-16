-- 095 — Incoming auto-assign: evaluations tied to the lead key, not to lead_staging.id (16 Dec 2026).
-- Rows of lead_staging are deleted and their ids come back on new leads, which were then skipped as already evaluated.
-- Run it BEFORE deploying the code: the old code works with the new index, the new code does not work with the old one.
-- No data is deleted.

-- 1. Must return no rows. If it does, stop and show Roberto.
SELECT lead_key, COUNT(*) FROM lead_autoassign GROUP BY lead_key HAVING COUNT(*) > 1 OR lead_key IS NULL;

-- 2. The unique index moves from staging_id to lead_key.
ALTER TABLE lead_autoassign
  DROP INDEX uk_staging,
  ADD UNIQUE KEY uk_lead_key (lead_key),
  ADD KEY idx_staging (staging_id);

-- 3. Mail about the leads left behind: sent once per lead (la_stuck()).
ALTER TABLE lead_staging ADD COLUMN stuck_alerted_at DATETIME NULL DEFAULT NULL;
