-- 094 — Commissions ledger: what is due / paid / carried over for the sellers and the networks (5 Dec 2026).
-- Logic: modules/leads/includes/commission_ledger_service.php. cl_schema() creates the same on first use,
-- so running this file is optional. Admin only (Roberto): no other role reads these tables.
-- Amounts are in the line's / payment's own currency (USD for commissions, EUR for Lamprati's fixed fee).

CREATE TABLE IF NOT EXISTS commission_beneficiaries (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(100) NOT NULL,
    kind           ENUM('seller','network') NOT NULL,
    agent_id       INT NULL,                         -- seller: agents.id
    referrer_id    INT NULL,                         -- network: commercial_referrers.id
    rule           VARCHAR(20) NOT NULL DEFAULT 'manual',   -- orangi | scale | agustin | manual | network
    cadence        ENUM('monthly','quarterly') NOT NULL DEFAULT 'monthly',
    basis          ENUM('deposit','travel') NOT NULL DEFAULT 'deposit',
    pay_currency   CHAR(3) NOT NULL DEFAULT 'USD',
    fixed_amount   DECIMAL(12,2) NULL,               -- recurring fixed fee (Daniela 500 USD / month, Lamprati 1,800 EUR / semester)
    fixed_currency CHAR(3) NULL,
    fixed_every    ENUM('month','semester') NULL,
    fixed_label    VARCHAR(60) NULL,
    fixed_from     DATE NULL,
    note           VARCHAR(500) NULL,
    active         TINYINT(1) NOT NULL DEFAULT 1,
    created_at     DATETIME NULL,
    UNIQUE KEY uq_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS commission_lines (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    beneficiary_id     INT NOT NULL,
    request_id         INT NULL,
    kind               ENUM('commission','fixed','clawback','opening','adjustment') NOT NULL,
    currency           CHAR(3) NOT NULL DEFAULT 'USD',
    base               DECIMAL(12,2) NULL,           -- invoice total − credit notes (or the penalty kept)
    rate               DECIMAL(6,3) NULL,            -- %
    amount             DECIMAL(12,2) NOT NULL DEFAULT 0,   -- negative = clawback
    manual_amount      TINYINT(1) NOT NULL DEFAULT 0,      -- amount set by Roberto: not recomputed from rate × base
    proposal_json      MEDIUMTEXT NULL,              -- snapshot: markup, Orangi nights, reasons, position, base history
    status             ENUM('proposed','to_review','approved','on_hold','rejected') NOT NULL DEFAULT 'proposed',
    approved_by        VARCHAR(100) NULL,
    approved_at        DATETIME NULL,
    note               VARCHAR(1000) NULL,
    pay_state          ENUM('waiting','payable','paid') NOT NULL DEFAULT 'waiting',
    payable_from       DATE NULL,
    period             VARCHAR(10) NULL,             -- 2026-11 / 2026-Q4 / 2026-H2
    period_fixed       TINYINT(1) NOT NULL DEFAULT 0,       -- period set by hand (postponed)
    no_comm_on_penalty TINYINT(1) NOT NULL DEFAULT 1,
    cancelled          TINYINT(1) NOT NULL DEFAULT 0,
    parent_line_id     INT NULL,                     -- clawback → original line
    uniq_key           VARCHAR(60) NULL,             -- c:<ben>:<req> | f:<ben>:<period> | cb:<line>
    created_at         DATETIME NULL,
    updated_at         DATETIME NULL,
    UNIQUE KEY uq_key (uniq_key),
    KEY idx_ben (beneficiary_id),
    KEY idx_req (request_id),
    KEY idx_state (status, pay_state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS commission_payments (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    beneficiary_id INT NOT NULL,
    paid_at        DATE NOT NULL,
    amount         DECIMAL(14,2) NOT NULL,
    currency       CHAR(3) NOT NULL,
    fx_rate        DECIMAL(14,6) NULL,               -- as written: USD per EUR (1.1494) / TSH per USD (2450)
    amount_usd     DECIMAL(12,2) NULL,
    reference      VARCHAR(200) NULL,
    paid_by        VARCHAR(100) NULL,
    note           VARCHAR(500) NULL,
    created_by     VARCHAR(100) NULL,
    created_at     DATETIME NULL,
    cancelled_at   DATETIME NULL,
    KEY idx_ben (beneficiary_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS commission_payment_alloc (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    payment_id INT NOT NULL,
    line_id    INT NOT NULL,
    amount     DECIMAL(12,2) NOT NULL,               -- in the line's currency; negative = a clawback recovered
    created_at DATETIME NULL,
    KEY idx_pay (payment_id),
    KEY idx_line (line_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS commission_audit (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    at             DATETIME NOT NULL,
    actor          VARCHAR(100) NULL,
    action         VARCHAR(40) NOT NULL,
    beneficiary_id INT NULL,
    line_id        INT NULL,
    payment_id     INT NULL,
    request_id     INT NULL,
    detail_json    TEXT NULL,
    KEY idx_line (line_id),
    KEY idx_req (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS commission_settings (
    k          VARCHAR(40) NOT NULL PRIMARY KEY,
    v          MEDIUMTEXT NOT NULL,
    updated_at DATETIME NULL,
    updated_by VARCHAR(100) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
