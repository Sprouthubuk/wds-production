import { sampleCompetitions } from './sample';

/** Preview data for the admin when API_URL isn't set. Keys are admin API paths. */
const now = Date.now();
const iso = (minsAgo: number) => new Date(now - minsAgo * 60_000).toISOString();
const bmw = sampleCompetitions[0];

const orders = [
  { id: 6, reference: 'WDS-7KQ2ZD', name: 'Dan Hughes', email: 'dan@example.com', competition: bmw.title, tickets: 10, total: 125, status: 'paid', channel: 'online', paymentMethod: 'card', createdAt: iso(4) },
  { id: 5, reference: 'WDS-P3M8RA', name: 'Sophie Clarke', email: 'sophie@example.com', competition: bmw.title, tickets: 3, total: 40, status: 'paid', channel: 'online', paymentMethod: 'card', createdAt: iso(19) },
  { id: 4, reference: 'WDS-B6TN1C', name: 'Ryan Patel', email: 'ryan@example.com', competition: bmw.title, tickets: 1, total: 14.95, status: 'pending', channel: 'online', paymentMethod: null, createdAt: iso(26) },
  { id: 3, reference: 'WDS-Q9HV4E', name: 'Tom Barker', email: 'tom@example.com', competition: bmw.title, tickets: 5, total: 69.95, status: 'paid', channel: 'event', paymentMethod: 'cash', createdAt: iso(140) },
  { id: 2, reference: 'WDS-L2WX8S', name: 'Kate Moss', email: 'kate@example.com', competition: bmw.title, tickets: 2, total: 29.9, status: 'failed', channel: 'online', paymentMethod: null, createdAt: iso(300) },
];

export const sampleAdmin: Record<string, unknown> = {
  '/environment': { data: { production: false, label: 'Staging' } },
  '/search': { data: { q: 'WDS-7KQ2ZD', orders: [{ id: 6, reference: 'WDS-7KQ2ZD', name: 'Dan Hughes', email: 'dan@example.com', status: 'paid', total: 125, createdAt: iso(4) }], customers: [], tickets: [] } },
  '/reports/summary': {
    data: {
      from: new Date(now - 29 * 864e5).toISOString().slice(0, 10), to: new Date(now).toISOString().slice(0, 10),
      sales: [{ competition: bmw.title, status: 'live', onlineTickets: 412, onlineRevenue: 5150, eventTickets: 38, eventRevenue: 475, postalEntries: 6, totalTickets: 456, totalRevenue: 5625 }],
      totals: { tickets: 456, revenue: 5625, postalAccepted: 6, postalRejected: 2 },
      eventTakings: [{ staff: 'Jason', paymentMethod: 'Card reader', orders: 9, tickets: 24, total: 300 }, { staff: 'Jason', paymentMethod: 'Cash', orders: 6, tickets: 14, total: 175 }],
      postalReasons: [{ reason: 'Received after the competition closed', count: 1 }, { reason: 'Entrant under 18', count: 1 }],
      marketingCustomers: 131,
      discounts: [{ code: 'LAUNCH10', type: '10%', orders: 18, discount: 31.5, revenue: 283.5, usedAllTime: 18, active: true }],
    },
  },
  '/dashboard': {
    data: {
      kpis: { revenueToday: 1284.5, ordersToday: 31, revenue7Days: 5214.4, revenueMonth: 6951.75, ticketsToday: 104, newCustomers7Days: 38, newCustomersToday: 6, averageOrderMonth: 22.43 },
      daily: Array.from({ length: 30 }, (_, i) => ({ day: new Date(now - (29 - i) * 86_400_000).toISOString().slice(0, 10), revenue: i < 16 ? 0 : [180, 240, 210, 395, 300, 520, 610, 450, 380, 700, 655, 820, 905, 1284.5][i - 16], orders: i < 16 ? 0 : [5, 7, 6, 10, 8, 13, 15, 11, 10, 17, 16, 20, 22, 31][i - 16] })),
      live: [{ id: bmw.id, title: bmw.title, image: bmw.images[0]?.src ?? null, sold: bmw.ticketsSold, total: bmw.totalTickets, revenue: 6951.75, closesAt: bmw.closesAt ?? null, drawAt: bmw.drawAt, drawMethod: 'Verity (drand)' }],
      attention: [{ key: 'stale-pending', title: 'Payments pending over 15 minutes', count: 1, href: '/admin/orders?status=pending', items: [{ label: 'WDS-B6TN1C', detail: '£14.95 · started 26 minutes ago', href: '/admin/orders/4', at: iso(26) }] }],
      recentOrders: orders.map((o) => ({ ...o, refundNeeded: false })),
    },
  },
  '/competitions': { data: sampleCompetitions.map((c) => ({ ...c, status: c.status })) },
  '/orders': { data: orders, total: orders.length, current_page: 1, last_page: 1 },
  '/customers': {
    data: [
      { id: 11, name: 'Dan Hughes', email: 'dan@example.com', phone: '07700 900123', role: 'customer', tickets: 22, spent: 270, credit: 0, flags: [], joinedAt: iso(9000) },
      { id: 12, name: 'Sophie Clarke', email: 'sophie@example.com', phone: '07700 900456', role: 'customer', tickets: 6, spent: 80, credit: 5, flags: [], joinedAt: iso(7000) },
      { id: 13, name: 'Lee Grant', email: 'lee@example.com', phone: null, role: 'customer', tickets: 3, spent: 40, credit: 0, flags: ['on break'], joinedAt: iso(5000) },
      { id: 1, name: 'Jason Wood', email: 'jason@example.com', phone: null, role: 'admin', tickets: 0, spent: 0, credit: 0, flags: [], joinedAt: iso(20000) },
    ], total: 4, current_page: 1, last_page: 1,
  },
  '/entrants': {
    summary: { entrants: 3, freeOnly: 1, freeAndPaidOnline: 1, freeAndPaidPostalOnly: 0, multiplePaid: 1, paidPostalOnly: 0, paidOnlineAndPostal: 1, paidNeverFree: 1 },
    competitions: [
      { id: 1, title: bmw.title, slug: bmw.slug, status: 'live', free: false, entrants: 2, online: 34, postal: 1, event: 0 },
      { id: 9, title: 'Bedside engine table', slug: 'bedside-engine-table', status: 'live', free: true, entrants: 2, online: 2, postal: 0, event: 0 },
    ],
    data: [
      { name: 'Dan Hughes', email: 'dan@example.com', phone: '07700 900123', hasAccount: true, userId: 11, marketing: true, tickets: 23, spent: 270, firstAt: iso(9000), lastAt: iso(60), competitions: { 1: { online: 22, postal: 0, event: 0 }, 9: { online: 1, postal: 0, event: 0 } } },
      { name: 'Gary Smith', email: 'gary@example.com', phone: null, hasAccount: false, userId: null, marketing: false, tickets: 13, spent: 120, firstAt: iso(3000), lastAt: iso(1440), competitions: { 1: { online: 12, postal: 1, event: 0 } } },
      { name: 'Amy Jones', email: 'amy@example.com', phone: null, hasAccount: true, userId: 14, marketing: false, tickets: 1, spent: 0, firstAt: iso(2000), lastAt: iso(2000), competitions: { 9: { online: 1, postal: 0, event: 0 } } },
    ],
    meta: { total: 3, perPage: 50, currentPage: 1, lastPage: 1 },
  },
  '/verifications': [{ id: 1, user_id: 13, status: 'to_review', created_at: iso(60), user: { id: 13, name: 'Lee Grant', email: 'lee@example.com' } }],
  '/postal': {
    data: [
      { id: 3, competition: bmw.title, name: 'Gary Smith', email: 'gary@example.com', receivedOn: iso(1440).slice(0, 10), status: 'allocated', reason: null, ticket: '0462' },
      { id: 2, competition: bmw.title, name: 'Amy Jones', email: 'amy@example.com', receivedOn: iso(2880).slice(0, 10), status: 'rejected', reason: 'Entrant under 18', ticket: null },
    ], total: 2, current_page: 1, last_page: 1,
  },
  '/draws': [],
  '/winners': [{ id: 1, display_name: 'Mark Robinson', prize: 'Alpina D3 Coupé', image: '/images/winner-mark-robinson.jpg', verification: 'approved', handover: 'delivered', show_on_site: true, drawn_at: null, competition: null }],
  '/promotions': [{ id: 1, code: 'XMAS10', type: 'percent', value: 10, competition_id: null, usage_limit: 200, times_used: 37, expires_at: '2026-12-20T23:59:00Z', active: true }],
  '/settings': { data: {
    tradingName: 'WDS Competitions', legalName: 'WDS Originals Limited', companyNumber: '13330886',
    registeredOffice: 'Knoll House, Knoll Road, Camberley, Surrey, GU15 3SY', supportEmail: 'sales@wdsoriginals.com',
    postalEntryAddress: ['WDS Originals Ltd', 'WDS Competitions – Free Entry', 'Knoll House', 'Knoll Road', 'Camberley', 'Surrey', 'GU15 3SY', 'United Kingdom'], drawsInstagram: 'wds_competitions',
    socials: [{ label: 'Instagram @wds_competitions', url: 'https://www.instagram.com/wds_competitions/' }], youtubeUrl: 'https://youtube.com/@wdsoriginals',
  } },
  '/event-sales/competitions': { data: sampleCompetitions },
  '/event-sales/summary': { data: { orders: 4, cash: 69.95, card: 125 } },
};
