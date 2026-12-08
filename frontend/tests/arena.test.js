import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { installFakeDocument } from './helpers/fake-dom.js';
import { byTag, byText, findAll } from './helpers/query.js';
import { createElement } from '../src/core/vdom/vdom.js';
import {
  createArenaFormStore, createKeyedResourceStore, eligibleGladiators, lineupDraft, loadKeyed, requestStatusText, runArenaAction,
  createArenaActionStore,
} from '../src/features/arena/arenaStore.js';
import { ArenaPage } from '../src/pages/arenaPage.js';
import { ArenaRequestPage } from '../src/pages/arenaRequestPage.js';
import { BattlePage } from '../src/pages/battlePage.js';

beforeEach(() => {
  installFakeDocument();
});

const ready = (data) => ({ status: 'ready', data, error: null });
const idle = { pending: null, error: null };
const murmillo = { id: 'murmillo', name: 'Murmillo', role: 'Defensive specialist.' };
const thraex = { id: 'thraex', name: 'Thraex', role: 'Fast attacker.' };
const traits = { strength: 'strong', agility: 'weak', accuracy: 'average', endurance: 'exceptional' };
const gladiator = (id, cls = murmillo, current = 100) => ({ id, name: `G${id}`, class: cls, traits, health: { current, max: 100 }, acquiredAt: '2026-12-08T10:00:00Z' });

const arenaData = {
  formats: ['1x1'],
  upcomingFormats: ['2x2'],
  classes: [murmillo, thraex],
  strategies: [{ id: 'aggressive', name: 'Aggressive' }, { id: 'balanced', name: 'Balanced' }, { id: 'defensive', name: 'Defensive' }],
  rewards: { win: 150, draw: 50, loss: 0 },
  joinable: [{ id: 7, format: '1x1', allowedClasses: [thraex], status: 'open', createdAt: '2026-12-08T10:00:00Z', creator: 'Bob', joiner: null }],
  mine: [],
  battles: [{ id: 3, foughtAt: '2026-12-08T10:00:00Z', result: 'win', reward: 150, gladiator: 'Aulus', opponent: 'Bob', opponentGladiator: 'Brutus' }],
};

function request(overrides = {}) {
  return {
    id: 5,
    format: '1x1',
    allowedClasses: [murmillo],
    status: 'open',
    createdAt: '2026-12-08T10:00:00Z',
    creator: 'Alice',
    joiner: 'Bob',
    role: 'creator',
    battleId: null,
    sides: [
      { side: 0, school: 'Alice', mine: true, ready: false, lineup: { gladiator: gladiator(1), strategy: { id: 'defensive', name: 'Defensive' } } },
      { side: 1, school: 'Bob', mine: false, ready: false, lineup: { gladiator: { id: 9, name: 'Brutus', class: thraex, health: { current: 80, max: 100 } }, strategy: null } },
    ],
    ...overrides,
  };
}

function requestPage(data, extra = {}) {
  const calls = [];
  const record = (name) => (...args) => calls.push([name, ...args]);
  const page = createElement(ArenaRequestPage({
    id: String(data.id),
    requestState: ready(data),
    rosterState: ready([gladiator(1), gladiator(2, thraex), gladiator(3, murmillo, 0), gladiator(4)]),
    formState: createArenaFormStore().getState(),
    actionState: idle,
    onRetry: record('retry'),
    onJoin: record('join'),
    onLeave: record('leave'),
    onCancel: record('cancel'),
    onLineupChange: record('change'),
    onSaveLineup: record('save'),
    onReady: record('ready'),
    ...extra,
  }));
  return { page, calls };
}

test('keyed resources drop old data when the key changes', async () => {
  const store = createKeyedResourceStore();
  await loadKeyed(store, '1', async () => ({ id: 1 }));
  assert.deepEqual(store.getState().data, { id: 1 });

  let resolve;
  const pending = loadKeyed(store, '2', () => new Promise((r) => { resolve = r; }));
  assert.equal(store.getState().data, null, 'request 1 is never shown as request 2');
  resolve({ id: 2 });
  await pending;
  assert.deepEqual(store.getState(), { key: '2', status: 'ready', data: { id: 2 }, error: null });

  // A late answer for an old key is ignored.
  store.actions.loaded('1', { id: 1 });
  assert.deepEqual(store.getState().data, { id: 2 });
});

test('runs one arena action at a time and keeps the server’s message', async () => {
  const store = createArenaActionStore();
  let finish;
  const first = runArenaAction(store, 'ready', () => new Promise((r) => { finish = r; }));
  assert.deepEqual(await runArenaAction(store, 'leave', async () => 'x'), { ok: false });
  finish('done');
  assert.deepEqual(await first, { ok: true, result: 'done' });
  const failed = await runArenaAction(store, 'ready', async () => { throw new Error('Both schools must choose a gladiator first.'); });
  assert.deepEqual(failed, { ok: false });
  assert.equal(store.getState().error, 'Both schools must choose a gladiator first.');
});

test('class toggles keep the server’s order and start from all classes', () => {
  const form = createArenaFormStore();
  form.actions.classToggled('murmillo', ['murmillo', 'thraex', 'secutor']);
  assert.deepEqual(form.getState().createClasses, ['thraex', 'secutor']);
  form.actions.classToggled('murmillo', ['murmillo', 'thraex', 'secutor']);
  assert.deepEqual(form.getState().createClasses, ['murmillo', 'thraex', 'secutor']);
});

test('lineup draft falls back to the saved lineup, then to defaults', () => {
  const form = createArenaFormStore();
  const data = request();
  const eligible = eligibleGladiators([gladiator(1), gladiator(2, thraex), gladiator(3, murmillo, 0), gladiator(4)], data);
  assert.deepEqual(eligible.map((g) => g.id), [1, 4], 'allowed class with health left');
  assert.deepEqual(lineupDraft(form.getState(), data, eligible), { gladiatorId: 1, strategy: 'defensive' });
  form.actions.lineupChanged('5', { gladiatorId: 4 });
  assert.deepEqual(lineupDraft(form.getState(), data, eligible), { gladiatorId: 4, strategy: 'defensive' });
  const fresh = request({ sides: [{ ...data.sides[0], lineup: null }, data.sides[1]] });
  assert.deepEqual(lineupDraft(createArenaFormStore().getState(), fresh, eligible), { gladiatorId: 1, strategy: 'balanced' });
});

test('status text follows the request’s progress', () => {
  assert.equal(requestStatusText(request({ joiner: null })), 'Waiting for an opponent');
  assert.equal(requestStatusText(request()), 'Confirm when ready');
  const readySides = request().sides.map((s) => (s.mine ? { ...s, ready: true } : s));
  assert.equal(requestStatusText(request({ sides: readySides })), 'Waiting for the opponent to confirm');
  assert.equal(requestStatusText(request({ status: 'fought' })), 'Fought');
});

test('arena overview: create form, join buttons, battle history', () => {
  const joined = [];
  const created = [];
  const page = createElement(ArenaPage({
    arenaState: ready(arenaData),
    formState: createArenaFormStore().getState(),
    actionState: idle,
    onRetry: () => {},
    onToggleClass: () => {},
    onCreate: (classes) => created.push(classes),
    onJoin: (id) => joined.push(id),
  }));

  const checkboxes = findAll(page, (n) => n.tagName === 'INPUT' && n.getAttribute('type') === 'checkbox');
  assert.equal(checkboxes.length, 2);
  assert.ok(checkboxes.every((box) => box.checked));
  assert.equal(byText(page, 'label', '2x2 (coming soon)').length, 1);

  byText(page, 'button', 'Join')[0].dispatch('click');
  assert.deepEqual(joined, [7]);
  byTag(page, 'form')[0].dispatch('submit', { preventDefault() {} });
  assert.deepEqual(created, [['murmillo', 'thraex']]);
  assert.equal(byText(page, 'span', 'Victory').length, 1);
  assert.equal(byText(page, 'a', 'Watch').length, 1);
});

test('request page: lineup form, opponent without strategy, ready and cancel', () => {
  const { page, calls } = requestPage(request());
  const options = byTag(page, 'option');
  assert.deepEqual(options.map((o) => o.value), ['1', '4'], 'only eligible gladiators');
  assert.equal(byText(page, 'p', 'Strategy: Defensive').length, 1, 'own strategy shown');
  assert.equal(byText(page, 'p', 'Strategy:').length, 1, 'opponent strategy hidden');
  assert.equal(byText(page, 'button', 'Lineup saved')[0].disabled, true);

  byText(page, 'button', 'Confirm ready')[0].dispatch('click');
  byText(page, 'button', 'Cancel this request')[0].dispatch('click');
  assert.deepEqual(calls, [['ready', 5], ['cancel', 5]]);
  assert.equal(byText(page, 'button', 'Leave this request').length, 0);
});

test('request page for a visitor offers to join; a fought request links to its battle', () => {
  const visitor = request({ role: 'visitor', joiner: null, sides: [{ ...request().sides[0], mine: false }, { side: 1, school: null, mine: false, ready: false, lineup: null }] });
  const { page, calls } = requestPage(visitor);
  byText(page, 'button', 'Join this request')[0].dispatch('click');
  assert.deepEqual(calls, [['join', 5]]);
  assert.equal(byTag(page, 'select').length, 0);

  const { page: fought } = requestPage(request({ status: 'fought', battleId: 12 }));
  assert.equal(byText(fought, 'a', 'Watch the battle')[0].getAttribute('href'), '/arena/battles/12');
  assert.equal(byText(fought, 'button', 'Confirm ready').length, 0);
});

test('battle page: canvas, controls, feed and the server’s result', () => {
  const log = JSON.parse(readFileSync(new URL('./fixtures/battle-log.json', import.meta.url), 'utf8'));
  const seeks = [];
  const battle = {
    id: 12, requestId: 5, format: '1x1', outcome: 'win', winnerSide: 0, ticks: 200, foughtAt: '2026-12-08T10:00:00Z', viewerSide: 0,
    sides: [
      { side: 0, school: 'Alice', mine: true, gladiator: { id: 1, name: 'Aulus', class: murmillo }, strategy: { id: 'balanced', name: 'Balanced' }, result: 'win', reward: 150, health: { before: 100, after: 40 } },
      { side: 1, school: 'Bob', mine: false, gladiator: { id: 9, name: 'Brutus', class: thraex }, strategy: null, result: 'loss', reward: 0, health: { before: 100, after: 0 } },
    ],
    log,
  };
  const page = createElement(BattlePage({
    id: '12',
    battleState: ready(battle),
    replayState: { tick: 65, playing: true, speed: 1, error: null },
    feed: [{ key: 3, t: 60, text: 'Aulus attacks.' }],
    onRetry: () => {},
    onTogglePlay: () => {},
    onRestart: () => {},
    onSeek: (tick) => seeks.push(tick),
    onSpeed: () => {},
  }));

  assert.equal(byTag(page, 'canvas')[0].getAttribute('data-replay'), '12');
  assert.equal(byText(page, 'button', 'Pause').length, 1);
  assert.equal(byText(page, 'span', '0:06 / 0:20').length, 1);
  assert.equal(byText(page, 'li', 'Aulus attacks.').length, 1);
  assert.equal(byText(page, 'p', 'Victory').length, 1);
  assert.equal(byText(page, 'td', '100 → 0').length, 1);
  const range = findAll(page, (n) => n.tagName === 'INPUT' && n.getAttribute('type') === 'range')[0];
  range.dispatch('input', { target: { value: '120' } });
  assert.deepEqual(seeks, [120]);
});
