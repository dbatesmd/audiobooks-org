// Search list for the price-check boxes, fetched on demand instead of being
// inlined into every page (keeps each page ~15 KB lighter).
import data from '../data/books.json';
export function GET() {
  const entries = data.books.flatMap((b) => [[b.title, b.slug], ...((b.search_aliases || []).map((a) => [a, b.slug]))]);
  return new Response(JSON.stringify(entries), { headers: { 'Content-Type': 'application/json' } });
}
