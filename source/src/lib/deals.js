// Deal visibility rules, applied at build time (the site rebuilds daily).
import dealsData from '../data/deals.json';

const STALE_DAYS = 10;

// Today's date in Pacific time, as YYYY-MM-DD.
export function todayPT(now = new Date()) {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Los_Angeles' }).format(now);
}

function daysBetween(a, b) {
  return Math.round((Date.parse(b) - Date.parse(a)) / 86400000);
}

// A deal shows if it has not reached its last day yet (the daily build runs
// late evening Pacific, so the deal is visible through its final day), and,
// when it has no end date, if it was checked within STALE_DAYS.
export function activeDeals(now = new Date()) {
  const today = todayPT(now);
  return dealsData.deals
    .filter((d) => (d.ends ? d.ends > today : daysBetween(d.checked_date, today) <= STALE_DAYS))
    .sort((a, b) => (a.ends || '9999') < (b.ends || '9999') ? -1 : 1);
}

export function fmtDate(iso) {
  if (!iso) return '';
  const [y, m, d] = iso.split('-').map(Number);
  return new Date(Date.UTC(y, m - 1, d)).toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
}
