import { createStore } from '../../core/state/store.js';
import { createResourceStore, loadResource } from '../../core/state/resource.js';

/** State of a release in progress. */
export function createReleaseStore() {
  return createStore(
    { pendingId: null, error: null },
    {
      started: (_state, id) => ({ pendingId: id, error: null }),
      finished: () => ({ pendingId: null, error: null }),
      failed: (_state, error) => ({ pendingId: null, error }),
    },
  );
}

/** The school's active gladiators. */
export const createRosterStore = createResourceStore;

export function loadRoster(store, http, options) {
  return loadResource(store, () => http.get('/api/gladiators'), options);
}

/**
 * Releases a gladiator. The server checks ownership and every rule.
 * @param {{ post: Function }} http
 * @param {number} id
 */
export function releaseGladiator(http, id) {
  return http.post(`/api/gladiators/${encodeURIComponent(id)}/release`);
}

/**
 * @param {{ data: Array<{id: number}>|null }} rosterState
 * @param {string|number} id
 */
export function findGladiator(rosterState, id) {
  return rosterState.data?.find((gladiator) => String(gladiator.id) === String(id)) ?? null;
}
