<?php
// POST /submit-source — record one reader-submitted free source from the
// Free Books page form (added 2026-10-28, Douglas's UI tweak #4: the page
// invited submissions with no mechanism behind it).
//
// Body (JSON): { name, url, note? } — all describe the SOURCE being
// suggested, never the submitter; no identity is collected or stored.
// Response is 204 No Content on success; the client shows its own
// confirmation text.
//
// Abuse control mirrors /log-query: the same daily-salted IP hash keys
// the rate_limits table (raw IP never stored anywhere), same per-minute
// limit from config.

declare(strict_types=1);

require __DIR__ . '/common.php';

$cfg = ab_config();
ab_cors($cfg);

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

$body = file_get_contents('php://input');
if ($body === false || strlen($body) > 4096) {
    ab_fail(400, 'bad request');
}
$data = json_decode($body, true);
if (!is_array($data)) {
    ab_fail(400, 'bad request');
}

if (!isset($data['name']) || !is_string($data['name'])) {
    ab_fail(400, 'bad request');
}
$name = ab_cap(trim($data['name']), 120);
if ($name === '') {
    ab_fail(400, 'bad request');
}

if (!isset($data['url']) || !is_string($data['url'])) {
    ab_fail(400, 'bad request');
}
$url = ab_cap(trim($data['url']), 300);
$parts = parse_url($url);
if ($parts === false
    || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
    || empty($parts['host'])) {
    ab_fail(400, 'bad request');
}

$note = null;
if (isset($data['note']) && is_string($data['note'])) {
    $n = ab_cap(trim($data['note']), 500);
    $note = $n === '' ? null : $n;
}

try {
    $pdo = ab_db($cfg);
    $ipHash = ab_ip_hash($cfg);
    $limit = max(1, (int) $cfg['rate_limit_per_minute']);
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
        ab_fail(429, 'rate limited');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO source_suggestions (ts, name, url, note, status)
         VALUES (?, ?, ?, ?, \'new\')'
    );
    $stmt->execute([date('Y-m-d H:i:s'), $name, $url, $note]);

    $pdo->commit();
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('submit-source: ' . $e->getMessage());
    ab_fail(500, 'internal');
}

http_response_code(204);
