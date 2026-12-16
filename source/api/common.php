<?php
// Shared bootstrap for the Audiobooks.org query-logging API.
// Used by log-query.php and export.php. No output on include.

declare(strict_types=1);

/**
 * Load and validate config.php (next to this file). Exits with a generic
 * 500 if the file is missing or a required value is empty — the API must
 * fail closed rather than run unconfigured (in particular, export.php
 * must never run with an empty token).
 */
function ab_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $path = __DIR__ . '/config.php';
    if (!is_file($path)) {
        ab_fail(500, 'not configured');
    }
    $cfg = require $path;
    if (!is_array($cfg)) {
        ab_fail(500, 'not configured');
    }
    foreach (['db_name', 'db_user', 'db_pass', 'export_token', 'hash_secret'] as $key) {
        if (empty($cfg[$key]) || !is_string($cfg[$key])) {
            ab_fail(500, 'not configured');
        }
    }
    $cfg += [
        'db_host' => 'localhost',
        'timezone' => 'America/Los_Angeles',
        'rate_limit_per_minute' => 30,
        'allowed_origins' => [],
    ];
    date_default_timezone_set($cfg['timezone']);
    return $cfg;
}

/** PDO connection (exceptions on, prepared statements emulated off). */
function ab_db(array $cfg): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = 'mysql:host=' . $cfg['db_host'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
}

/** Send a JSON error and stop. Never leaks internals to the client. */
function ab_fail(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message]);
    exit;
}

/** Send a JSON payload and stop. */
function ab_json($payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Server-side normalisation — MUST mirror the client-side normalise()
 * in src/pages/index.astro: lowercase, punctuation stripped to spaces,
 * the words "audiobook / audio book" removed, whitespace collapsed.
 */
function ab_normalise(string $s): string
{
    $s = mb_strtolower($s, 'UTF-8');
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
    $s = preg_replace('/\b(audiobook|audio book)\b/', ' ', $s);
    $s = preg_replace('/\s+/', ' ', $s);
    return trim($s);
}

/** Length-cap a string (multibyte-safe). */
function ab_cap(string $s, int $max): string
{
    return mb_substr($s, 0, $max, 'UTF-8');
}

/**
 * Daily-salted hash of the client IP, used ONLY as the rate-limit key.
 * - The salt includes the calendar date (config timezone), so yesterday's
 *   hash cannot be matched to today's: no cross-day tracking is possible.
 * - The raw IP is never written to any table; rate_limits rows are
 *   pruned after 2 hours (log-query.php) and are useless after the day
 *   rolls over in any case.
 * - No IP-derived value of any kind is stored in queries, counters or
 *   the miss queue.
 */
function ab_ip_hash(array $cfg): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return hash('sha256', date('Y-m-d') . '|' . $ip . '|' . $cfg['hash_secret']);
}

/**
 * Echo CORS headers for /log-query when the Origin is one of the site's
 * own origins. Other origins simply get no header (their browsers will
 * block the response read; the fire-and-forget client ignores it anyway).
 */
function ab_cors(array $cfg): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && in_array($origin, $cfg['allowed_origins'], true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
}
