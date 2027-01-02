// Affiliate link helpers (single source of truth).
// Libro.fm pays through Awin: merchant 25361, publisher 2918815. 10% on
// audiobooks and credit bundles, 30% on new memberships, 30-day window.
export const AWIN_LIBRO = 'https://www.awin1.com/cread.php?awinmid=25361&awinaffid=2918815';
export function libroAff(dest, clickref) {
  return `${AWIN_LIBRO}${clickref ? `&clickref=${encodeURIComponent(clickref)}` : ''}&ued=${encodeURIComponent(dest)}`;
}
export const libroSearch = (q) => `https://libro.fm/search?q=${encodeURIComponent(q)}`;
// Wrap any plain libro.fm link; leave everything else untouched.
export function affiliateize(url, clickref) {
  if (url && /^https?:\/\/(www\.)?libro\.fm\//.test(url)) return libroAff(url, clickref);
  return url;
}
