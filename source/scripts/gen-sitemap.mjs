// Generates public/robots.txt and public/sitemap.xml before the Astro build.
// Routes mirror src/pages: home, bestsellers, free-books, unlimited,
// ai-audiobooks, awards, price-check index, and one page per book in
// src/data/books.json (same slugs as price-check/[slug].astro).
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const SITE = 'https://audiobooks.org';

const data = JSON.parse(readFileSync(join(root, 'src/data/books.json'), 'utf8'));
const slugs = data.books.map((b) => b.slug);

const routes = [
  '/',
  '/bestsellers.html',
  '/free-books/',
  '/unlimited/',
  '/ai-audiobooks/',
  '/awards/',
  '/gift-guide/',
  '/news/',
  '/deals/',
  '/about/',
  '/price-check/',
  ...slugs.map((s) => `/price-check/${s}/`),
];

const today = new Date().toISOString().slice(0, 10);
const urls = routes
  .map((r) => `  <url>\n    <loc>${SITE}${r}</loc>\n    <lastmod>${today}</lastmod>\n  </url>`)
  .join('\n');

const sitemap = `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n${urls}\n</urlset>\n`;
const robots = `User-agent: *\nAllow: /\n\nSitemap: ${SITE}/sitemap.xml\n`;

mkdirSync(join(root, 'public'), { recursive: true });
writeFileSync(join(root, 'public/sitemap.xml'), sitemap);
writeFileSync(join(root, 'public/robots.txt'), robots);
console.log(`gen-sitemap: wrote ${routes.length} URLs (${slugs.length} book pages)`);
