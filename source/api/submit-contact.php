<?php
// POST /submit-contact — record one message from the About page contact
// form (added 2026-10-31, Douglas's choice: a form, daily-checked, no
// email inbox).
//
// Body (JSON): { name?, email, message, alerts_optin? } — unlike
// /submit-source, the submitter's email IS collected here, because they
// gave it for a reply; the form says so in plain words next to the field.
// alerts_optin (added 2026-11-04, Douglas's decision) is a separate,
// explicit consent: only when true may the address receive price-drop /
// goes-free alerts. Absent or false = reply-only, as the form promises.
// Response is 204 No Content on success; the client shows its own
// confirmation text.
//
// Abuse control mirrors /submit-source: the same daily-salted IP hash
// keys the rate_limits table (raw IP never stored anywhere), same
// per-minute limit from config.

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
if ($body === false || strlen($body) > 8192) {
    ab_fail(400, 'bad request');
}
$data = json_decode($body, true);
if (!is_array($data)) {
    ab_fail(400, 'bad request');
}

$name = null;
if (isset($data['name']) && is_string($data['name'])) {
    $n = ab_cap(trim($data['name']), 120);
    $name = $n === '' ? null : $n;
}

if (!isset($data['email']) || !is_string($data['email'])) {
    ab_fail(400, 'bad request');
}
$email = ab_cap(trim($data['email']), 200);
if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    ab_fail(400, 'bad request');
}

if (!isset($data['message']) || !is_string($data['message'])) {
    ab_fail(400, 'bad request');
}
$message = ab_cap(trim($data['message']), 2000);
if ($message === '') {
    ab_fail(400, 'bad request');
}

$alertsOptin = (isset($data['alerts_optin']) && $data['alerts_optin'] === true) ? 1 : 0;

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
        'INSERT INTO contact_messages (ts, name, email, message, status, alerts_optin)
         VALUES (?, ?, ?, ?, \'new\', ?)'
    );
    $stmt->execute([date('Y-m-d H:i:s'), $name, $email, $message, $alertsOptin]);

    $pdo->commit();
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('submit-contact: ' . $e->getMessage());
    ab_fail(500, 'internal');
}

http_response_code(204);
