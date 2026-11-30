-- 091 — The agency's own T&C for its ITI programmes (30 Nov 2026; Yeadimtravel: 20 % deposit).
-- agencies.iti_terms_id = an active standard version of iti_terms_conditions (program_id NULL);
-- NULL = default by variant (STANDARD AGENTS). Read by iti_terms_for_request() (modules/iti/includes/iti_terms.php).
-- Also created lazily by iti_terms_agency_schema(); MySQL has no ADD COLUMN IF NOT EXISTS: run once.
ALTER TABLE agencies ADD COLUMN iti_terms_id INT NULL DEFAULT NULL;
