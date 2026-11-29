-- 090_iti_ai_program_jobs.sql — "Create Program with AI" (29 Nov 2026).
-- Queue of the sellers' requests (Calc template + changes) worked by the AI worker on Roberto's PC
-- (tools/ai_program_worker.php → Agent API ai_program_*), and the lodge costs the worker reads in the
-- contracts (proposed → confirmed when the seller validates the Calc, or approved / rejected by Roberto).
-- Also created lazily by modules/iti/includes/iti_ai_job_service.php (aij_schema()).

CREATE TABLE IF NOT EXISTS iti_ai_program_jobs (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    request_id      INT          NOT NULL,
    requested_by    VARCHAR(60)  NOT NULL,
    mode            VARCHAR(20)  NOT NULL DEFAULT 'calc_template',
    program         VARCHAR(60)  NOT NULL,
    spec_json       MEDIUMTEXT   NOT NULL,
    status          VARCHAR(20)  NOT NULL DEFAULT 'queued',
    messages_json   MEDIUMTEXT   DEFAULT NULL,
    result_json     MEDIUMTEXT   DEFAULT NULL,
    error           VARCHAR(1000) DEFAULT NULL,
    claimed_by      VARCHAR(80)  DEFAULT NULL,
    claimed_at      DATETIME     DEFAULT NULL,
    heartbeat_at    DATETIME     DEFAULT NULL,
    attempts        INT          NOT NULL DEFAULT 0,
    validated_by    VARCHAR(60)  DEFAULT NULL,
    validated_at    DATETIME     DEFAULT NULL,
    created_at      DATETIME     NOT NULL,
    updated_at      DATETIME     NOT NULL,
    finished_at     DATETIME     DEFAULT NULL,
    KEY idx_status (status, id),
    KEY idx_request (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS iti_lodge_costs (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    lodge_id        INT          DEFAULT NULL,
    lodge_name      VARCHAR(160) NOT NULL,
    valid_from      DATE         NOT NULL,
    valid_to        DATE         NOT NULL,
    basis           VARCHAR(20)  NOT NULL,
    meal_basis      VARCHAR(4)   DEFAULT NULL,
    room_type       VARCHAR(40)  DEFAULT NULL,
    amount          DECIMAL(10,2) NOT NULL,
    currency        VARCHAR(3)   NOT NULL DEFAULT 'USD',
    extras          VARCHAR(500) DEFAULT NULL,
    source_path     VARCHAR(500) NOT NULL,
    source_page     VARCHAR(40)  DEFAULT NULL,
    status          VARCHAR(12)  NOT NULL DEFAULT 'proposed',
    job_id          INT          DEFAULT NULL,
    proposed_by     VARCHAR(60)  NOT NULL,
    proposed_at     DATETIME     NOT NULL,
    decided_by      VARCHAR(60)  DEFAULT NULL,
    decided_at      DATETIME     DEFAULT NULL,
    note            VARCHAR(500) DEFAULT NULL,
    KEY idx_lodge (lodge_id, valid_from),
    KEY idx_status (status),
    KEY idx_job (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
