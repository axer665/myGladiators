import { createStore } from '../../core/state/store.js';
import { createResourceStore, loadResource } from '../../core/state/resource.js';

/** The slave trader's current batch: { batchStartedAt, nextBatchAt, offers }. */
export const createTraderStore = createResourceStore;

export function loadTrader(store, http, options) {
  return loadResource(store, () => http.get('/api/trader/offers'), options);
}

/** State of the purchase the player is making (one at a time). */
export function createPurchaseStore() {
  return createStore(
    { pendingOfferId: null, message: null, error: null },
    {
      started: (_state, offerId) => ({ pendingOfferId: offerId, message: null, error: null }),
      succeeded: (_state, message) => ({ pendingOfferId: null, message, error: null }),
      failed: (_state, error) => ({ pendingOfferId: null, message: null, error }),
      cleared: () => ({ message: null, error: null }),
    },
  );
}

/**
 * Buys an offer. The server decides whether the purchase is allowed (coins,
 * barracks space, offer still available); the client only shows the outcome.
 *
 * @param {ReturnType<typeof createPurchaseStore>} purchase
 * @param {{ post: Function }} http
 * @param {number} offerId
 * @param {() => Promise<unknown>} refresh reloads everything a purchase changes
 */
export async function purchaseOffer(purchase, http, offerId, refresh) {
  if (purchase.getState().pendingOfferId !== null) {
    return;
  }

  purchase.actions.started(offerId);
  try {
    const result = await http.post(`/api/trader/offers/${encodeURIComponent(offerId)}/purchase`);
    purchase.actions.succeeded(`${result.gladiator.name} has joined your school.`);
  } catch (error) {
    purchase.actions.failed(error.message);
  }
  await refresh();
}
