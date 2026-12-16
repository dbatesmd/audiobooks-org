<?php
// Audiobooks.org query-logging API — configuration TEMPLATE.
//
// Copy this file to `config.php` (same directory) on the server and fill
// in the real values there. `config.php` is gitignored and must NEVER be
// committed, pasted into chat, or shipped with the static site build.
// The endpoints refuse to run while any required value is empty.

return [
    // MySQL on the Hostinger account (Databases > Management in hPanel).
    'db_host' => 'localhost',
    'db_name' => '',          // e.g. u123456789_audiobooks
    'db_user' => '',          // the database user created with the DB
    'db_pass' => '',

    // Bearer token for GET /export (agent-only). Generate a long random
    // value (e.g. `openssl rand -hex 32`) and store the same value in the
    // agent job's secret store — never in this repo as a real value.
    'export_token' => '',

    // Secret mixed into the daily-salted IP hash used ONLY for rate
    // limiting (see log-query.php). Long random value; rotating it just
    // resets rate-limit windows early — harmless.
    'hash_secret' => '',

    // Day boundaries for the digest are computed in this timezone
    // (Douglas is on Pacific time; the digest is "yesterday" in PT).
    'timezone' => 'America/Los_Angeles',

    // Per-IP-hash request ceiling for /log-query (fixed 1-minute window).
    'rate_limit_per_minute' => 30,

    // Origins allowed to POST /log-query (CORS). The static site is
    // served from these; anything else gets no CORS header.
    'allowed_origins' => [
        'https://audiobooks.org',
        'https://www.audiobooks.org',
    ],
];
