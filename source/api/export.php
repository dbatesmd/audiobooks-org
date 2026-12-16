<?php
// GET /export — agent-only, token-protected data export (spec v2).
//
// Modes:
//   ?date=YYYY-MM-DD            the day's digest aggregates (default:
//                               yesterday, config timezone)
//   ?from=YYYY-MM-DD&to=...     range roll-up (Monday's 7-day digest)
//   ?queue=1[&limit=N]          the prioritised miss queue for the daily
//                               checking batch (default limit 50, max 200)
//   ?contact=1[&since_id=N]     contact-form submissions with id > N,
//                               oldest first (for the daily contact check)
//
// Auth: `Authorization: Bearer <export_token>` (config.php). Compared in
// constant time; the endpoint refuses to run at all when the configured
// token is empty (common.php ab_config() fails closed).
//
// Read-only with ONE exception: queue mode refreshes miss_queue's
// trend_7d / priority_score columns with the scores it computed, so the
// table always shows the last ranking the batch used.

declare(strict_types=1);

require __DIR__ . '/common.php';

$cfg = ab_config();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    ab_fail(405, 'method not allowed');
}

// --- Auth -------------------------------------------------------------------
// Some Apache/CGI setups expose the header only under the REDIRECT_ name.
$auth = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? '';
$token = '';
if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
    $token = trim($m[1]);
}
if ($token === '' || !hash_equals($cfg['export_token'], $token)) {
    header('WWW-Authenticate: Bearer');
    ab_fail(401, 'unauthorized');
}

// --- Helpers ------------------------------------------------------------------
function ab_valid_date($s): bool
{
    if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return false;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $d !== false && $d->format('Y-m-d') === $s;
}

/** Aggregates for one calendar day (config timezone) from the tables. */
function ab_day(PDO $pdo, string $date): array
{
    // Totals + narration split come from the queries rows themselves.
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS total,
                SUM(matched_slug IS NOT NULL) AS hits,
                SUM(matched_slug IS NULL) AS misses,
                SUM(narration_setting = \'human\') AS n_human,
                SUM(narration_setting = \'both\') AS n_both,
                SUM(narration_setting = \'ai\') AS n_ai
         FROM queries WHERE ts >= ? AND ts < ? + INTERVAL 1 DAY'
    );
    $stmt->execute([$date . ' 00:00:00', $date . ' 00:00:00']);
    $row = $stmt->fetch();
    $total = (int) $row['total'];
    $hits = (int) $row['hits'];
    $misses = (int) $row['misses'];

    $split = [];
    foreach (['human' => 'n_human', 'both' => 'n_both', 'ai' => 'n_ai'] as $k => $col) {
        $c = (int) $row[$col];
        $split[$k] = [
            'count' => $c,
            'pct' => $total > 0 ? round(100.0 * $c / $total, 1) : 0.0,
        ];
    }

    // Unique titles + top hits/misses from the daily counters.
    $stmt = $pdo->prepare(
        'SELECT COUNT(DISTINCT title_key) FROM daily_title_counters WHERE query_date = ?'
    );
    $stmt->execute([$date]);
    $uniqueTitles = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT title_key, query_count FROM daily_title_counters
         WHERE query_date = ? AND kind = \'hit\'
         ORDER BY query_count DESC, title_key ASC LIMIT 5'
    );
    $stmt->execute([$date]);
    $topHits = [];
    foreach ($stmt->fetchAll() as $r) {
        $topHits[] = ['slug' => $r['title_key'], 'count' => (int) $r['query_count']];
    }

    // Top misses: the day's miss counters, minus anything the checking
    // batch has since published (no longer a miss worth reporting).
    $stmt = $pdo->prepare(
        'SELECT c.title_key, c.query_count, q.status
         FROM daily_title_counters c
         LEFT JOIN miss_queue q ON q.normalised_q = c.title_key
         WHERE c.query_date = ? AND c.kind = \'miss\'
           AND (q.status IS NULL OR q.status IN (\'queued\', \'checking\'))
         ORDER BY c.query_count DESC, c.title_key ASC LIMIT 5'
    );
    $stmt->execute([$date]);
    $topMisses = [];
    foreach ($stmt->fetchAll() as $r) {
        $topMisses[] = [
            'query' => $r['title_key'],
            'count' => (int) $r['query_count'],
            'queue_status' => $r['status'] ?? 'queued',
        ];
    }

    // Top source pages.
    $stmt = $pdo->prepare(
        'SELECT source_page, COUNT(*) AS n FROM queries
         WHERE ts >= ? AND ts < ? + INTERVAL 1 DAY
         GROUP BY source_page ORDER BY n DESC, source_page ASC LIMIT 5'
    );
    $stmt->execute([$date . ' 00:00:00', $date . ' 00:00:00']);
    $topPages = [];
    foreach ($stmt->fetchAll() as $r) {
        $topPages[] = ['page' => $r['source_page'], 'count' => (int) $r['n']];
    }

    // Queue state as of end of that day.
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM miss_queue WHERE DATE(first_seen) = ?'
    );
    $stmt->execute([$date]);
    $added = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM miss_queue WHERE DATE(published_at) = ?'
    );
    $stmt->execute([$date]);
    $published = (int) $stmt->fetchColumn();

    $backlog = (int) $pdo->query(
        "SELECT COUNT(*) FROM miss_queue WHERE status IN ('queued', 'checking')"
    )->fetchColumn();

    $stmt = $pdo->query(
        "SELECT normalised_q, first_seen FROM miss_queue
         WHERE status IN ('queued', 'checking')
         ORDER BY first_seen ASC LIMIT 1"
    );
    $oldest = $stmt->fetch();
    $oldestOut = null;
    if ($oldest) {
        $days = (int) (new DateTimeImmutable($oldest['first_seen']))
            ->diff(new DateTimeImmutable($date . ' 23:59:59'))->format('%a');
        $oldestOut = [
            'query' => $oldest['normalised_q'],
            'first_seen' => $oldest['first_seen'],
            'days_waiting' => $days,
        ];
    }

    return [
        'date' => $date,
        'zero_day' => $total === 0,
        'totals' => [
            'queries' => $total,
            'hits' => $hits,
            'misses' => $misses,
            'miss_rate' => $total > 0 ? round($misses / $total, 4) : null,
            'unique_titles' => $uniqueTitles,
        ],
        'top_hits' => $topHits,
        'top_misses' => $topMisses,
        'queue' => [
            'added' => $added,
            'checked_and_published' => $published,
            'backlog' => $backlog,
            'oldest_waiting' => $oldestOut,
        ],
        'narration_split' => $split,
        'top_pages' => $topPages,
    ];
}

/** Miss-rate for the 7 complete days before $date (null if no queries). */
function ab_prior_miss_rate(PDO $pdo, string $date): ?float
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS total, SUM(matched_slug IS NULL) AS misses
         FROM queries
         WHERE ts >= ? - INTERVAL 7 DAY AND ts < ?'
    );
    $stmt->execute([$date . ' 00:00:00', $date . ' 00:00:00']);
    $row = $stmt->fetch();
    $total = (int) $row['total'];
    if ($total === 0) {
        return null;
    }
    return round((int) $row['misses'] / $total, 4);
}

// --- Modes --------------------------------------------------------------------
try {
    $pdo = ab_db($cfg);

    if (isset($_GET['contact'])) {
        // Contact-form submissions for the daily contact check. The caller
        // tracks a watermark (last id delivered); rows are returned whole
        // (name/email/message are the point of the form — the submitter
        // volunteered them for a reply).
        $since = isset($_GET['since_id']) ? (int) $_GET['since_id'] : 0;
        $since = max(0, $since);
        $stmt = $pdo->prepare(
            'SELECT id, ts, name, email, message, status, alerts_optin
             FROM contact_messages
             WHERE id > ?
             ORDER BY id ASC
             LIMIT 50'
        );
        $stmt->execute([$since]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        ab_json(['contact_messages' => $rows, 'count' => count($rows)]);
    }

    if (isset($_GET['queue'])) {
        // Prioritised miss queue for the daily checking batch.
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
        $limit = max(1, min(200, $limit));

        $stmt = $pdo->query(
            "SELECT id, normalised_q, first_seen, last_seen, miss_count,
                    distinct_query_days, editorial_value, checkability
             FROM miss_queue
             WHERE status IN ('queued', 'checking')"
        );
        $rows = $stmt->fetchAll();

        // 7-day trend per title from the counters (misses only). The
        // window bound is a PHP date (config timezone — the same clock
        // that wrote query_date), never the DB server's CURDATE().
        $trend = [];
        $stmt = $pdo->prepare(
            "SELECT title_key, SUM(query_count) AS n
             FROM daily_title_counters
             WHERE kind = 'miss' AND query_date >= ?
             GROUP BY title_key"
        );
        $stmt->execute([date('Y-m-d', time() - 7 * 86400)]);
        foreach ($stmt->fetchAll() as $r) {
            $trend[$r['title_key']] = (int) $r['n'];
        }

        // Priority score — the spec names the factors but no weights;
        // these v1 weights are ours (see api/README.md): repeat demand
        // first, then trend, then editorial value and checkability.
        //   score = 2*miss_count + 3*distinct_days + 1.5*trend_7d
        //           + 2*editorial_value + 1*checkability(0..2, or 0 if NULL)
        $scored = [];
        foreach ($rows as $r) {
            $t7 = $trend[$r['normalised_q']] ?? 0;
            $score = 2.0 * (int) $r['miss_count']
                + 3.0 * (int) $r['distinct_query_days']
                + 1.5 * $t7
                + 2.0 * (int) $r['editorial_value']
                + 1.0 * ($r['checkability'] === null ? 0 : (int) $r['checkability']);
            $scored[] = [
                'id' => (int) $r['id'],
                'query' => $r['normalised_q'],
                'first_seen' => $r['first_seen'],
                'last_seen' => $r['last_seen'],
                'miss_count' => (int) $r['miss_count'],
                'distinct_query_days' => (int) $r['distinct_query_days'],
                'trend_7d' => $t7,
                'editorial_value' => (int) $r['editorial_value'],
                'checkability' => $r['checkability'] === null ? null : (int) $r['checkability'],
                'priority_score' => round($score, 2),
            ];
        }
        usort($scored, function ($a, $b) {
            return $b['priority_score'] <=> $a['priority_score'];
        });
        $top = array_slice($scored, 0, $limit);

        // Persist the ranking just used (best effort — a failed write-back
        // must not fail the export).
        try {
            $upd = $pdo->prepare(
                'UPDATE miss_queue SET trend_7d = ?, priority_score = ? WHERE id = ?'
            );
            foreach ($top as $r) {
                $upd->execute([$r['trend_7d'], $r['priority_score'], $r['id']]);
            }
        } catch (PDOException $e) {
            error_log('export queue write-back: ' . $e->getMessage());
        }

        ab_json([
            'mode' => 'queue',
            'generated_at' => date('Y-m-d H:i:s'),
            'waiting_total' => count($scored),
            'items' => $top,
        ]);
    }

    if (isset($_GET['from']) || isset($_GET['to'])) {
        // Range roll-up (Monday's digest): per-day totals + range totals.
        $from = $_GET['from'] ?? null;
        $to = $_GET['to'] ?? null;
        if (!ab_valid_date($from) || !ab_valid_date($to) || $from > $to) {
            ab_fail(400, 'bad range');
        }
        $days = [];
        $tq = 0;
        $th = 0;
        $tm = 0;
        $cursor = new DateTimeImmutable($from);
        $end = new DateTimeImmutable($to);
        while ($cursor <= $end) {
            $day = ab_day($pdo, $cursor->format('Y-m-d'));
            $days[] = [
                'date' => $day['date'],
                'queries' => $day['totals']['queries'],
                'hits' => $day['totals']['hits'],
                'misses' => $day['totals']['misses'],
                'miss_rate' => $day['totals']['miss_rate'],
            ];
            $tq += $day['totals']['queries'];
            $th += $day['totals']['hits'];
            $tm += $day['totals']['misses'];
            $cursor = $cursor->modify('+1 day');
        }
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM miss_queue WHERE DATE(published_at) BETWEEN ? AND ?'
        );
        $stmt->execute([$from, $to]);
        ab_json([
            'mode' => 'range',
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'totals' => [
                'queries' => $tq,
                'hits' => $th,
                'misses' => $tm,
                'miss_rate' => $tq > 0 ? round($tm / $tq, 4) : null,
                'books_published' => (int) $stmt->fetchColumn(),
            ],
        ]);
    }

    // Default: one day's digest (default date = yesterday, config tz).
    $date = $_GET['date'] ?? date('Y-m-d', time() - 86400);
    if (!ab_valid_date($date)) {
        ab_fail(400, 'bad date');
    }
    $out = ab_day($pdo, $date);
    $prior = ab_prior_miss_rate($pdo, $date);
    $out['miss_rate_prior_7d'] = $prior;
    $out['miss_rate_delta_vs_prior_7d'] = ($prior !== null && $out['totals']['miss_rate'] !== null)
        ? round($out['totals']['miss_rate'] - $prior, 4)
        : null;
    ab_json($out);
} catch (PDOException $e) {
    error_log('export: ' . $e->getMessage());
    ab_fail(500, 'internal');
}
