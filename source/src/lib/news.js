import newsData from '../data/news.json';
export const sections = newsData.sections;
// Newest dated items across every section, for the homepage.
// The Deals section is skipped: the homepage has its own Deals block.
export function latestNews(n = 3, skip = ['Deals & Price Drops']) {
  return sections
    .flatMap((s) => s.items.map((i) => ({ ...i, section: s.title })))
    .filter((i) => i.date && !skip.includes(i.section))
    .sort((a, b) => (a.date < b.date ? 1 : a.date > b.date ? -1 : 0))
    .slice(0, n)
    .map((i) => ({ ...i, short_html: i.multi ? (i.summary_html.match(/<p[^>]*>([\s\S]*?)<\/p>/) || [, ''])[1] : i.summary_html }));
}
