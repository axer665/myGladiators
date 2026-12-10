import { createResourceStore, loadResource } from '../../core/state/resource.js';

/** The forge screen (GET /api/forge): offers, storage and worn sets. */
export const createForgeStore = createResourceStore;

export function loadForge(store, http, options) {
  return loadResource(store, () => http.get('/api/forge'), options);
}

/** One gladiator's equipment (GET /api/gladiators/{id}/equipment). */
export const createEquipmentStore = createResourceStore;

export function loadEquipment(store, http, gladiatorId, options) {
  return loadResource(store, () => http.get(`/api/gladiators/${gladiatorId}/equipment`), options);
}

/** "+8% Strike damage" — the server's numbers, only formatted. */
export function bonusText(bonus) {
  return `+${bonus.percent}% ${bonus.name}`;
}
