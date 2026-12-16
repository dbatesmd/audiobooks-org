<?php
// POST /log-query — record one price-check query (demand pipeline spec v2).
//
// Called fire-and-forget by the static site's price-check search
// (src/pages/index.astro). Response is 204 No Content on success; the
// client never blocks on it.
//
// Privacy: anonymous and aggregate only. The queries table holds the
// query text, its normalised form, the matched slug (NULL = miss), the
// source page path and the narration-switch setting. NO IP address, in
// raw or hashed form, is stored with the query. The client IP is used
// transiently to compute a daily-salted hash that keys the rate_limits
// table only (see common.php ab_ip_hash()).
//
// Writes (one transaction):
//   queries              — one row per query
//   daily_title_counters — per-day per-title hit/miss counts (digest)
//   miss_queue           — upsert on a miss (a miss is a work order)

declare(strict_types=1);

require __DIR__ . '/common.php';

$cfg = ab_config();
ab_cors($cfg);

// CORS preflight (the site POSTs JSON cross-origin, so browsers send one).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ab_fail(405, 'method not allowed');
}

// --- Read and validate the body -------------------------------------------
$body = file_get_contents('php://input');
if ($body === false || strlen($body) > 4096) {
    ab_fail(400, 'bad request');
}
$data = json_decode($body, true);
if (!is_array($data)) {
    ab_fail(400, 'bad request');
}

// q: raw query text as typed. Required, capped at 200 chars.
if (!isset($data['q']) || !is_string($data['q'])) {
    ab_fail(400, 'bad request');
}
$rawQ = ab_cap(trim($data['q']), 200);
if ($rawQ === '') {
    ab_fail(400, 'bad request');
}

// normalised: the server re-normalises from q (the contract says the
// server re-validates and re-normalises; the client's value is advisory).
$normalised = ab_cap(ab_normalise($rawQ), 200);
if ($normalised === '') {
    // e.g. the query was literally just "audiobook" — nothing to log.
    ab_fail(400, 'bad request');
}

// matched: a book slug on a hit, null on a miss. Malformed = bad request.
$matched = null;
if (array_key_exists('matched', $data) && $data['matched'] !== null) {
    if (!is_string($data['matched'])
        || !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $data['matched'])
        || strlen($data['matched']) > 191) {
        ab_fail(400, 'bad request');
    }
    $matched = $data['matched'];
}

// page: source page PATH only (query string/fragment stripped — they
// could carry arbitrary junk and are never needed for the digest).
$page = '/';
if (isset($data['page']) && is_string($data['page'])) {
    $p = parse_url($data['page'], PHP_URL_PATH);
    if (is_string($p) && $p !== '' && $p[0] === '/') {
        $page = ab_cap($p, 255);
    }
}

// narration: the switch setting at query time. Anything unexpected falls
// back to the switch's own default ('both') rather than rejecting the log.
$narration = 'both';
if (isset($data['narration']) && in_array($data['narration'], ['human', 'both', 'ai'], true)) {
    $narration = $data['narration'];
}

// --- Rate limit, then record ----------------------------------------------
try {
    $pdo = ab_db($cfg);
    $ipHash = ab_ip_hash($cfg);
    $limit = max(1, (int) $cfg['rate_limit_per_minute']);
    // Fixed 1-minute window bucket, in the configured timezone.
    $windowStart = date('Y-m-d H:i:00');

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'INSERT INTO rate_limits (ip_hash, window_start, hits) VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE hits = hits + 1'
    );
    $stmt->execute([$ipHash, $windowStart]);

    $stmt = $pdo->prepare(
        'SELECT hits FROM rate_limits WHERE ip_hash = ? AND window_start = ?'
    );
    $stmt->execute([$ipHash, $windowStart]);
    $hits = (int) $stmt->fetchColumn();

    if ($hits > $limit) {
        $pdo->rollBack();
        // The client ignores responses entirely; 429 is for honest logs.
        ab_fail(429, 'rate limited');
    }

    $now = date('Y-m-d H:i:s');
    $today = date('Y-m-d');

    // 1) The query itself. ts is written by PHP (config timezone) so day
    //    boundaries in export.php line up regardless of the DB server's
    //    own timezone setting.
    $stmt = $pdo->prepare(
        'INSERT INTO queries (ts, raw_q, normalised_q, matched_slug, source_page, narration_setting)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$now, $rawQ, $normalised, $matched, $page, $narration]);

    // 2) Daily per-title counter. title_key is the matched slug on a hit,
    //    the normalised query on a miss — one row per title per day per kind.
    $titleKey = $matched !== null ? $matched : $normalised;
    $kind = $matched !== null ? 'hit' : 'miss';
    $stmt = $pdo->prepare(
        'INSERT INTO daily_title_counters (query_date, title_key, kind, display_q, query_count)
         VALUES (?, ?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE query_count = query_count + 1'
    );
    $stmt->execute([$today, $titleKey, $kind, $normalised]);

    // 3) A miss joins (or bumps) the checking queue — unless the title
    //    has already been published/dismissed by the checking batch, in
    //    which case the row is left exactly as it is.
    if ($matched === null) {
        $stmt = $pdo->prepare(
            'INSERT INTO miss_queue
                (normalised_q, first_seen, last_seen, miss_count,
                 distinct_query_days, last_miss_date, status)
             VALUES (?, ?, ?, 1, 1, ?, \'queued\')
             ON DUPLICATE KEY UPDATE
                miss_count = IF(status IN (\'queued\', \'checking\'), miss_count + 1, miss_count),
                distinct_query_days = IF(status IN (\'queued\', \'checking\') AND last_miss_date <> VALUES(last_miss_date),
                                         distinct_query_days + 1, distinct_query_days),
                last_miss_date = IF(status IN (\'queued\', \'checking\'), VALUES(last_miss_date), last_miss_date),
                last_seen = IF(status IN (\'queued\', \'checking\'), VALUES(last_seen), last_seen)'
        );
        $stmt->execute([$normalised, $now, $now, $today]);
    }

    $pdo->commit();

    // Opportunistic cleanup (~1% of accepted requests): rate-limit rows
    // older than 2 hours are dead weight; the daily salt makes them
    // unmatchable after midnight anyway.
    if (random_int(1, 100) === 1) {
        // Cutoff computed in PHP time (same clock that wrote window_start),
        // never the DB server's NOW(), whose timezone may differ.
        $stmt = $pdo->prepare('DELETE FROM rate_limits WHERE window_start < ?');
        $stmt->execute([date('Y-m-d H:i:s', time() - 7200)]);
    }
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('log-query: ' . $e->getMessage());
    ab_fail(500, 'internal');
}

http_response_code(204);
