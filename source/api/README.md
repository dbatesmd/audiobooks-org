# api.audiobooks.org — query-logging endpoint (IMPLEMENTED locally 2026-10-26 — not deployed)

The one dynamic piece of Audiobooks.org, per
`~/workspace/domain-dev/audiobooks-demand-pipeline-spec-v2.md`.
It lives on the `api.audiobooks.org` subdomain of Douglas's Hostinger
account, in its OWN document root, so a site deploy (rsync of `dist/`
into `public_html`) can never wipe it. Nothing here is deployed yet;
this file is the contract the PHP endpoint was built to.

## Implementation (2026-10-26)

| File | What it is |
|---|---|
| `log-query.php` | POST endpoint below. Validates + caps every field, re-normalises server-side (mirrors the client's `normalise()` in `src/pages/index.astro`), rate-limits, then writes queries + daily counters + miss-queue upsert in one transaction via PDO prepared statements. Answers 204. |
| `export.php` | GET endpoint below. Bearer-token auth (constant-time compare; refuses to run with an empty configured token). Modes: `?date=` one-day digest (default yesterday PT), `?from=&to=` range roll-up (Monday digest), `?queue=1[&limit=]` prioritised miss queue for the daily batch. |
| `common.php` | Config loader (fails closed), PDO factory, CORS, normalise, the daily-salted IP hash. |
| `config.sample.php` | Placeholders only: DB host/name/user/pass, export token, hash secret, timezone, rate limit, allowed origins. Copy to **`config.php`** on the server and fill in there — `config.php` is gitignored and must never be committed. |
| `schema.sql` | Idempotent DDL for `queries`, `daily_title_counters`, `miss_queue`, `rate_limits` (see "Data model" below). Run once at deploy. |
| `cron-digest-note.md` | How the 6 AM PT digest job will call `/export` at launch. **Note only — no cron exists or was created.** |

Decisions taken where the spec/contract left room (all deliberate):

- **Rate limiting is DB-based** (`rate_limits` table, fixed 1-minute
  window, default 30/min per IP hash) — a file-based limiter would race
  under Hostinger's multiple PHP workers. Over the limit the endpoint
  answers **429** (the one response besides 204/400/500); the
  fire-and-forget client ignores responses, so visitors never see it.
- **IPs: nothing stored with queries, ever.** The only IP-derived value
  anywhere is the rate-limit key: SHA-256 of `date | IP | secret` —
  salted with the calendar date, so hashes cannot be matched across
  days; the raw IP is never written; rows are pruned after 2 hours.
  Spec dedupe does NOT need IPs: `distinct_query_days` counts distinct
  days a *title* was missed, which the queue upsert tracks per title.
- **`page` is stored as path only** (query string/fragment stripped) —
  enough for "top source pages", nothing extraneous.
- **Invalid `narration` falls back to `both`** (the switch default)
  instead of dropping the log; malformed JSON, missing/empty `q`, an
  empty normalised form, or a malformed `matched` slug get a 400.
- **Timestamps are written by PHP** in the configured timezone
  (America/Los_Angeles), not by the DB server, so digest day boundaries
  are PT whatever the server's timezone is. The queue trend window is
  likewise computed from PHP dates, never `CURDATE()`.
- **Queue priority weights are ours** — spec v2 names the factors, not
  weights: `score = 2·miss_count + 3·distinct_query_days + 1.5·trend_7d
  + 2·editorial_value + 1·checkability(0–2, NULL counts 0)`,
  implemented in `export.php?queue=1`, which also writes the computed
  `trend_7d` / `priority_score` back to `miss_queue`.
- `export.php` is read-only except that queue-mode score write-back;
  a failed write-back never fails the export.
- The checking batch (not these endpoints) owns queue status
  transitions to `checking` / `published` (setting `checked_slug`,
  `published_at`, `editorial_value`, `checkability`).

Verified by careful re-read only: **no PHP binary exists on this dev
machine**, so `php -l` could not be run. Lint + a smoke test against a
scratch database are first steps at deploy time, before DNS points at
the subdomain.

## Stack

PHP (single endpoint script) + MySQL, both standard on Hostinger plans.
Marginal cost per logged query: ~$0 (one request + one row write).

## Endpoint contract

### POST /log-query  (called by the static site's price-check search)

Request JSON:

```json
{
  "q": "splintered harmony audiobook",
  "normalised": "splintered harmony",
  "matched": "a-court-of-splintered-harmony",
  "page": "/",
  "narration": "both"
}
```

- `q` — raw query text as typed.
- `normalised` — lowercase, punctuation stripped, the words
  "audiobook / audio book" removed.
- `matched` — the book slug on a hit, or `null` on a MISS.
- `page` — source page path.
- `narration` — the visitor's narration-switch setting at query time
  (`human` | `both` | `ai`).

Response: `204 No Content` (fire-and-forget; the site never blocks on it).

Rules:
- Anonymous and aggregate ONLY. No accounts, no names/emails, no
  persistent user identity, no IP storage beyond transient rate-limiting.
- Server re-validates and re-normalises; length-caps all fields.
- Rate-limited per client so bot floods cannot fill the table.

### GET /export?date=YYYY-MM-DD  (agent-only, token-protected)

Header: `Authorization: Bearer <token>` (token lives in hPanel/server
config, never in this repo or in chat).

Returns the day's aggregates as JSON for the daily digest + queue work:
total queries, hits, misses, miss rate, unique titles, top-5 hits,
top-5 misses with counts, queue state (added / checked & published /
backlog / oldest waiting), narration-switch split (Human/Both/AI %),
top source pages. Monday's digest adds the 7-day roll-up from the same
export over a range.

## Data model (MySQL — as built in `schema.sql`)

- `queries` — one row per query: id, ts, raw_q, normalised_q,
  matched_slug (NULL = miss), source_page, narration_setting.
  No IP column, in any form.
- `daily_title_counters` — per-day per-title counts backing the
  digest's top-5 lists: query_date, title_key (matched slug on a hit,
  normalised query on a miss), kind (hit/miss), display_q, query_count.
- `miss_queue` — one row per missed title: normalised_q, first_seen,
  last_seen, miss_count, distinct_query_days, last_miss_date, trend_7d,
  editorial_value, checkability, priority_score, status
  (queued → checking → published / dismissed), checked_slug and
  published_at (set by the checking batch).
- `rate_limits` — flood control only: daily-salted IP hash + 1-minute
  window + hit count. Nothing else, and rows are pruned after 2 hours.

Book record states (in `src/data/books.json`, published by rebuild):
`queried → queued → checking → published → refresh-due`.

## Digest job (starts at launch, not before)

A daily agent job reads yesterday's aggregates via the export and sends
Douglas a one-screen digest at **6:00 AM PT**: queries/hits/misses/miss
rate + 7-day trend, top hits, top misses, queue state, narration split,
top source pages. A zero-query day still gets a one-liner ("no queries
yesterday — logging is live"). Miss-rate jumps / queue growth lead the
digest. KPI targets: miss rate <25% launch month, <10% by month 3,
<5% steady state.
