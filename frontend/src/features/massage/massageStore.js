import { createStore } from '../../core/state/store.js';
import { createResourceStore, loadResource } from '../../core/state/resource.js';

/** The massage room screen (GET /api/massage-room). */
export const createMassageStore = createResourceStore;

export function loadMassage(store, http, options) {
  return loadResource(store, () => http.get('/api/massage-room'), options);
}

/** The gladiator and amount the player has picked. amount null = the most the slider allows. */
export function createMassageFormStore() {
  return createStore(
    { gladiatorId: null, amount: null },
    {
      gladiatorChosen: (_state, gladiatorId) => ({ gladiatorId, amount: null }),
      amountChosen: (_state, amount) => ({ amount }),
      reset: () => ({ gladiatorId: null, amount: null }),
    },
  );
}

/**
 * Therapist energy as of `now` (ms), counted on from the server's value at serverTime. Display only: the server
 * recomputes it for every treatment.
 */
export function energyAt(data, now) {
  const { therapist } = data;
  const elapsed = Math.max(0, now - Date.parse(data.serverTime));
  return Math.min(therapist.maxEnergy, therapist.energyExact + (therapist.energyPerHour * elapsed) / 3_600_000);
}

/** energy_cost = ceil(health / efficiency) — the same formula the server uses. */
export function energyCost(health, healthPerEnergy) {
  return Math.ceil(health / healthPerEnergy);
}

/**
 * The healing plan shown next to the slider: limits, chosen amount and its consequences.
 */
export function healingPlan(gladiator, form, energy, healthPerEnergy) {
  const missing = gladiator.health.max - gladiator.health.current;
  const affordable = Math.floor(energy) * healthPerEnergy;
  const max = Math.max(0, Math.min(missing, affordable));
  const amount = max === 0 ? 0 : Math.min(max, Math.max(1, form.amount ?? max));
  const cost = amount === 0 ? 0 : energyCost(amount, healthPerEnergy);
  return {
    missing,
    max,
    amount,
    resultingHealth: gladiator.health.current + amount,
    cost,
    remainingEnergy: Math.floor(energy) - cost,
  };
}

/** The chosen gladiator if it still needs healing, else the first one. */
export function massageSelection(form, gladiators) {
  return gladiators.find((g) => g.id === form.gladiatorId) ?? gladiators[0] ?? null;
}
