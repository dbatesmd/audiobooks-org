-- Audiobooks.org — query-logging schema (demand pipeline spec v2)
-- MySQL 8 / MariaDB 10.4+, InnoDB, utf8mb4.
-- Idempotent: safe to run repeatedly (IF NOT EXISTS throughout; no data
-- is touched). Run once at deploy time in the api.audiobooks.org
-- database (hPanel > phpMyAdmin > Import, or the MySQL CLI).
--
-- Privacy by design: there is NO column anywhere for a raw IP address,
-- a user id, or any persistent visitor identity. rate_limits.ip_hash is
-- a daily-salted SHA-256 (see common.php) that exists only to throttle
-- floods; it cannot be matched across calendar days.

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------
-- queries — one row per price-check query (the raw demand log).
-- ts is written by PHP in the configured timezone (America/Los_Angeles)
-- so export.php day boundaries are consistent whatever the DB server's
-- own timezone is. matched_slug NULL = a MISS.
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS queries (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ts              DATETIME        NOT NULL,
    raw_q           VARCHAR(200)    NOT NULL,
    normalised_q    VARCHAR(200)    NOT NULL,
    matched_slug    VARCHAR(191)    NULL,
    source_page     VARCHAR(255)    NOT NULL DEFAULT '/',
    narration_setting VARCHAR(10)   NOT NULL DEFAULT 'both',
    PRIMARY KEY (id),
    INDEX idx_queries_ts (ts),
    INDEX idx_queries_norm_ts (normalised_q, ts),
    INDEX idx_queries_matched_ts (matched_slug, ts)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------
-- daily_title_counters — per-day, per-title hit/miss counts; the digest
-- reads these instead of scanning queries for top-5 lists.
-- title_key = matched slug on a hit, normalised query on a miss.
-- display_q = a representative normalised form (for human-readable lists).
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS daily_title_counters (
    query_date  DATE         NOT NULL,
    title_key   VARCHAR(191) NOT NULL,
    kind        VARCHAR(4)   NOT NULL,  -- 'hit' | 'miss'
    display_q   VARCHAR(200) NOT NULL,
    query_count INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (query_date, title_key, kind),
    INDEX idx_counters_day_count (query_date, kind, query_count)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------
-- miss_queue — one row per missed title; a miss is a work order.
-- status flow: queued -> checking -> published (checked_slug set), or
-- dismissed (not a real/checkable book — set by the batch, never by
-- log-query.php).
--
-- Prioritisation fields (spec v2): miss_count, distinct_query_days,
-- trend_7d (misses in the last 7 days), editorial_value (0 = none,
-- 1 = notable, 2 = featured/deal/new-release — set by the checking
-- batch), checkability (0..2, NULL = not yet assessed — set by the
-- batch). priority_score is computed by export.php?queue=1 from those
-- fields and written back; see api/README.md for the v1 weights.
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS miss_queue (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    normalised_q        VARCHAR(200)    NOT NULL,
    first_seen          DATETIME        NOT NULL,
    last_seen           DATETIME        NOT NULL,
    miss_count          INT UNSIGNED    NOT NULL DEFAULT 0,
    distinct_query_days INT UNSIGNED    NOT NULL DEFAULT 0,
    last_miss_date      DATE            NULL,
    trend_7d            INT UNSIGNED    NOT NULL DEFAULT 0,
    editorial_value     TINYINT         NOT NULL DEFAULT 0,
    checkability        TINYINT         NULL,
    priority_score      DECIMAL(10, 2)  NOT NULL DEFAULT 0,
    status              VARCHAR(10)     NOT NULL DEFAULT 'queued',
    checked_slug        VARCHAR(191)    NULL,
    published_at        DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX uq_queue_normalised (normalised_q),
    INDEX idx_queue_status_score (status, priority_score),
    INDEX idx_queue_first_seen (first_seen),
    INDEX idx_queue_published_at (published_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------
-- rate_limits — flood control for POST /log-query ONLY.
-- ip_hash = SHA-256(config-date | client IP | secret): salted daily, so
-- hashes are unmatchable across days; the raw IP is never stored.
-- Rows are pruned opportunistically by log-query.php after 2 hours.
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rate_limits (
    ip_hash      CHAR(64)   NOT NULL,
    window_start DATETIME   NOT NULL,  -- 1-minute bucket, config timezone
    hits         INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (ip_hash, window_start),
    INDEX idx_rate_window (window_start)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------
-- source_suggestions — reader-submitted free sources from the Free Books
-- page form (POST /submit-source). Reviewed manually (the page promises a
-- Monday review); approved sources are added to free-sources.json by hand.
-- No submitter identity is collected: name/url/note describe the SOURCE,
-- not the person. The rate-limit key is the same daily-salted IP hash as
-- rate_limits; the raw IP is never stored here either.
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS source_suggestions (
    id         INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    ts         DATETIME        NOT NULL,
    name       VARCHAR(120)    NOT NULL,
    url        VARCHAR(300)    NOT NULL,
    note       VARCHAR(500)    NULL,
    status     VARCHAR(10)     NOT NULL DEFAULT 'new',
    PRIMARY KEY (id),
    INDEX idx_sugg_status_ts (status, ts)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------
-- contact_messages — messages from the About page contact form
-- (POST /submit-contact, added 2026-10-31). The submitter's email is
-- stored because they gave it for a reply — the form says so plainly.
-- Reviewed via the daily contact check (GET /export?contact=1).
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS contact_messages (
    id      INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    ts      DATETIME        NOT NULL,
    name    VARCHAR(120)    NULL,
    email   VARCHAR(200)    NOT NULL,
    message VARCHAR(2000)   NOT NULL,
    status  VARCHAR(10)     NOT NULL DEFAULT 'new',
    alerts_optin TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    INDEX idx_contact_status_ts (status, ts)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;
