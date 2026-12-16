// @ts-check
import { defineConfig } from 'astro/config';

// Static output only — Hostinger shared hosting serves plain files.
// The one dynamic piece (query logging) lives separately on
// api.audiobooks.org (PHP + MySQL); see api/README.md.
export default defineConfig({
  site: 'https://www.audiobooks.org',
  output: 'static',
});
