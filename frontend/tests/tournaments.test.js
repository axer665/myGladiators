import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { installFakeDocument } from './helpers/fake-dom.js';
import { byTag, byText, findAll } from './helpers/query.js';
import { createElement } from '../src/core/vdom/vdom.js';
import { TournamentPage } from '../src/pages/tournamentPage.js';
import {
  choiceDraft,
  createTournamentFormStore,
  decidedByText,
  registrationStatus,
  serverClockOffset,
  stageRefreshDelay,
  cycleInProgress,
} from '../src/features/tournaments/tournamentStore.js';
import { formatUtcClock, formatUtcTime } from '../src/features/shared/format.js';

beforeEach(() => {
  installFakeDocument();
});

const murmillo = { id: 'murmillo', name: 'Murmillo', role: 'Defensive specialist.' };
const gladiator = (id, health = 100, extra = {}) => ({
  id, name: `G${id}`, class: murmillo, health: { current: health, max: 100 }, ...extra,
});
const rounds = [
  { round: 1, name: 'Quarterfinals', prepareAt: '2026-12-08T12:30:00+00:00', fightAt: '2026-12-08T12:45:00+00:00' },
  { round: 2, name: 'Semifinals', prepareAt: '2026-12-08T12:55:00+00:00', fightAt: '2026-12-08T13:10:00+00:00' },
  { round: 3, name: 'Final', prepareAt: '2026-12-08T13:20:00+00:00', fightAt: '2026-12-08T13:30:00+00:00' },
];

function screen(overrides = {}) {
  return {
    serverTime: '2026-12-08T12:05:00+00:00',
    rosterSize: 4,
    schedule: { timezone: 'UTC', dailyStarts: ['00:00', '04:00', '08:00', '12:00', '16:00', '20:00'], rounds },
    cycle: {
      startsAt: '2026-12-08T12:00:00+00:00',
      registrationClosesAt: '2026-12-08T12:30:00+00:00',
      registrationOpen: true,
      nextCycleAt: '2026-12-08T16:00:00+00:00',
      stage: 'registration',
      stageRound: null,
      stageLabel: 'Registration',
      nextChangeAt: '2026-12-08T12:30:00+00:00',
      formed: false,
      registered: 11,
      tournaments: 1,
      remaining: 3,
    },
    registration: null,
    roster: [],
    candidates: [1, 2, 3, 4, 5].map((id) => ({ ...gladiator(id), eligible: id !== 5, reason: id === 5 ? 'In an arena request' : null })),
    tournament: null,
    ...overrides,
  };
}

function render(data, form = { picked: [], choice: { gladiatorId: null, strategy: null } }, handlers = {}) {
  return createElement(TournamentPage({
    tournamentState: { status: 'ready', data, error: null },
    formState: form,
    actionState: { pending: null, error: null },
    onRetry: () => {},
    onToggle: () => {},
    onRegister: () => {},
    onCancel: () => {},
    onChoose: () => {},
    onSelect: () => {},
    ...handlers,
  }));
}

const checkboxes = (page) => findAll(page, (n) => n.tagName === 'INPUT' && n.getAttribute('type') === 'checkbox');
const submit = (page) => byTag(page, 'button').find((b) => b.getAttribute('type') === 'submit');

test('arena tabs link ordinary battles and tournaments', () => {
  const page = render(screen());
  const tabs = byTag(page, 'a').filter((a) => a.className.includes('tabs__tab'));
  assert.deepEqual(tabs.map((a) => a.textContent), ['Ordinary battles', 'Tournaments']);
  assert.ok(tabs[1].className.includes('tabs__tab--active'));
});

test('the cycle panel shows counts, deadline and the daily schedule', () => {
  const page = render(screen());
  assert.equal(byText(page, 'dd', '11').length, 1, 'registered');
  assert.ok(byText(page, 'dt', 'Waiting for a full group').length === 1);
  assert.ok(byText(page, 'dd', formatUtcTime('2026-12-08T12:30:00+00:00')).length >= 1);
  assert.ok(byText(page, 'p', '00:00, 04:00, 08:00, 12:00, 16:00, 20:00').length === 1);
  assert.equal(byTag(page, 'li').filter((li) => li.textContent.includes('Final')).length, 2, 'final prep and fight');
});

test('registration needs exactly four eligible gladiators', () => {
  const toggled = [];
  const registered = [];
  let page = render(screen(), undefined, { onToggle: (id, limit) => toggled.push([id, limit]) });
  const boxes = checkboxes(page);
  assert.equal(boxes.length, 5);
  assert.equal(boxes[4].disabled, true, 'gladiator in an arena request');
  assert.ok(byText(page, 'span', 'In an arena request').length === 1);
  assert.equal(submit(page).disabled, true);
  boxes[0].dispatch('change');
  assert.deepEqual(toggled, [[1, 4]]);

  page = render(screen(), { picked: [1, 2, 3, 4], choice: {} }, { onRegister: (ids) => registered.push(ids) });
  assert.equal(submit(page).disabled, false);
  assert.ok(checkboxes(page).slice(0, 4).every((b) => b.checked));
  assert.ok(byText(page, 'p', '4 of 4 chosen').length === 1);
  findAll(page, (n) => n.tagName === 'FORM')[0].dispatch('submit', { preventDefault() {} });
  assert.deepEqual(registered, [[1, 2, 3, 4]]);
});

test('without four able gladiators the form is replaced by an explanation', () => {
  const data = screen({ candidates: [1, 2, 3].map((id) => ({ ...gladiator(id), eligible: true, reason: null })) });
  const page = render(data);
  assert.equal(checkboxes(page).length, 0);
  assert.ok(byText(page, 'p', 'you have 3').length === 1);
});

test('registered players see their locked gladiators and can cancel before the deadline', () => {
  let cancelled = 0;
  const data = screen({
    registration: { id: 7, status: 'registered', tournamentId: null, seed: null },
    roster: [1, 2, 3, 4].map((id) => ({ ...gladiator(id, id === 4 ? 0 : 80), locked: true, available: id !== 4, injuries: [] })),
  });
  const page = render(data, undefined, { onCancel: () => { cancelled += 1; } });
  assert.equal(byTag(page, 'article').length, 4);
  assert.equal(byText(page, 'p', 'Locked for the tournament').length, 4);
  assert.equal(byText(page, 'p', 'Cannot fight').length, 1);
  assert.equal(byText(page, 'p', 'Injuries: none').length, 4);
  byText(page, 'button', 'Cancel registration')[0].dispatch('click');
  assert.equal(cancelled, 1);
});

test('excluded players are told their gladiators are free and to register next cycle', () => {
  const status = registrationStatus(screen({ registration: { status: 'excluded' } }));
  assert.equal(status.tone, 'warning');
  assert.match(status.text, /did not reach 8 players/);
  assert.match(status.text, /unlocked/);
  assert.match(status.text, /next cycle/);
  assert.equal(registrationStatus(screen()), null);
});

function inTournament(next, extra = {}) {
  const sides = (a, b, winner) => [
    { registrationId: a, school: `S${a}`, mine: a === 1, won: winner === undefined ? null : winner === a, gladiator: null },
    { registrationId: b, school: `S${b}`, mine: b === 1, won: winner === undefined ? null : winner === b, gladiator: null },
  ];
  return screen({
    cycle: { ...screen().cycle, registrationOpen: false, formed: true, stage: 'preparation', stageLabel: 'Quarterfinals preparation' },
    registration: { id: 1, status: 'placed', tournamentId: 3, seed: 1 },
    roster: [1, 2, 3, 4].map((id) => ({ ...gladiator(id, [60, 90, 0, 90][id - 1]), locked: true, available: id !== 3, injuries: [] })),
    tournament: {
      id: 3, groupNumber: 2, status: 'running', roundsPlayed: 1, winner: null,
      entrants: [1, 2, 3, 4, 5, 6, 7, 8].map((seed) => ({ seed, school: `S${seed}`, mine: seed === 1 })),
      rounds: [
        { ...rounds[0], slots: 4, matches: [0, 1, 2, 3].map((p) => ({ position: p, decided: true, decidedBy: p === 1 ? 'technical' : 'fight', battleId: p === 1 ? null : 10 + p, sides: sides(2 * p + 1, 2 * p + 2, 2 * p + 1) })) },
        { ...rounds[1], slots: 2, matches: [{ position: 0, decided: false, decidedBy: null, battleId: null, sides: sides(1, 3) }] },
        { ...rounds[2], slots: 1, matches: [] },
      ],
      next,
      rewards: [],
      ...extra,
    },
  });
}

const semifinal = (selection = null, preparing = true) => ({
  round: 2, name: 'Semifinals', prepareAt: rounds[1].prepareAt, fightAt: rounds[1].fightAt,
  preparing, eliminated: false, opponent: 'S3', selection,
});

test('the bracket shows three rounds with results, open slots and replays', () => {
  const page = render(inTournament(semifinal()));
  assert.deepEqual(byTag(page, 'h3').map((n) => n.textContent), ['Quarterfinals', 'Semifinals', 'Final']);
  const matches = findAll(page, (n) => n.className?.includes?.('bracket__match') && !n.className.includes('bracket__match--empty'));
  assert.equal(matches.length, 5);
  assert.equal(findAll(page, (n) => n.className?.includes?.('bracket__match--empty')).length, 2, 'one semifinal and the final');
  assert.equal(byText(page, 'a', 'Watch').length, 3, 'no replay for a technical defeat');
  assert.equal(byText(page, 'p', 'technical defeat').length, 1);
  assert.ok(byText(page, 'h2', 'Tournament group 2').length === 1);
  assert.ok(byText(page, 'h2', 'Semifinals against S3').length === 1);
});

test('during preparation the player picks an able gladiator and a strategy and confirms', () => {
  const selected = [];
  const chosen = [];
  const page = render(inTournament(semifinal()), undefined, {
    onSelect: (choice) => selected.push(choice),
    onChoose: (changes) => chosen.push(changes),
  });
  const options = byTag(page, 'option');
  assert.deepEqual(options.map((o) => o.value), ['1', '2', '4'], 'no gladiator without health');
  findAll(page, (n) => n.tagName === 'INPUT' && n.getAttribute('type') === 'radio' && n.value === 'defensive')[0].dispatch('change');
  assert.deepEqual(chosen, [{ strategy: 'defensive' }]);
  findAll(page, (n) => n.tagName === 'FORM')[0].dispatch('submit', { preventDefault() {} });
  assert.deepEqual(selected, [{ gladiatorId: 2, strategy: 'balanced' }], 'default: healthiest, Balanced');
  assert.ok(byText(page, 'p', 'Once confirmed').length === 1);
});

test('a confirmed or automatic choice is shown as final; outside preparation the window is announced', () => {
  let page = render(inTournament(semifinal({ gladiatorId: 4, strategy: 'aggressive', automatic: false, confirmedAt: 'x' })));
  assert.equal(byTag(page, 'select').length, 0);
  assert.ok(byText(page, 'p', 'Confirmed: G4, Aggressive').length === 1);

  page = render(inTournament(semifinal({ gladiatorId: 2, strategy: 'balanced', automatic: true, confirmedAt: 'x' })));
  assert.ok(byText(page, 'p', 'Chosen automatically: G2').length === 1);

  page = render(inTournament(semifinal(null, false)));
  assert.equal(byTag(page, 'select').length, 0);
  assert.ok(byText(page, 'p', `between ${formatUtcTime(rounds[1].prepareAt)}`).length === 1);
});

test('the winner is announced when the tournament is over', () => {
  const data = inTournament(null, { status: 'completed', winner: { school: 'S1', mine: true } });
  const page = render(data);
  assert.ok(byText(page, 'p', 'Winner: S1').length === 1);
  assert.equal(registrationStatus(data).tone, 'success');
});

test('form store keeps at most four picks and drafts a valid choice', () => {
  const form = createTournamentFormStore();
  for (const id of [1, 2, 3, 4, 5]) {
    form.actions.toggled(id, 4);
  }
  assert.deepEqual(form.getState().picked, [1, 2, 3, 4]);
  form.actions.toggled(2, 4);
  assert.deepEqual(form.getState().picked, [1, 3, 4]);

  const roster = [gladiator(1, 50), gladiator(2, 0), gladiator(3, 70)].map((g) => ({ ...g, available: g.health.current > 0 }));
  assert.deepEqual(choiceDraft({ choice: { gladiatorId: null, strategy: null } }, roster), { gladiatorId: 3, strategy: 'balanced' });
  assert.deepEqual(choiceDraft({ choice: { gladiatorId: 2, strategy: 'defensive' } }, roster), { gladiatorId: 3, strategy: 'defensive' }, 'cannot pick an unavailable one');
  assert.equal(decidedByText('tiebreak'), 'draw, earlier registration');
  assert.equal(formatUtcTime('2026-12-08T13:05:00+00:00'), '13:05 UTC');
});

test('the page shows the ticking server time in UTC', () => {
  let page = render(screen());
  assert.equal(byText(page, 'strong', '12:05:00 UTC').length, 1, 'from the screen until the clock ticks');

  page = createElement(TournamentPage({
    tournamentState: { status: 'ready', data: screen(), error: null },
    formState: { picked: [], choice: {} },
    actionState: { pending: null, error: null },
    serverNow: Date.parse('2026-12-08T12:07:09Z'),
  }));
  const clock = findAll(page, (n) => n.className === 'server-clock')[0];
  assert.match(clock.textContent, /^Server time 12:07:09 UTC · your local time /);
});

test('the server clock offset corrects a wrong device clock', () => {
  const offset = serverClockOffset('2026-12-08T12:05:00+00:00', Date.parse('2026-12-08T12:04:30Z'));
  assert.equal(offset, 30000);
  assert.equal(serverClockOffset('not a time', 0), 0);
  assert.equal(formatUtcClock(Date.parse('2026-12-08T03:04:05Z')), '03:04:05 UTC');
  assert.equal(formatUtcClock(NaN), '');
});

test('the current cycle block is shown only while something is going on', () => {
  const base = screen().cycle;
  assert.equal(cycleInProgress(base), true, 'registration open');
  assert.equal(cycleInProgress({ ...base, stage: 'preparation', tournaments: 2 }), true);
  assert.equal(cycleInProgress({ ...base, stage: 'fighting', tournaments: 1 }), true);
  assert.equal(cycleInProgress({ ...base, stage: 'preparation', tournaments: 0 }), false, 'no tournament was formed');
  assert.equal(cycleInProgress({ ...base, stage: 'finished', tournaments: 3 }), false, 'final already fought');

  assert.equal(byText(render(screen()), 'h2', 'Current cycle').length, 1);
  const over = inTournament(null, { status: 'completed', winner: { school: 'S1', mine: true } });
  over.cycle = { ...over.cycle, stage: 'finished' };
  const page = render(over);
  assert.equal(byText(page, 'h2', 'Current cycle').length, 0);
  assert.equal(byText(page, 'p', `The next registration opens at ${formatUtcTime(over.cycle.nextCycleAt)}`).length, 1);
  assert.equal(findAll(page, (n) => n.className === 'server-clock').length, 1, 'the clock stays');
});

test('the screen is reloaded only after the next stage change', () => {
  const now = Date.parse('2026-12-08T12:29:00Z');
  assert.equal(stageRefreshDelay('2026-12-08T12:30:00+00:00', now, 20000), 80000, 'one minute plus the grace period');
  assert.equal(stageRefreshDelay('2026-12-08T12:00:00+00:00', now, 20000), 20000, 'late scheduler: try again soon');
  assert.equal(stageRefreshDelay('2026-12-08T12:30:00+00:00', null, 20000), 20000);
});
