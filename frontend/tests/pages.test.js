import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { installFakeDocument } from './helpers/fake-dom.js';
import { byTag, byText } from './helpers/query.js';
import { createElement } from '../src/core/vdom/vdom.js';
import { h } from '../src/core/vdom/vdom.js';
import { TraderPage } from '../src/pages/traderPage.js';
import { RosterPage } from '../src/pages/rosterPage.js';
import { GladiatorPage } from '../src/pages/gladiatorPage.js';
import { SchoolPage } from '../src/pages/schoolPage.js';
import { AppLayout } from '../src/components/layout.js';

beforeEach(() => {
  installFakeDocument();
});

const ready = (data) => ({ status: 'ready', data, error: null });
const traits = { strength: 'strong', agility: 'weak', accuracy: 'average', endurance: 'exceptional' };
const gladiatorClass = { id: 'murmillo', name: 'Murmillo', role: 'Defensive specialist.' };
const school = {
  owner: { username: 'Spartacus' },
  createdAt: '2026-12-08T10:00:00+00:00',
  balance: 1000,
  currency: 'denarii',
  barracks: { capacity: 4, occupied: 1 },
  buildings: [
    { type: 'barracks', name: 'Barracks', level: 1 },
    { type: 'massage_room', name: 'Massage room', level: 1 },
    { type: 'slave_trader', name: 'Slave trader', level: 1 },
  ],
};
const noPurchase = { pendingOfferId: null, message: null, error: null };

function traderPage(offers, purchaseState = noPurchase, onBuy = () => {}) {
  return createElement(TraderPage({
    traderState: ready({ batchStartedAt: '2026-12-08T09:00:00Z', nextBatchAt: '2026-12-08T12:00:00Z', offers }),
    schoolState: ready(school),
    purchaseState,
    onRetry: () => {},
    onBuy,
  }));
}

const offer = (id, overrides = {}) => ({
  id, name: `Offer${id}`, class: gladiatorClass, traits, health: { max: 100 }, price: 300, sold: false, ...overrides,
});

test('trader shows offers with price, traits as words, and buy buttons', () => {
  const bought = [];
  const page = traderPage([offer(1), offer(2, { sold: true })], noPurchase, (id) => bought.push(id));

  const buttons = byTag(page, 'button');
  assert.equal(buttons.length, 2);
  assert.equal(buttons[0].textContent, 'Buy');
  assert.equal(buttons[0].disabled, false);
  assert.equal(buttons[1].textContent, 'Sold');
  assert.equal(buttons[1].disabled, true);
  assert.equal(byText(page, 'p', '300 denarii').length, 2);
  assert.equal(byText(page, 'p', '1,000 denarii').length, 1, 'balance');
  assert.equal(byText(page, 'dd', 'exceptional').length, 2);

  buttons[0].dispatch('click');
  assert.deepEqual(bought, [1]);
});

test('all buy buttons are disabled while a purchase is in progress', () => {
  const page = traderPage([offer(1), offer(2)], { pendingOfferId: 1, message: null, error: null });

  const buttons = byTag(page, 'button');
  assert.deepEqual(buttons.map((b) => b.textContent), ['Buying…', 'Buy']);
  assert.ok(buttons.every((b) => b.disabled));
});

test('trader shows the server error from a failed purchase', () => {
  const page = traderPage([offer(1)], { pendingOfferId: null, message: null, error: 'Your barracks are full.' });

  assert.equal(byText(page, 'div', 'Your barracks are full.').length, 1);
});

test('empty roster points to the slave trader', () => {
  const page = createElement(RosterPage({ rosterState: ready([]), schoolState: ready(school), onRetry: () => {} }));

  const links = byText(page, 'a', 'Visit the slave trader');
  assert.equal(links.length, 1);
  assert.equal(links[0].getAttribute('href'), '/school/trader');
});

test('roster lists gladiators linking to their pages', () => {
  const gladiators = [{ id: 5, name: 'Felix', class: gladiatorClass, traits, health: { current: 60, max: 100 } }];
  const page = createElement(RosterPage({ rosterState: ready(gladiators), schoolState: ready(school), onRetry: () => {} }));

  const link = byText(page, 'a', 'Felix')[0];
  assert.equal(link.getAttribute('href'), '/school/gladiators/5');
  assert.equal(byText(page, 'span', '60 / 100').length, 1);
});

test('gladiator page offers release and reports unknown ids', () => {
  const released = [];
  const felix = { id: 5, name: 'Felix', class: gladiatorClass, traits, health: { current: 100, max: 100 }, acquiredAt: '2026-12-08T10:00:00Z' };
  const props = {
    rosterState: ready([felix]),
    releaseState: { pendingId: null, error: null },
    onRetry: () => {},
    onRelease: (g) => released.push(g.id),
  };

  const page = createElement(GladiatorPage({ ...props, id: '5' }));
  byText(page, 'button', 'Release Felix')[0].dispatch('click');
  assert.deepEqual(released, [5]);

  const missing = createElement(GladiatorPage({ ...props, id: '6' }));
  assert.equal(byText(missing, 'h1', 'Gladiator not found').length, 1);
});

test('school overview links only to open buildings', () => {
  const page = createElement(SchoolPage({ schoolState: ready(school), onRetry: () => {} }));

  assert.equal(byText(page, 'a', 'View gladiators').length, 1);
  assert.equal(byText(page, 'a', 'Visit the trader').length, 1);
  assert.equal(byText(page, 'span', 'Not yet available').length, 1, 'massage room');
  assert.equal(byText(page, 'dd', '1 of 4 places').length, 1);
});

test('loading and error states', () => {
  const loading = createElement(SchoolPage({ schoolState: { status: 'loading', data: null, error: null }, onRetry: () => {} }));
  assert.equal(byText(loading, 'p', 'Loading your school').length, 1);

  let retried = false;
  const failed = createElement(SchoolPage({ schoolState: { status: 'error', data: null, error: 'Boom' }, onRetry: () => { retried = true; } }));
  byText(failed, 'button', 'Try again')[0].dispatch('click');
  assert.equal(retried, true);
});

test('main navigation highlights School on every school sub-page', () => {
  for (const name of ['school', 'gladiators', 'gladiator', 'trader']) {
    const layout = createElement(AppLayout({
      session: { user: { username: 'S' }, csrfToken: 't' },
      route: { name },
      page: h('p', null, 'x'),
    }));
    const active = byTag(layout, 'a').filter((a) => a.getAttribute('aria-current') === 'page' && a.className.includes('app-nav'));
    assert.deepEqual(active.map((a) => a.textContent), ['School'], name);
  }
});
