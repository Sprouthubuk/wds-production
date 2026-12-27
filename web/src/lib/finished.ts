import type { Competition } from './types';

/**
 * Closed and drawn competitions (Dec 2026): never shown as live. Finished = status "closed" or "drawn", or the
 * closing time has passed (belt and braces: the status can lag a minute behind the close). Checkout refuses
 * them anyway; this is what the site shows. A draft seen through a preview link is never finished.
 */
type Finishable = Pick<Competition, 'status' | 'closesAt'> & { preview?: boolean };

export function isFinished(c: Finishable, now = Date.now()): boolean {
  if (c.preview) return false;
  if (c.status === 'closed' || c.status === 'drawn') return true;
  return !!c.closesAt && Date.parse(c.closesAt) <= now;
}

/**
 * "drawn" once the API sends a published result (the draw, and the winner once announced); otherwise "closed".
 * A drawn competition whose result isn't published yet reads as closed: nobody hears of a draw before the reveal.
 */
export const resultPhase = (c: Pick<Competition, 'result'>): 'drawn' | 'closed' => (c.result ? 'drawn' : 'closed');

/** The chip, badge and button wording: "Drawn" or "Entries closed". */
export const finishedLabel = (c: Pick<Competition, 'result'>): string => (resultPhase(c) === 'drawn' ? 'Drawn' : 'Entries closed');

/** First name and the surname's initial ("Kieran S."), never a full surname, whatever the name looks like. */
export function shortName(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  const first = parts.shift() ?? '';
  const last = parts.pop();
  return last ? `${first} ${last.replace(/\.$/, '').charAt(0).toUpperCase()}.` : first;
}

/** "#0104" */
export const ticketLabel = (t: string): string => `#${t.replace(/^#/, '')}`;

/** "24 December 2026" (UK) */
export const ukDay = (iso: string): string =>
  new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Europe/London' });

/** "24 December 2026 at 7:30pm" (UK) */
export function ukDayTime(iso: string): string {
  const d = new Date(iso);
  const time = d.toLocaleTimeString('en-GB', { hour: 'numeric', minute: '2-digit', hour12: true, timeZone: 'Europe/London' }).replace(/\s/g, '').toLowerCase();
  return `${ukDay(iso)} at ${time}`;
}

/** The winner line: "Winner: Kieran S. · Ticket #0104 · Drawn live 24 December 2026", or null (no winner to show). */
export function winnerLine(c: Pick<Competition, 'result' | 'drawAt'>): string | null {
  const r = c.result;
  if (!r?.winner) return null;
  const when = r.drawnAt ?? c.drawAt;
  return [`Winner: ${shortName(r.winner)}`, r.ticket ? `Ticket ${ticketLabel(r.ticket)}` : null, when ? `Drawn live ${ukDay(when)}` : null].filter(Boolean).join(' · ');
}

/** Live and coming soon first (in the API's order), then finished ones, latest draw first. */
export function sortForListing<T extends Finishable & Pick<Competition, 'drawAt'>>(list: T[], now = Date.now()): T[] {
  const active = list.filter((c) => !isFinished(c, now));
  const done = list.filter((c) => isFinished(c, now)).sort((a, b) => (Date.parse(b.drawAt) || 0) - (Date.parse(a.drawAt) || 0));
  return [...active, ...done];
}

/** Nothing live or coming soon: the home page features the most recent drawn competition (a published result first). */
export function latestFinished<T extends Finishable & Pick<Competition, 'drawAt' | 'result'>>(list: T[], now = Date.now()): T | undefined {
  const done = sortForListing(list, now).filter((c) => isFinished(c, now));
  return done.find((c) => c.result) ?? done[0];
}

/**
 * The basket's check (POST /basket/quote) for one line: a closed, drawn or withdrawn competition can't be bought,
 * so the line is shown as unavailable with Remove. Coming soon stays in the basket, marked "not open yet".
 */
export function basketLineIssue(q: { open: boolean; state?: string; message: string | null }, title: string): { unavailable: boolean; text: string } | null {
  if (q.open) return null;
  if (q.state === 'closed') return { unavailable: true, text: `Entries have closed for ${title}, so it can no longer be entered. Remove it to continue.` };
  if (q.state === 'unavailable') return { unavailable: true, text: `${title} is no longer available. Remove it to continue.` };
  return { unavailable: false, text: q.message ?? 'This competition is not open for entries.' };
}
