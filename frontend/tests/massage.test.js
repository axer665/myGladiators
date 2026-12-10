import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { installFakeDocument } from './helpers/fake-dom.js';
import { byTag, byText, findAll } from './helpers/query.js';
import { createElement } from '../src/core/vdom/vdom.js';
import { MassagePage } from '../src/pages/massagePage.js';
import { createMassageFormStore, energyAt, energyCost, healingPlan, massageSelection } from '../src/features/massage/massageStore.js';

beforeEach(() => {
  installFakeDocument();
});

const secutor = { id: 'secutor', name: 'Secutor', role: 'Pursuer.' };
const felix = {
  id: 1, name: 'Felix', class: secutor, health: { current: 40, max: 75, base: 100 },
  injuries: [{ id: 11, type: 'leg_wound', name: 'Leg wound', description: 'A deep cut.', bodyPart: 'leg', penalty: 25, receivedAt: '2026-12-08T09:00:00+00:00', battleId: 7 }],
};
const brutus = { id: 2, name: 'Brutus', class: secutor, health: { current: 90, max: 100, base: 100 }, injuries: [] };

function screen(therapist = {}, gladiators = [felix, brutus]) {
  return {
    serverTime: '2026-12-08T10:00:00+00:00',
    building: { type: 'massage_room', name: 'Massage room', level: 3 },
    therapist: { energy: 12, energyExact: 12.5, maxEnergy: 100, energyPerHour: 20, healthPerEnergy: 2, nextPointAt: '2026-12-08T10:01:30.000+00:00', ...therapist },
    gladiators,
  };
}

function render(data, form = { gladiatorId: null, amount: null }, handlers = {}, serverNow = undefined) {
  return createElement(MassagePage({
    massageState: { status: 'ready', data, error: null },
    formState: form,
    actionState: { pending: null, error: null },
    serverNow,
    onRetry: () => {},
    onChooseGladiator: () => {},
    onChooseAmount: () => {},
    onHeal: () => {},
    ...handlers,
  }));
}

const slider = (page) => findAll(page, (n) => n.tagName === 'INPUT' && n.getAttribute('type') === 'range')[0];
const submit = (page) => byTag(page, 'button').find((b) => b.getAttribute('type') === 'submit');

test('the therapist panel shows energy, regeneration and progress to the next point', () => {
  const page = render(screen());
  assert.equal(byText(page, 'h2', 'Massage room · level 3').length, 1);
  assert.equal(byText(page, 'dd', '12 / 100').length, 1);
  assert.equal(byText(page, 'dd', '20 energy per hour').length, 1);
  assert.equal(byText(page, 'dd', '2 health per energy').length, 1);
  assert.equal(byText(page, 'dd', '50% · in 1:30').length, 1);
  const tabs = byTag(page, 'a').filter((a) => a.className.includes('tabs__tab'));
  assert.ok(tabs.find((a) => a.textContent === 'Massage room').className.includes('tabs__tab--active'));
});

test('energy counts on with the server clock, never above the maximum', () => {
  const data = screen();
  const start = Date.parse(data.serverTime);
  assert.equal(energyAt(data, start), 12.5);
  assert.equal(energyAt(data, start + 90_000), 13, '20 per hour = one point every 3 minutes');
  assert.equal(energyAt(data, start + 86_400_000), 100);
  const page = render(data, undefined, {}, start + 90_000);
  assert.equal(byText(page, 'dd', '13 / 100').length, 1);
});

test('gladiators who need healing are listed with class, health and injuries', () => {
  const chosen = [];
  const page = render(screen(), undefined, { onChooseGladiator: (id) => chosen.push(id) });
  const buttons = findAll(page, (n) => n.tagName === 'BUTTON' && n.className.includes('doctor__gladiator'));
  assert.deepEqual(buttons.map((b) => b.textContent), [
    'Felix Secutor · health 40/75 · injured: Leg wound',
    'Brutus Secutor · health 90/100',
  ]);
  buttons[1].dispatch('click');
  assert.deepEqual(chosen, [2]);
  assert.ok(byText(page, 'p', 'Injuries hold maximum health at 75 of 100 (Leg wound). The massage cannot go above it.').length === 1);
});

test('the slider is limited by missing health and by affordable healing', () => {
  // Felix misses 35; 12 energy at 2 health per energy pays for 24.
  let page = render(screen());
  assert.equal(slider(page).getAttribute('max'), '24');
  assert.equal(slider(page).value, '24', 'starts at the most the player can have');
  assert.ok(byText(page, 'p', "Missing 35 health; the therapist's energy covers 24 now.").length === 1);

  // Brutus misses 10, which the energy covers.
  page = render(screen(), { gladiatorId: 2, amount: null });
  assert.equal(slider(page).getAttribute('max'), '10');
});

test('moving the slider shows amount, resulting health, cost and remaining energy', () => {
  const amounts = [];
  const healed = [];
  let page = render(screen(), { gladiatorId: 1, amount: null }, { onChooseAmount: (a) => amounts.push(a) });
  slider(page).value = '7';
  slider(page).dispatch('input', { target: { value: '7' } });
  assert.deepEqual(amounts, [7]);

  page = render(screen(), { gladiatorId: 1, amount: 7 }, { onHeal: (t) => healed.push(t) });
  assert.equal(byText(page, 'span', 'Health to restore: 7').length, 1);
  // Resulting health, cost = ceil(7 / 2), energy left = 12 - 4.
  assert.deepEqual(byTag(page, 'dd').slice(-3).map((d) => d.textContent), ['47 / 75', '4', '8']);
  assert.equal(submit(page).textContent, 'Confirm massage: +7 health');
  findAll(page, (n) => n.tagName === 'FORM')[0].dispatch('submit', { preventDefault() {} });
  assert.deepEqual(healed, [{ gladiatorId: 1, health: 7 }]);
});

test('without enough energy for one point of healing nothing can be confirmed', () => {
  const page = render(screen({ energy: 0, energyExact: 0.4 }));
  assert.equal(slider(page), undefined);
  assert.ok(byText(page, 'p', 'The therapist does not have enough energy to heal yet.').length === 1);
  assert.equal(submit(page).disabled, true);
});

test('an empty state when everybody is at full health', () => {
  const page = render(screen({ energy: 100, energyExact: 100, nextPointAt: null }, []));
  assert.ok(byText(page, 'p', 'All your gladiators are at full health.').length === 1);
  assert.equal(byText(page, 'dd', 'Energy is full').length, 1);
  assert.equal(byTag(page, 'form').length, 0);
});

test('plan and selection helpers use the same formula as the server', () => {
  assert.deepEqual([1, 3, 5, 7, 10].map((level) => energyCost(10, { 1: 1, 3: 2, 5: 3, 7: 4, 10: 5 }[level])), [10, 5, 4, 3, 2]);
  const plan = healingPlan(brutus, { amount: 999 }, 50, 1);
  assert.deepEqual(plan, { missing: 10, max: 10, amount: 10, resultingHealth: 100, cost: 10, remainingEnergy: 40 });
  const form = createMassageFormStore();
  form.actions.gladiatorChosen(2);
  form.actions.amountChosen(5);
  assert.equal(massageSelection(form.getState(), [felix, brutus]).id, 2);
  assert.equal(massageSelection(form.getState(), [felix]).id, 1, 'Brutus was healed meanwhile');
  form.actions.gladiatorChosen(1);
  assert.equal(form.getState().amount, null, 'another gladiator starts at the maximum again');
});
