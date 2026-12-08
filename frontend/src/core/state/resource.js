import { createStore } from './store.js';

/**
 * A store for one piece of server data: { status, data, error }.
 * While reloading, the previous data stays available so pages do not flash.
 */
export function createResourceStore() {
  return createStore(
    { status: 'idle', data: null, error: null },
    {
      loading: () => ({ status: 'loading', error: null }),
      loaded: (_state, data) => ({ status: 'ready', data, error: null }),
      failed: (_state, message) => ({ status: 'error', error: message }),
    },
  );
}

/**
 * Loads data into a resource store. Skips the request if a load is in flight,
 * or if data is already loaded and `force` is not set.
 *
 * @param {ReturnType<typeof createResourceStore>} store
 * @param {() => Promise<any>} fetcher
 * @param {{ force?: boolean }} [options]
 */
export async function loadResource(store, fetcher, { force = false } = {}) {
  const { status } = store.getState();
  if (status === 'loading' || (status === 'ready' && !force)) {
    return;
  }

  store.actions.loading();
  try {
    store.actions.loaded(await fetcher());
  } catch (error) {
    store.actions.failed(error.message);
  }
}
