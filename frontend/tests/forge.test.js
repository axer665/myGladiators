import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { installFakeDocument } from './helpers/fake-dom.js';
import { byTag, byText, findAll } from './helpers/query.js';
import { createElement } from '../src/core/vdom/vdom.js';
import { ForgePage } from '../src/pages/forgePage.js';
import { GladiatorPage } from '../src/pages/gladiatorPage.js';
import { bonusText } from '../src/features/forge/forgeStore.js';

beforeEach(() => {
  installFakeDocument();
});

const secutor = { id: 'secutor', name: 'Secutor', role: 'Pursuer.' };
const murmillo = { id: 'murmillo', name: 'Murmillo', role: 'Defender.' };

function set(id, overrides = {}) {
  return {
    id,
    class: secutor,
    quality: { id: 'good', name: 'Good' },
    components: ['Sword', 'Rounded shield', 'Smooth helmet', 'Arm guard', 'Greave'],
    bonuses: [
      { attribute: 'strike_damage', name: 'Strike damage', percent: 8 },
      { attribute: 'block_chance', name: 'Block chance', percent: 12 },
    ],
    price: 300,
    location: 'storage',
    ...overrides,
  };
}

function forgeScreen(overrides = {}) {
  return {
    serverTime: '2026-12-08T10:00:00+00:00',
    building: { type: 'forge', name: 'Forge', level: 1 },
    balance: 1000,
    batchStartedAt: '2026-12-08T09:00:00+00:00',
    nextBatchAt: '2026-12-08T12:00:00+00:00',
    offers: [
      { ...set(1, { location: 'offer' }), sold: false, unavailableReason: null },
      { ...set(2, { location: 'offer', class: murmillo, quality: { id: 'excellent', name: 'Excellent' }, price: 500 }), sold: false, unavailableReason: 'Not enough denarii.' },
    ],
    storage: { capacity: 4, used: 1, free: 3, sets: [set(3)] },
    equipped: [{ ...set(4, { location: 'equipped' }), gladiator: { id: 9, name: 'Felix' } }],
    ...overrides,
  };
}

function renderForge(data, handlers = {}) {
  return createElement(ForgePage({
    forgeState: { status: 'ready', data, error: null },
    actionState: { pending: null, error: null },
    currency: 'denarii',
    onRetry: () => {},
    onBuy: () => {},
    ...handlers,
  }));
}

const buttons = (page, text) => byTag(page, 'button').filter((b) => b.textContent === text);

test('the forge separates sets for sale, stored sets and worn sets', () => {
  const page = renderForge(forgeScreen());
  assert.deepEqual(byTag(page, 'h2').map((h2) => h2.textContent), ['For sale', 'Forge storage', 'Worn by gladiators']);
  assert.equal(byText(page, 'h1', 'Forge · level 1').length, 1);
  assert.equal(byText(page, 'dd', '1 of 4 slots').length, 1);
  assert.equal(byText(page, 'span', 'Excellent').length, 1);
  assert.ok(byText(page, 'li', '+12% Block chance').length >= 1);
  assert.ok(byText(page, 'p', 'Sword · Rounded shield · Smooth helmet · Arm guard · Greave').length >= 1);
  assert.equal(byText(page, 'a', 'Felix').length, 1);
  const tabs = byTag(page, 'a').filter((a) => a.className.includes('tabs__tab'));
  assert.ok(tabs.find((a) => a.textContent === 'Forge').className.includes('tabs__tab--active'));
});

test('offers can be bought only when the server says so, with its reason', () => {
  const bought = [];
  const page = renderForge(forgeScreen(), { onBuy: (id) => bought.push(id) });
  const [available, unaffordable] = buttons(page, 'Buy set');
  assert.equal(available.disabled, false);
  assert.equal(unaffordable.disabled, true);
  assert.equal(byText(page, 'p', 'Not enough denarii.').length, 1);
  available.dispatch('click');
  assert.deepEqual(bought, [1]);

  const sold = renderForge(forgeScreen({ offers: [{ ...set(1, { location: 'storage' }), sold: true, unavailableReason: 'Already bought.' }] }));
  assert.equal(buttons(sold, 'Sold')[0].disabled, true);
});

test('an empty storage and no worn sets are explained', () => {
  const page = renderForge(forgeScreen({ storage: { capacity: 4, used: 0, free: 4, sets: [] }, equipped: [] }));
  assert.equal(byText(page, 'p', 'No sets in storage.').length, 1);
  assert.equal(byText(page, 'p', 'None of your gladiators wears a forge set.').length, 1);
});

const felix = {
  id: 9, name: 'Felix', class: secutor, health: { current: 80, max: 100 },
  traits: { strength: 'strong', agility: 'average', accuracy: 'strong', endurance: 'weak' }, acquiredAt: '2026-12-01T10:00:00+00:00',
};

function renderGladiator(equipment, handlers = {}, action = { pending: null, error: null }) {
  return createElement(GladiatorPage({
    id: '9',
    rosterState: { status: 'ready', data: [felix], error: null },
    releaseState: { pendingId: null, error: null },
    onRetry: () => {},
    onRelease: () => {},
    equipmentState: { status: 'ready', data: { gladiator: { id: 9, name: 'Felix', class: secutor }, ...equipment }, error: null },
    equipmentAction: action,
    ...handlers,
  }));
}

test('a gladiator without a set can equip a compatible stored set', () => {
  const equipped = [];
  const page = renderGladiator(
    { equipped: null, compatible: [set(3)], storage: { capacity: 4, used: 2, free: 2 } },
    { onEquip: (id) => equipped.push(id) },
  );
  assert.equal(byText(page, 'p', 'No forge set: Felix fights with the standard Secutor kit.').length, 1);
  assert.equal(byText(page, 'h3', 'Secutor sets in the forge storage').length, 1);
  buttons(page, 'Equip')[0].dispatch('click');
  assert.deepEqual(equipped, [3]);
});

test('a worn set can be replaced, and removed only when storage has room', () => {
  const removed = [];
  const replaced = [];
  const handlers = { onUnequip: () => removed.push(true), onEquip: (id) => replaced.push(id) };
  let page = renderGladiator({ equipped: set(4, { location: 'equipped' }), compatible: [set(3)], storage: { capacity: 4, used: 3, free: 1 } }, handlers);
  assert.equal(byText(page, 'p', 'Worn now.').length, 1);
  buttons(page, 'Remove (back to storage)')[0].dispatch('click');
  buttons(page, 'Replace with this set')[0].dispatch('click');
  assert.deepEqual([removed.length, replaced], [1, [3]]);

  page = renderGladiator({ equipped: set(4, { location: 'equipped' }), compatible: [set(3)], storage: { capacity: 4, used: 4, free: 0 } }, handlers);
  assert.equal(buttons(page, 'Remove (back to storage)')[0].disabled, true);
  assert.ok(byText(page, 'p', 'The forge storage is full (4 of 4), so this set cannot be taken off.').length === 1);
  assert.equal(buttons(page, 'Replace with this set')[0].disabled, false, 'replacing needs no free slot');
});

test('no compatible sets point to the forge; server errors are shown', () => {
  const page = renderGladiator(
    { equipped: null, compatible: [], storage: { capacity: 4, used: 4, free: 0 } },
    {},
    { pending: null, error: 'This set is made for a Murmillo; Felix is a Secutor.' },
  );
  assert.equal(byText(page, 'a', 'Buy one at the forge').length, 1);
  assert.ok(findAll(page, (n) => n.getAttribute?.('role') === 'alert').some((n) => n.textContent.includes('made for a Murmillo')));
  assert.equal(bonusText({ name: 'Leg protection', percent: 5 }), '+5% Leg protection');
});
