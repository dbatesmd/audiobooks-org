# Audiobooks.org — site project

Static Astro site for Audiobooks.org, hosted on Hostinger (Douglas's
account). Scaffolded 2026-10-26 from the approved design (mockup v7)
and the build plan in `~/workspace/domain-dev/`. **Not deployed.**

## Architecture

- **Astro, static output only** (`output: 'static'`). The build emits
  plain HTML/CSS/JS into `dist/`; Hostinger serves files, nothing more.
- **One template + one data record per book.** All book data lives in
  `src/data/books.json`; price-check pages are generated from it at
  build time, one URL per book (`/price-check/<slug>/`). No page is
  hand-written per book.
- **The one dynamic piece is separate:** price-check query logging runs
  on `api.audiobooks.org` (PHP + MySQL on the same Hostinger account,
  own document root). Contract + data model: `api/README.md`
  (spec: `audiobooks-demand-pipeline-spec-v2.md` in domain-dev).
- **Design (locked at mockup v7):** Guidebook voice; nav with News
  first; navy "Latest" ticker; thin centred Human|Both|AI narration
  switch with orange selected border; news river in the wide left
  column; Free/Cheap/Unlimited stacked in the narrow right rail
  (recurs on every page). Free Books page uses the C voice
  (free-first, Libby-led) inside the same chrome.

## Layout of this repo

```
astro.config.mjs            static output, site URL
src/layouts/BaseLayout.astro  nav + narration switch + ticker + footer + global CSS
src/components/
  NarrationSwitch.astro     3-state filter; remembered via localStorage;
                            filters [data-narration] cards on the page
  NarrationBadge.astro      "Narrated by: Human / AI virtual voice" badge
                            (renders nothing for unknown — never guess)
  BucketsRail.astro         Free / Cheap / Unlimited right rail
src/data/books.json         ALL book records (see below)
src/data/charts.json        the five bestseller charts (dated snapshot —
                            see "Live-site port" below)
src/data/platforms.json     paid-platform comparison (7 live-site
                            platforms + Spotify on verified facts)
src/data/free-sources.json  free-sources directory (groups, pro tip,
                            submission CTA) for the Free Books page
src/pages/
  index.astro               homepage: hero, newest audiobooks, chart
                            headlines, price-check search (miss = work
                            order, logged), AI block, industry news
                            river, rail
  bestsellers.astro         the five charts, rendered from charts.json
                            with the narration switch + AI badge applied
  unlimited.astro           plan comparison from platforms.json
                            (at-a-glance table + per-platform detail +
                            the Spotify hours math)
  price-check/index.astro   every title, one link each
  price-check/[slug].astro  per-book page: verdict area, price table,
                            checked date, narration badge, editions kept
                            separate, honest "not checked yet" state,
                            in-section search → navigates to next book URL
  free-books.astro          C-voice Free Books landing page: 3-step
                            start, verified-free titles, and the full
                            free-sources directory from
                            free-sources.json
  ai-audiobooks.astro       the AI-narrated catalogue (/ai-audiobooks/):
                            free group (Microsoft AI, Internet Archive)
                            and paid group (Audible; ElevenLabs / Virtual
                            Voice), voice engine flagged per title,
                            curation stance, submission CTA — rendered
                            from the `ai` records in books.json
api/README.md               endpoint contract for the PHP/MySQL logger
```

## books.json — how it's updated

Consolidated 2026-10-26 from the launch seed lists
(`~/workspace/domain-dev/audiobooks-launch-seed-list-v1..v11` +
addenda). Field rules, no exceptions:

- `narration_type`: `human` | `ai` | `unknown`. **Never guess** —
  `unknown` (and `narrator: null`) wherever the seed files did not
  verify a narrator.
- `voice_engine`: for `ai` records, the synthetic-voice engine as
  flagged by the source (e.g. `ElevenLabs`, `Amazon Virtual Voice`,
  `Microsoft neural TTS`); `null` for human/unknown records and
  wherever the engine is not shown per title. The live AI page states
  its curation rule (free picks: Microsoft neural TTS; paid picks:
  ElevenLabs / Virtual Voice) but that rule is NOT a per-title value —
  never copy it onto a record as if it were one.
- `length_hours`: number, or `null` where the seed files say
  "to check". Single-source leads and conflicting figures are NOT
  entered as lengths; they are described in `notes` instead (e.g.
  The Hollow's 12h vs 8h36 conflict; ACOTAR 6's Kobo placeholder trap).
- `spotify_included`: `true` | `false` | `null`. `null` = to check.
  List membership (Spotify Editors' picks, retailer links) is never
  treated as Premium-inclusion proof.
- `prices`: per-store objects only where a seed file verified a price
  AND dated it (currently: Kobo pre-order prices for ACOTAR 6 and
  The Hollow, checked 2026-10-24, flagged "re-check at release").
  **Audible never carries a hard-coded cash price** — its row is
  always "1 credit / check price" (Amazon permits displayed prices
  only via API/feeds with a timestamp).
- `genre` / `asin` / `links`: catalogue fields added with the AI port
  (2026-10-26). `genre` is the shelf category as listed by the source
  (paid AI titles; `null` elsewhere). `asin` is an Audible ASIN where
  the source gave one, else `null`. `links` holds verified outbound
  URLs keyed by destination (`internet_archive`, `audible` — the
  Audible URL is the standard product URL built from the ASIN). The
  Amazon Associates tag observed on the live site's Audible links is
  **`audiobooksorg`**, recorded in books.json's `affiliate_tag_note`
  exactly as observed; no tag is appended to generated links until
  the Associates wiring is confirmed at launch (never invent a
  fuller form).
- `checked_date`: the date the record's verified fields were checked.
- `verdict`: one-line verdict, or `null` (page then shows the honest
  in-queue state instead).
- Editions: a book with multiple audio editions (ACOTAR 6: standard
  Recorded Books + GraphicAudio dramatized) carries an `editions`
  array — editions are rendered as separate blocks, never merged.

Update flow: agent checking batch verifies fields against store /
publisher sources → edits `books.json` → `npm run build` → deploy.
Refresh tiers: deal prices weekly/by deal end, new releases monthly,
backlist quarterly; every page shows its checked date.

## Build

```bash
npm install
npm run build     # → dist/
npm run preview   # local preview of the built site
```

## Deploy outline (Hostinger — per build plan v1; NOT yet performed)

1. CI (GitHub Action) runs `npm run build` on push.
2. rsync `dist/` → Hostinger `public_html` over SSH (FTP deploy, or
   hPanel Git deployment of a deploy branch, as fallbacks — the route
   depends on which Hostinger plan the account is on).
3. The rsync EXCLUDES the api area: `api.audiobooks.org` has its own
   document root and is deployed separately, so a site deploy can
   never wipe the query logger or its data.
4. Domain + www pointed at Hostinger; free SSL via hPanel.
5. Post-launch agent jobs (not before): daily checking batch
   (~15 books/day), price-refresh tiers, 6:00 AM PT query digest.

## Live-site port (2026-10-26)

Content ported from the previous live site (audit:
`~/workspace/domain-dev/audiobooks-existing-site-audit-v1.md`):

- **Charts** → `src/data/charts.json` + `/bestsellers/`. A dated
  **snapshot (2026-10-26)**, labelled as such on the page, pending the
  daily chart pipeline — the pipeline regenerates this file; nothing
  may present the snapshot as live after its date. 48 entries across
  the five charts; the Audible/PopVortex chart keeps its true ranks
  (2 and 8 were not visible in extraction — gaps are noted in the
  data, never renumbered or filled). The stale May-2026 snapshots from
  the old paid-platforms page were dropped, not ported.
- **Platform comparison** → `src/data/platforms.json` + `/unlimited/`.
  The seven live-site platforms (their published figures are labelled
  undated and need re-verification before launch) **plus Spotify** on
  our verified facts (Premium 15 hrs/mo; Access $9.99 — spotify.com,
  checked 2026-10-22). The old site's claim that Spotify's 15 hours
  are a **free-tier** benefit was wrong and is used nowhere; its
  "500,000+ titles indexed" homepage claim was also dropped.
- **Free-sources directory** → `src/data/free-sources.json`, rendered
  on `/free-books/`. 8 of the 9 readable listings ported (the ninth
  was the incorrect Spotify entry). The third group
  (Podcast-style & serialized) was **filled 2026-10-26** from the
  browser extraction of the rendered live page: Scribl (formerly
  Podiobooks) and Internet Archive — Audio Books & Poetry.
- **AI-narrated catalogue → PORTED 2026-10-26** → 10 `ai` records in
  `books.json` + the `/ai-audiobooks/` page. The live AI page's
  listings are JS-rendered and defeated text fetch (checked twice;
  the audit hit the same wall), but a browser read of the fully
  rendered page extracted them in full — raw extraction saved at
  `~/workspace/domain-dev/audiobooks-ai-catalogue-extraction-2026-10-26.md`.
  Free group (5): Project Gutenberg Open Audiobook Collection classics,
  voice engine `Microsoft AI`, free via Internet Archive. Paid group
  (5): Audible titles with per-title engines (`Virtual Voice`,
  `ElevenLabs`) and ASINs — no dollar prices anywhere (Audible row
  stays "1 credit / check price"). Dracula exists as TWO records —
  `dracula-audible-original` (human, full-cast) and
  `dracula-ai-microsoft` (AI edition) — cross-noted, never merged.
  AI lengths are the live page's listed figures: approximate ("~") on
  9 of 10 and flagged as such in each record's `notes` (the stated
  exception to the exact-only length rule — the source is Douglas's
  own published listing, checked 2026-10-26); Innocence Lost's
  9 hrs 33 mins was listed exactly and is stored as 9.55.

## Status / gaps

- Affiliate IDs (Amazon Associates, CJ/Chirp, Libro.fm/Awin) are wired
  in only after the site is live and Douglas creates the accounts —
  outbound links are placeholders until then. One exception on
  record: the live site's Audible links carry the Associates tag
  `audiobooksorg` (observed 2026-10-26); it is recorded in
  books.json/README but not yet appended to generated links. Spotify
  has no verified first-party affiliate route (editorial listing,
  $0 assumed).
- The api endpoint is implemented locally (`api/`: log-query.php,
  export.php, schema.sql, config template — see `api/README.md`) but
  NOT deployed: no config.php, database, or subdomain exists yet, and
  the PHP is unlinted (no PHP binary on the dev machine).
- News items on the homepage are the three verified launch items
  (ACOTAR midnight parties, Spotify global expansion, Audible AI);
  the guides section is not yet written.
