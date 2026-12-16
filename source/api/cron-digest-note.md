# The 6 AM digest job — how it will call export.php (NOTE ONLY)

**Do not create this job yet.** Per spec v2 the daily digest starts at
launch, not before — there is no query data until the site is live, and
no cron for it exists (or should be created) as of this writing. This
file records exactly how the job will work so launch day is mechanical.

## The job (when Douglas gives the launch go)

- **When:** daily at **6:00 AM PT** (America/Los_Angeles) — Douglas's
  chosen time. Monday's run additionally pulls the 7-day roll-up.
- **What it does:**
  1. Fetch yesterday's digest:
     `GET https://api.audiobooks.org/export` (no `date` param = yesterday,
     PT) with header `Authorization: Bearer <export token>`.
  2. On Mondays only, also fetch the roll-up:
     `GET https://api.audiobooks.org/export?from=<last Monday>&to=<yesterday>`.
  3. Compose the one-screen digest (spec v2 format) from the JSON:
     totals + miss rate with `miss_rate_delta_vs_prior_7d`, unique titles,
     top hits, top misses, queue state, narration split, top pages.
     Lead with escalation when present: miss-rate jump or a queue growing
     faster than the batch clears it.
  4. A `zero_day: true` response still produces the one-liner
     "no queries yesterday — logging is live."
- **Token handling:** the token lives in the agent job's secret store /
  environment — the same value as `export_token` in the server-side
  `api/config.php`. It is never written into this repo, a cron command
  line visible in listings, or chat. Example call shape (token via env):

  ```sh
  curl -s -H "Authorization: Bearer $AB_EXPORT_TOKEN" \
       "https://api.audiobooks.org/export" 
  curl -s -H "Authorization: Bearer $AB_EXPORT_TOKEN" \
       "https://api.audiobooks.org/export?queue=1&limit=15"
  ```

- The **daily checking batch** (separate job/step, same morning flow)
  uses the second call above: `?queue=1` returns the miss queue in
  priority order; the batch works the top ~15 (the dial), checks them
  against the storefronts, appends book records to
  `src/data/books.json`, marks queue rows published (with
  `checked_slug` / `published_at`) in MySQL, and the next site build
  publishes the new price-check pages.

## URL mapping on Hostinger

The site code calls extension-less URLs (`/log-query`, `/export`); the
files are `log-query.php` / `export.php`. At deploy time, the api
subdomain's document root gets an `.htaccess` with:

```apache
RewriteEngine On
RewriteRule ^log-query$ log-query.php [L]
RewriteRule ^export$    export.php    [L]
# config.php / config.sample.php / common.php / schema.sql are code and
# data definitions, never web output:
<FilesMatch "^(config|common)\.php$|^config\.sample\.php$|\.sql$|\.md$">
  Require all denied
</FilesMatch>
```

(Exact access-control syntax to be confirmed against the plan's Apache
version at deploy; the invariant is: only the two endpoints are public.)
