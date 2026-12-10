import { createStore } from '../../core/state/store.js';
import { createResourceStore, loadResource } from '../../core/state/resource.js';

/** The doctor screen (GET /api/doctor): procedures and injured gladiators. */
export const createDoctorStore = createResourceStore;

export function loadDoctor(store, http, options) {
  return loadResource(store, () => http.get('/api/doctor'), options);
}

/** The gladiator and injury the player has picked on the doctor screen. */
export function createDoctorFormStore() {
  return createStore(
    { gladiatorId: null, injuryId: null },
    {
      gladiatorChosen: (_state, gladiatorId) => ({ gladiatorId, injuryId: null }),
      injuryChosen: (_state, injuryId) => ({ injuryId }),
      reset: () => ({ gladiatorId: null, injuryId: null }),
    },
  );
}

/**
 * What the page shows as selected: the chosen gladiator if still injured, else the first one; the chosen injury if
 * it is still active, else none.
 */
export function doctorSelection(form, gladiators) {
  const gladiator = gladiators.find((g) => g.id === form.gladiatorId) ?? gladiators[0] ?? null;
  const injury = gladiator?.injuries.find((i) => i.id === form.injuryId) ?? null;
  return { gladiator, injury };
}

/** Maximum health once the given injury is treated (the server removes exactly its penalty). */
export function maxHealthAfter(gladiator, injury) {
  return injury ? Math.min(gladiator.health.base, gladiator.health.max + injury.penalty) : gladiator.health.max;
}
