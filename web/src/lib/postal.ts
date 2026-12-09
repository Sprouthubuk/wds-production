/**
 * The free postal entry deadline, worded the same everywhere (competition page, Free Postal Entry page, FAQs,
 * terms). Postal entries must be RECEIVED before the competition closes: the same deadline as online entries
 * (free entry no less favourable than paid), unless an admin set an earlier one (postalClosesAtCustom).
 * The API's emails use the same sentences (Competition::POSTAL_PARITY_RULE, postalDeadlineSentence()).
 */

/** Free postal entry is for paid competitions only (free ones are entered online, one per verified account). */
export const hasPostalRoute = (c: { ticketPrice: number; postalEntryEnabled?: boolean }): boolean => c.ticketPrice > 0 && c.postalEntryEnabled !== false;

/** The general rule, for pages that aren't about one competition. */
export const POSTAL_RULE = 'Postal entries must be received before the closing date and time shown on the competition page. This is the same deadline as online entries.';

/**
 * What a postal entry must include and how it's sent: the terms (clause "How to enter") and the Free Postal Entry
 * page use these same words. An email address is required: it identifies the entrant and gets the ticket numbers.
 */
export const POSTAL_HOW = 'To enter by post, send a postcard, or a letter in a stamped envelope, by ordinary first or second class post to:';
export const POSTAL_INCLUDE = 'Include your full name, postal address, date of birth, email address (and phone number, if you have one), and the name of the competition you are entering. No purchase, recorded delivery or premium-rate service is needed.';
export const POSTAL_RULES = [
  'One entry per postcard or envelope. Envelopes containing more than one entry count as one entry.',
  "Hand-delivered, bulk, mass-produced or third-party entries (entries sent on someone else's behalf) aren't accepted.",
  'If a competition has a maximum number of entries per person, paid and postal entries count towards the same limit.',
  'Entries must be received before the closing date and time shown on the competition. This is the same deadline as online entries.',
  "We'll confirm valid postal entries and your ticket numbers by email.",
];

/** One limit for paid and postal entries together: there is no separate limit on free entries. */
export const POSTAL_LIMIT = 'If a competition has a maximum number of entries per person, paid and postal entries count towards the same limit.';

/**
 * The free postal entry instructions (Meta RMG: as prominent as paid entry, and no less favourable), word for word
 * the same on the competition page's "Free postal entry" tab and the Free Postal Entry page
 * (components/PostalEntryInstructions.astro). The address comes from Settings. An email address is required
 * (it identifies the entrant and gets the ticket numbers), as in the terms (POSTAL_INCLUDE).
 */
export const POSTAL_ENTRY = {
  intro: 'Enter this competition for free by post. Postal entries go into the same draw with the same chance of winning as online entries.',
  introAll: 'Enter any of our paid competitions for free by post. Postal entries go into the same draw with the same chance of winning as online entries.',
  sendTo: 'Send your entry to:',
  post: 'By Royal Mail first or second class post. Hand-delivered entries are not accepted.',
  include: ['The competition name', 'Your full name and full postal address', 'Your date of birth', 'Your email address (and phone number, if you have one)'],
  onePer: 'One entry per envelope.',
  deadline: 'Closing deadline: your entry must arrive before the competition closes, at the same closing date and time as online entries.',
  limit: POSTAL_LIMIT,
};

/** "Tuesday 22 December 2026, 7:00pm", in UK time (whatever the server's own timezone). Same as Competition::ukDeadline(). */
export function ukDateTime(iso: string): string {
  const d = new Date(iso);
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat('en-GB', { timeZone: 'Europe/London', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true })
      .formatToParts(d).map((p) => [p.type, p.value]),
  );
  return `${parts.weekday} ${parts.day} ${parts.month} ${parts.year}, ${parts.hour}:${parts.minute}${String(parts.dayPeriod).toLowerCase().replace(/\./g, '')}`;
}

/**
 * Christmas post is slow: a plain warning when the postal deadline falls between 1 December and
 * 10 January (UK time), shown next to the deadline. Null the rest of the year.
 */
export function seasonalPostNote(c: HasPostalClose): string | null {
  if (!c.postalClosesAt) return null;
  const parts = new Intl.DateTimeFormat('en-GB', { timeZone: 'Europe/London', month: 'numeric', day: 'numeric' }).formatToParts(new Date(c.postalClosesAt));
  const m = Number(parts.find((p) => p.type === 'month')?.value);
  const d = Number(parts.find((p) => p.type === 'day')?.value);
  return m === 12 || (m === 1 && d <= 10)
    ? 'Christmas post is slow, so post your entry early. Proof of posting is not proof of receipt.'
    : null;
}

interface HasPostalClose { postalClosesAt: string | null; postalClosesAtCustom?: string | null; closesAt?: string | null }

/** Postal entries close when the competition closes (the default), not at an earlier time of their own. */
export function postalClosesWithCompetition(c: HasPostalClose): boolean {
  if (!c.postalClosesAtCustom) return true;
  return !!c.closesAt && new Date(c.postalClosesAtCustom).getTime() >= new Date(c.closesAt).getTime();
}

/** The exact deadline ("Tuesday 22 December 2026, 7:00pm"), or null when there's no closing time. */
export function postalBy(c: HasPostalClose): string | null {
  return c.postalClosesAt ? ukDateTime(c.postalClosesAt) : null;
}

/** The rule, then "It closes Thursday 24 December 2026, 7:00pm (UK time)." (or an earlier postal deadline of its own). */
export function postalDeadlineSentence(c: HasPostalClose): string {
  const by = postalBy(c);
  if (!by) return POSTAL_RULE;
  return postalClosesWithCompetition(c)
    ? `${POSTAL_RULE} It closes ${by} (UK time).`
    : `Postal entries must be received by ${by} (UK time).`;
}
