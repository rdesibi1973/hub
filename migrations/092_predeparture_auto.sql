-- 092_predeparture_auto.sql — automatic pre-departure travel info (1 Dec 2026).
-- Also created on first use by predep_schema() in modules/leads/includes/predeparture_service.php.
-- MySQL: run once; the ALTER fails harmlessly if the column already exists.

CREATE TABLE IF NOT EXISTS predep_auto (
    request_id INT NOT NULL PRIMARY KEY,
    outcome    VARCHAR(20) NOT NULL,          -- sent | review | dismissed | skipped (live) — would_send | would_review | would_skip (test)
    reasons    VARCHAR(500) NULL,             -- why not automatic, ' | ' separated
    lang       VARCHAR(5) NULL,
    countries  VARCHAR(20) NULL,              -- tz,znz,ke
    recipients VARCHAR(255) NULL,
    arrival    DATE NULL,
    live       TINYINT(1) NOT NULL DEFAULT 0, -- 0 = decided in test mode (re-decided once live)
    memo_id    INT NULL,                      -- unused (one list memo for Roberto, ext_key predep-todo)
    decided_at DATETIME NOT NULL,
    closed_at  DATETIME NULL                  -- left Roberto's list: sent, dismissed or trip started
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The agency sends its own travel information to its clients: no automatic mail.
ALTER TABLE agencies ADD COLUMN predep_auto_off TINYINT(1) NOT NULL DEFAULT 0;
