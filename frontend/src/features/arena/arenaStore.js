import { createStore } from '../../core/state/store.js';
import { createResourceStore, loadResource } from '../../core/state/resource.js';

/** Arena overview: formats, classes, strategies, rewards, open requests, recent battles. */
export const createArenaStore = createResourceStore;

export function loadArena(store, http, options) {
  return loadResource(store, () => http.get('/api/arena'), options);
}

/**
 * Server data identified by a key (a request or battle id). Switching to another key drops the old
 * data so one request is never shown under another's address; reloading the same key keeps it visible.
 */
export function createKeyedResourceStore() {
  return createStore(
    { key: null, status: 'idle', data: null, error: null },
    {
      loading: (state, key) => (state.key === key
        ? { status: 'loading', error: null }
        : { key, status: 'loading', data: null, error: null }),
      loaded: (state, key, data) => (state.key === key ? { status: 'ready', data, error: null } : {}),
      failed: (state, key, message) => (state.key === key ? { status: 'error', error: message } : {}),
    },
  );
}

/**
 * @param {ReturnType<typeof createKeyedResourceStore>} store
 * @param {string} key
 * @param {() => Promise<any>} fetcher
 * @param {{ force?: boolean }} [options]
 */
export async function loadKeyed(store, key, fetcher, { force = false } = {}) {
  const state = store.getState();
  if (state.key === key && (state.status === 'loading' || (state.status === 'ready' && !force))) {
    return;
  }
  store.actions.loading(key);
  try {
    store.actions.loaded(key, await fetcher());
  } catch (error) {
    store.actions.failed(key, error.message);
  }
}

export function loadRequest(store, http, id, options) {
  return loadKeyed(store, String(id), () => http.get(`/api/arena/requests/${encodeURIComponent(id)}`), options);
}

export function loadBattle(store, http, id, options) {
  return loadKeyed(store, String(id), () => http.get(`/api/battles/${encodeURIComponent(id)}`), options);
}

/** The arena action in progress (one at a time) and its last error. */
export function createArenaActionStore() {
  return createStore(
    { pending: null, error: null },
    {
      started: (_state, name) => ({ pending: name, error: null }),
      finished: () => ({ pending: null, error: null }),
      failed: (_state, error) => ({ pending: null, error }),
      cleared: () => ({ error: null }),
    },
  );
}

/**
 * Runs one arena action. The server decides whether it is allowed; the client shows its message.
 *
 * @param {ReturnType<typeof createArenaActionStore>} actionStore
 * @param {string} name
 * @param {() => Promise<any>} perform
 * @returns {Promise<{ ok: boolean, result?: any }>}
 */
export async function runArenaAction(actionStore, name, perform) {
  if (actionStore.getState().pending !== null) {
    return { ok: false };
  }
  actionStore.actions.started(name);
  try {
    const result = await perform();
    actionStore.actions.finished();
    return { ok: true, result };
  } catch (error) {
    actionStore.actions.failed(error.message);
    return { ok: false };
  }
}

/**
 * Form state of the arena pages (controlled inputs).
 *  - createClasses: classes ticked in the "new request" form (null = not touched yet: all allowed);
 *  - lineup: the draft lineup for one request, until saved.
 */
export function createArenaFormStore() {
  return createStore(
    { createClasses: null, lineup: { requestId: null, gladiatorId: null, strategy: null } },
    {
      classToggled: (state, classId, allClassIds) => {
        const current = state.createClasses ?? allClassIds;
        const next = current.includes(classId) ? current.filter((id) => id !== classId) : [...current, classId];
        return { createClasses: allClassIds.filter((id) => next.includes(id)) };
      },
      createReset: () => ({ createClasses: null }),
      lineupChanged: (state, requestId, changes) => ({
        lineup: {
          ...(state.lineup.requestId === requestId ? state.lineup : { gladiatorId: null, strategy: null }),
          requestId,
          ...changes,
        },
      }),
      lineupReset: () => ({ lineup: { requestId: null, gladiatorId: null, strategy: null } }),
    },
  );
}

/** Gladiators that may stand in a request: allowed class and some health left. */
export function eligibleGladiators(roster, request) {
  const allowed = new Set(request.allowedClasses.map((c) => c.id));
  return (roster ?? []).filter((g) => allowed.has(g.class.id) && g.health.current > 0);
}

/**
 * The lineup shown in the form: the unsaved draft, else the saved lineup, else sensible defaults.
 */
export function lineupDraft(form, request, eligible) {
  const mine = request.sides.find((side) => side.mine);
  const saved = mine?.lineup ?? null;
  const draft = form.lineup.requestId === String(request.id) ? form.lineup : { gladiatorId: null, strategy: null };
  return {
    gladiatorId: draft.gladiatorId ?? saved?.gladiator.id ?? eligible[0]?.id ?? null,
    strategy: draft.strategy ?? saved?.strategy?.id ?? 'balanced',
  };
}

/** Human description of a request's state for the viewer. */
export function requestStatusText(request) {
  if (request.status === 'cancelled') {
    return 'Cancelled';
  }
  if (request.status === 'fought') {
    return 'Fought';
  }
  if (!request.joiner) {
    return 'Waiting for an opponent';
  }
  const [mine, theirs] = request.role === 'joiner' ? [request.sides[1], request.sides[0]] : [request.sides[0], request.sides[1]];
  if (!mine.lineup) {
    return 'Choose your gladiator';
  }
  if (!theirs.lineup) {
    return 'Waiting for the opponent’s gladiator';
  }
  if (!mine.ready) {
    return 'Confirm when ready';
  }
  return 'Waiting for the opponent to confirm';
}
