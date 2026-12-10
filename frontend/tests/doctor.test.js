import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { installFakeDocument } from './helpers/fake-dom.js';
import { byTag, byText, findAll } from './helpers/query.js';
import { createElement } from '../src/core/vdom/vdom.js';
import { DoctorPage } from '../src/pages/doctorPage.js';
import { createDoctorFormStore, doctorSelection, maxHealthAfter } from '../src/features/doctor/doctorStore.js';
import { formatCountdown } from '../src/features/shared/format.js';
import { createReplay, describeEvent } from '../src/features/battle/replay.js';

beforeEach(() => {
  installFakeDocument();
});

const secutor = { id: 'secutor', name: 'Secutor', role: 'Pursuer.' };
const injury = (id, name, part, penalty) => ({
  id, type: name.toLowerCase().replace(' ', '_'), name, description: `About ${name}.`, bodyPart: part, penalty,
  receivedAt: '2026-12-08T09:00:00+00:00', battleId: 7,
});
const felix = {
  id: 1, name: 'Felix', class: secutor, health: { current: 40, max: 75, base: 100 },
  injuries: [injury(11, 'Arm wound', 'arm', 10), injury(12, 'Leg wound', 'leg', 15)],
};
const brutus = { id: 2, name: 'Brutus', class: secutor, health: { current: 90, max: 90, base: 100 }, injuries: [injury(21, 'Concussion', 'head', 10)] };

function screen(overrides = {}) {
  return {
    serverTime: '2026-12-08T10:00:00+00:00',
    building: { type: 'healer', name: 'Doctor', level: 2 },
    procedures: { available: 1, capacity: 2, nextAt: '2026-12-08T10:40:00+00:00', regenerating: ['2026-12-08T10:40:00+00:00'] },
    gladiators: [felix, brutus],
    ...overrides,
  };
}

function render(data, form = { gladiatorId: null, injuryId: null }, handlers = {}, serverNow = undefined) {
  return createElement(DoctorPage({
    doctorState: { status: 'ready', data, error: null },
    formState: form,
    actionState: { pending: null, error: null },
    serverNow,
    onRetry: () => {},
    onChooseGladiator: () => {},
    onChooseInjury: () => {},
    onTreat: () => {},
    ...handlers,
  }));
}

const submit = (page) => byTag(page, 'button').find((b) => b.getAttribute('type') === 'submit');
const radios = (page) => findAll(page, (n) => n.tagName === 'INPUT' && n.getAttribute('type') === 'radio');

test('the doctor shows level, procedures and the time to the next one', () => {
  const page = render(screen(), undefined, {}, Date.parse('2026-12-08T10:15:30Z'));
  assert.equal(byText(page, 'h2', 'Doctor · level 2').length, 1);
  assert.equal(byText(page, 'dd', '1 of 2').length, 1);
  assert.equal(byText(page, 'dd', '24:30').length, 1, 'counts down from the server time');
  const tabs = byTag(page, 'a').filter((a) => a.className.includes('tabs__tab'));
  assert.ok(tabs.find((a) => a.textContent === 'Doctor').className.includes('tabs__tab--active'));
});

test('injured gladiators are listed with class, health and injury count', () => {
  const chosen = [];
  const page = render(screen(), undefined, { onChooseGladiator: (id) => chosen.push(id) });
  const buttons = findAll(page, (n) => n.tagName === 'BUTTON' && n.className.includes('doctor__gladiator'));
  assert.deepEqual(buttons.map((b) => b.textContent), [
    'Felix Secutor · health 40/75 · 2 injuries',
    'Brutus Secutor · health 90/90 · 1 injury',
  ]);
  assert.equal(buttons[0].getAttribute('aria-pressed'), 'true', 'the first one is selected by default');
  buttons[1].dispatch('click');
  assert.deepEqual(chosen, [2]);
});

test('the selected gladiator shows every injury, its effect and the maximum after treatment', () => {
  const treated = [];
  const chosen = [];
  let page = render(screen(), undefined, { onChooseInjury: (id) => chosen.push(id) });
  assert.deepEqual(radios(page).map((r) => r.value), ['11', '12']);
  assert.ok(byText(page, 'label', 'Leg wound (Leg) · -15 maximum health').length === 1);
  assert.ok(byText(page, 'span', 'About Arm wound.').length === 1);
  assert.equal(submit(page).disabled, true, 'nothing chosen yet');
  radios(page)[1].dispatch('change');
  assert.deepEqual(chosen, [12]);

  page = render(screen(), { gladiatorId: 1, injuryId: 12 }, { onTreat: (id) => treated.push(id) });
  assert.ok(byText(page, 'p', 'Maximum health now 75 of 100; after treating Leg wound: 90.').length === 1);
  assert.equal(submit(page).textContent, 'Confirm treatment: Leg wound');
  assert.equal(submit(page).disabled, false);
  findAll(page, (n) => n.tagName === 'FORM')[0].dispatch('submit', { preventDefault() {} });
  assert.deepEqual(treated, [12]);
});

test('without procedures the treatment is unavailable and says when the next one is ready', () => {
  const data = screen({ procedures: { available: 0, capacity: 1, nextAt: '2026-12-08T10:59:00+00:00', regenerating: [] } });
  const page = render(data, { gladiatorId: 1, injuryId: 11 }, {}, Date.parse('2026-12-08T10:00:00Z'));
  assert.equal(submit(page).disabled, true);
  assert.ok(byText(page, 'p', 'No procedures available. Next procedure in 59:00.').length === 1);
});

test('an empty state when nobody is injured; all procedures ready', () => {
  const page = render(screen({ gladiators: [], procedures: { available: 2, capacity: 2, nextAt: null, regenerating: [] } }));
  assert.ok(byText(page, 'p', 'None of your gladiators is injured').length === 1);
  assert.equal(byText(page, 'dd', 'All ready').length, 1);
  assert.equal(byTag(page, 'form').length, 0);
});

test('selection falls back when the chosen gladiator or injury is gone', () => {
  const form = createDoctorFormStore();
  form.actions.gladiatorChosen(2);
  form.actions.injuryChosen(21);
  assert.deepEqual(doctorSelection(form.getState(), [felix, brutus]).injury.id, 21);
  assert.equal(doctorSelection(form.getState(), [felix]).gladiator.id, 1, 'Brutus was healed');
  assert.equal(doctorSelection(form.getState(), [felix]).injury, null);
  form.actions.gladiatorChosen(1);
  assert.equal(form.getState().injuryId, null, 'choosing another gladiator clears the injury');
  assert.equal(maxHealthAfter(felix, felix.injuries[0]), 85, 'the example from the task: 75 → 85');
  assert.equal(formatCountdown(3_723_000), '1:02:03');
});

// A real log from the PHP simulator with a critical hit that injured a fighter.
const log = JSON.parse(readFileSync(new URL('./fixtures/injury-battle-log.json', import.meta.url), 'utf8'));

test('the replay shows critical hits and injuries exactly as the server logged them', () => {
  const injuryEvent = log.events.find((e) => e.type === 'injury');
  const index = log.events.indexOf(injuryEvent);
  const cause = log.events[index - 1];
  assert.equal(cause.type, 'hit');
  assert.equal(cause.critical, true);

  const replay = createReplay(log);
  const frame = replay.frameAt(injuryEvent.t);
  assert.ok(frame.floaters.some((f) => f.f === cause.target && f.text === `Critical -${cause.damage}`));
  assert.ok(frame.floaters.some((f) => f.f === injuryEvent.f && f.text === `Injured: ${injuryEvent.name}` && f.kind === 'injury'));
  assert.deepEqual(frame.fighters[injuryEvent.f].injuries, [{ name: injuryEvent.name, part: injuryEvent.part, penalty: injuryEvent.penalty }]);
  assert.deepEqual(replay.frameAt(Math.max(0, injuryEvent.t - 1)).fighters[injuryEvent.f].injuries, [], 'not before it happened');

  const names = log.fighters;
  assert.equal(describeEvent(injuryEvent, names),
    `${names[injuryEvent.f].name} is injured: Arm wound (arm), -10 maximum health after the fight.`);
  assert.match(describeEvent(cause, names), /lands a critical hit on .* for \d+\./);
});
