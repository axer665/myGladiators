/**
 * Small state container.
 *
 * - State is replaced, never mutated: each action returns a partial update that is
 *   merged into a new frozen state object.
 * - State only changes through the actions declared when the store is created.
 * - Subscribers are notified once per effective change, in subscription order.
 * - `select` notifies only when the selected slice changes (Object.is).
 *
 * Keep separate stores for separate concerns (session, school, arena, replay).
 * Server data in a store is a cache for display; the server stays authoritative.
 */

/**
 * @template S
 * @param {S} initialState
 * @param {Record<string, (state: S, ...args: any[]) => Partial<S>|null|undefined>} actions
 */
export function createStore(initialState, actions) {
  let state = Object.freeze({ ...initialState });
  const listeners = new Set();

  function getState() {
    return state;
  }

  function subscribe(listener) {
    listeners.add(listener);
    return () => listeners.delete(listener);
  }

  function select(selector, listener) {
    let current = selector(state);
    return subscribe((next) => {
      const selected = selector(next);
      if (!Object.is(selected, current)) {
        const previous = current;
        current = selected;
        listener(selected, previous);
      }
    });
  }

  function dispatch(name, args) {
    const update = actions[name](state, ...args);
    if (!update) {
      return;
    }

    const changed = Object.keys(update).some((key) => !Object.is(update[key], state[key]));
    if (!changed) {
      return;
    }

    const previous = state;
    state = Object.freeze({ ...state, ...update });
    for (const listener of [...listeners]) {
      listener(state, previous, name);
    }
  }

  const boundActions = {};
  for (const name of Object.keys(actions)) {
    boundActions[name] = (...args) => dispatch(name, args);
  }

  return { getState, subscribe, select, actions: Object.freeze(boundActions) };
}
