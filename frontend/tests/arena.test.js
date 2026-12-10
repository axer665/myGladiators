import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { installFakeDocument } from './helpers/fake-dom.js';
import { byTag, byText, findAll } from './helpers/query.js';
import { createElement } from '../src/core/vdom/vdom.js';
import {
  createArenaFormStore, createKeyedResourceStore, eligibleGladiators, lineupDraft, lineupSaved, loadKeyed, requestStatusText, runArenaAction,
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
  formats: ['1x1', '2x2'],
  upcomingFormats: [],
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
    teamSize: 1,
    allowedClasses: [murmillo],
    status: 'open',
    createdAt: '2026-12-08T10:00:00Z',
    creator: 'Alice',
    joiner: 'Bob',
    role: 'creator',
    battleId: null,
    sides: [
      { side: 0, school: 'Alice', mine: true, ready: false, lineup: [{ gladiator: gladiator(1), strategy: { id: 'defensive', name: 'Defensive' } }] },
      { side: 1, school: 'Bob', mine: false, ready: false, lineup: [{ gladiator: { id: 9, name: 'Brutus', class: thraex, health: { current: 80, max: 100 } }, strategy: null }] },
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
  assert.deepEqual(lineupDraft(form.getState(), data, eligible), [{ gladiatorId: 1, strategy: 'defensive' }]);
  assert.equal(lineupSaved(lineupDraft(form.getState(), data, eligible), data), true);
  form.actions.lineupChanged('5', 0, { gladiatorId: 4 });
  assert.deepEqual(lineupDraft(form.getState(), data, eligible), [{ gladiatorId: 4, strategy: 'defensive' }]);
  assert.equal(lineupSaved(lineupDraft(form.getState(), data, eligible), data), false);
  const fresh = request({ sides: [{ ...data.sides[0], lineup: null }, data.sides[1]] });
  assert.deepEqual(lineupDraft(createArenaFormStore().getState(), fresh, eligible), [{ gladiatorId: 1, strategy: 'balanced' }]);
});

test('2x2 lineup draft: one entry per slot, different gladiators by default, edits per slot', () => {
  const form = createArenaFormStore();
  const data = request({ format: '2x2', teamSize: 2, sides: [{ ...request().sides[0], lineup: null }, request().sides[1]] });
  const eligible = eligibleGladiators([gladiator(1), gladiator(2, thraex), gladiator(4)], data);
  assert.deepEqual(lineupDraft(form.getState(), data, eligible),
    [{ gladiatorId: 1, strategy: 'balanced' }, { gladiatorId: 4, strategy: 'balanced' }]);
  form.actions.lineupChanged('5', 1, { strategy: 'aggressive' });
  form.actions.lineupChanged('5', 0, { gladiatorId: 4 });
  assert.deepEqual(lineupDraft(form.getState(), data, eligible),
    [{ gladiatorId: 4, strategy: 'balanced' }, { gladiatorId: 4, strategy: 'aggressive' }]);
  assert.equal(requestStatusText(data), 'Choose your gladiators');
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
  const chosen = [];
  const page = createElement(ArenaPage({
    arenaState: ready(arenaData),
    formState: createArenaFormStore().getState(),
    actionState: idle,
    onRetry: () => {},
    onToggleClass: () => {},
    onChooseFormat: (format) => chosen.push(format),
    onCreate: (format, classes) => created.push([format, classes]),
    onJoin: (id) => joined.push(id),
  }));

  const checkboxes = findAll(page, (n) => n.tagName === 'INPUT' && n.getAttribute('type') === 'checkbox');
  assert.equal(checkboxes.length, 2);
  assert.ok(checkboxes.every((box) => box.checked));
  const radios = findAll(page, (n) => n.tagName === 'INPUT' && n.getAttribute('type') === 'radio');
  assert.deepEqual(radios.map((r) => [r.value, r.checked, r.disabled]), [['1x1', true, false], ['2x2', false, false]]);
  radios[1].dispatch('change');
  assert.deepEqual(chosen, ['2x2']);

  byText(page, 'button', 'Join')[0].dispatch('click');
  assert.deepEqual(joined, [7]);
  byTag(page, 'form')[0].dispatch('submit', { preventDefault() {} });
  assert.deepEqual(created, [['1x1', ['murmillo', 'thraex']]]);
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
      { side: 0, school: 'Alice', mine: true, result: 'win', reward: 150,
        fighters: [{ gladiator: { id: 1, name: 'Aulus', class: murmillo }, strategy: { id: 'balanced', name: 'Balanced' }, health: { before: 100, after: 40 } }] },
      { side: 1, school: 'Bob', mine: false, result: 'loss', reward: 0,
        fighters: [{ gladiator: { id: 9, name: 'Brutus', class: thraex }, strategy: null, health: { before: 100, after: 0 } }] },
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

test('2x2 request page: a lineup form per slot, saved as a list', () => {
  const lineup = [
    { gladiator: gladiator(1), strategy: { id: 'defensive', name: 'Defensive' } },
    { gladiator: gladiator(4), strategy: { id: 'aggressive', name: 'Aggressive' } },
  ];
  const data = request({ format: '2x2', teamSize: 2, sides: [{ ...request().sides[0], lineup }, { ...request().sides[1], lineup: null }] });
  const { page, calls } = requestPage(data);
  assert.equal(byTag(page, 'select').length, 2);
  assert.equal(byText(page, 'h3', 'Gladiator 2').length, 1);
  assert.equal(byText(page, 'p', 'Strategy: Aggressive').length, 1);
  assert.equal(byText(page, 'button', 'Lineup saved').length, 1);
  byTag(page, 'select')[1].dispatch('change', { target: { value: '1' } });
  assert.deepEqual(calls, [['change', 5, 1, { gladiatorId: 1 }]]);
  byTag(page, 'form')[0].dispatch('submit', { preventDefault() {} });
  assert.deepEqual(calls[1], ['save', 5, [{ gladiatorId: 1, strategy: 'defensive' }, { gladiatorId: 4, strategy: 'aggressive' }]]);

  const short = requestPage(data, { rosterState: ready([gladiator(1)]) });
  assert.equal(byTag(short.page, 'select').length, 0, 'not enough eligible gladiators: no form');
});

test('2x2 battle page: both names per side, one table row per gladiator', () => {
  const log = JSON.parse(readFileSync(new URL('./fixtures/team-battle-log.json', import.meta.url), 'utf8'));
  const fighter = (id, name, cls, after) => ({ gladiator: { id, name, class: cls }, strategy: null, health: { before: 100, after } });
  const battle = {
    id: 13, requestId: 6, format: '2x2', outcome: 'win', winnerSide: 0, ticks: 333, foughtAt: '2026-12-08T10:00:00Z', viewerSide: 0,
    sides: [
      { side: 0, school: 'Alice', mine: true, result: 'win', reward: 150, fighters: [fighter(1, 'Aulus', murmillo, 40), fighter(2, 'Gaius', thraex, 70)] },
      { side: 1, school: 'Bob', mine: false, result: 'loss', reward: 0, fighters: [fighter(3, 'Brutus', thraex, 0), fighter(4, 'Decimus', murmillo, 0)] },
    ],
    log,
  };
  const page = createElement(BattlePage({
    id: '13', battleState: ready(battle), replayState: { tick: 0, playing: false, speed: 1, error: null }, feed: [],
    onRetry: () => {}, onTogglePlay: () => {}, onRestart: () => {}, onSeek: () => {}, onSpeed: () => {},
  }));
  assert.equal(byText(page, 'h1', 'Aulus & Gaius vs Brutus & Decimus').length, 1);
  assert.equal(byTag(page, 'tr').length, 5, 'header + four gladiators');
  assert.equal(byText(page, 'td', 'Alice')[0].getAttribute('rowspan'), '2');
  assert.equal(byText(page, 'td', '100 → 0').length, 2);
});
