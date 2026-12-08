import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createStore } from '../src/core/state/store.js';

function counterStore() {
  return createStore(
    { count: 0, label: 'x' },
    {
      increment: (state, by = 1) => ({ count: state.count + by }),
      setLabel: (_state, label) => ({ label }),
      noop: () => null,
    },
  );
}

test('actions produce a new frozen state', () => {
  const store = counterStore();
  const before = store.getState();

  store.actions.increment(2);

  assert.equal(store.getState().count, 2);
  assert.equal(before.count, 0, 'previous state is untouched');
  assert.ok(Object.isFrozen(store.getState()));
  assert.throws(() => {
    'use strict';
    store.getState().count = 99;
  });
});

test('subscribers receive next state, previous state, and action name', () => {
  const store = counterStore();
  const calls = [];
  store.subscribe((next, previous, action) => calls.push([next.count, previous.count, action]));

  store.actions.increment();
  store.actions.increment(5);

  assert.deepEqual(calls, [[1, 0, 'increment'], [6, 1, 'increment']]);
});

test('no notification when an action changes nothing', () => {
  const store = counterStore();
  let calls = 0;
  store.subscribe(() => calls++);

  store.actions.noop();
  store.actions.setLabel('x');
  store.actions.increment(0);

  assert.equal(calls, 0);
});

test('unsubscribe stops notifications', () => {
  const store = counterStore();
  let calls = 0;
  const unsubscribe = store.subscribe(() => calls++);

  store.actions.increment();
  unsubscribe();
  store.actions.increment();

  assert.equal(calls, 1);
});

test('select only fires when the selected slice changes', () => {
  const store = counterStore();
  const labels = [];
  store.select((state) => state.label, (label, previous) => labels.push([label, previous]));

  store.actions.increment();
  store.actions.setLabel('y');
  store.actions.increment();

  assert.deepEqual(labels, [['y', 'x']]);
});

test('actions are the only way to change state', () => {
  const store = counterStore();

  assert.ok(Object.isFrozen(store.actions));
  assert.equal(typeof store.setState, 'undefined');
});

test('a listener may dispatch without breaking other listeners', () => {
  const store = counterStore();
  const seen = [];
  store.subscribe((state) => {
    if (state.count === 1) {
      store.actions.setLabel('from listener');
    }
  });
  store.subscribe((state) => seen.push(state.label));

  store.actions.increment();

  assert.equal(store.getState().label, 'from listener');
  assert.ok(seen.includes('from listener'));
});
