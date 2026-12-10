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
 *  - createFormat: format chosen in the "new request" form (null = not touched yet: the first format);
 *  - createClasses: classes ticked in the "new request" form (null = not touched yet: all allowed);
 *  - lineup: unsaved changes to one request's lineup, by slot ({ gladiatorId?, strategy? } each).
 */
export function createArenaFormStore() {
  return createStore(
    { createFormat: null, createClasses: null, lineup: { requestId: null, slots: {} } },
    {
      formatChosen: (state, format) => ({ createFormat: format }),
      classToggled: (state, classId, allClassIds) => {
        const current = state.createClasses ?? allClassIds;
        const next = current.includes(classId) ? current.filter((id) => id !== classId) : [...current, classId];
        return { createClasses: allClassIds.filter((id) => next.includes(id)) };
      },
      createReset: () => ({ createFormat: null, createClasses: null }),
      lineupChanged: (state, requestId, slot, changes) => {
        const slots = state.lineup.requestId === requestId ? state.lineup.slots : {};
        return { lineup: { requestId, slots: { ...slots, [slot]: { ...slots[slot], ...changes } } } };
      },
      lineupReset: () => ({ lineup: { requestId: null, slots: {} } }),
    },
  );
}

/** Gladiators that may stand in a request: allowed class and some health left. */
export function eligibleGladiators(roster, request) {
  const allowed = new Set(request.allowedClasses.map((c) => c.id));
  return (roster ?? []).filter((g) => allowed.has(g.class.id) && g.health.current > 0);
}

/**
 * The lineup shown in the form, one entry per slot (request.teamSize): the unsaved draft, else the saved lineup,
 * else sensible defaults (different eligible gladiators in roster order, Balanced).
 *
 * @returns {Array<{ gladiatorId: number|null, strategy: string }>}
 */
export function lineupDraft(form, request, eligible) {
  const mine = request.sides.find((side) => side.mine);
  const saved = mine?.lineup ?? [];
  const draft = form.lineup.requestId === String(request.id) ? form.lineup.slots : {};
  return Array.from({ length: request.teamSize ?? 1 }, (_, slot) => ({
    gladiatorId: draft[slot]?.gladiatorId ?? saved[slot]?.gladiator.id ?? eligible[slot]?.id ?? null,
    strategy: draft[slot]?.strategy ?? saved[slot]?.strategy?.id ?? 'balanced',
  }));
}

/** Whether the draft equals the saved lineup. */
export function lineupSaved(draft, request) {
  const saved = request.sides.find((side) => side.mine)?.lineup;
  return Boolean(saved) && saved.length === draft.length
    && draft.every((member, slot) => saved[slot].gladiator.id === member.gladiatorId && saved[slot].strategy?.id === member.strategy);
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
  const plural = (request.teamSize ?? 1) > 1;
  if (!mine.lineup) {
    return plural ? 'Choose your gladiators' : 'Choose your gladiator';
  }
  if (!theirs.lineup) {
    return plural ? 'Waiting for the opponent’s lineup' : 'Waiting for the opponent’s gladiator';
  }
  if (!mine.ready) {
    return 'Confirm when ready';
  }
  return 'Waiting for the opponent to confirm';
}
