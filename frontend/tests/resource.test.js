import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createResourceStore, loadResource } from '../src/core/state/resource.js';
import { createPurchaseStore, purchaseOffer } from '../src/features/trader/traderStore.js';
import { findGladiator } from '../src/features/gladiators/rosterStore.js';

test('loadResource stores data and skips reloading unless forced', async () => {
  const store = createResourceStore();
  let calls = 0;
  const fetcher = async () => ({ call: ++calls });

  await loadResource(store, fetcher);
  await loadResource(store, fetcher);
  assert.deepEqual(store.getState(), { status: 'ready', data: { call: 1 }, error: null });

  await loadResource(store, fetcher, { force: true });
  assert.deepEqual(store.getState().data, { call: 2 });
});

test('data stays visible while reloading', async () => {
  const store = createResourceStore();
  await loadResource(store, async () => 'old');

  let resolve;
  const pending = loadResource(store, () => new Promise((r) => { resolve = r; }), { force: true });

  assert.equal(store.getState().status, 'loading');
  assert.equal(store.getState().data, 'old');
  resolve('new');
  await pending;
  assert.equal(store.getState().data, 'new');
});

test('a load in flight is not started twice', async () => {
  const store = createResourceStore();
  let calls = 0;
  let resolve;
  const fetcher = () => { calls++; return new Promise((r) => { resolve = r; }); };

  const first = loadResource(store, fetcher);
  await loadResource(store, fetcher, { force: true });
  resolve('x');
  await first;

  assert.equal(calls, 1);
});

test('failures keep the previous data and record the error', async () => {
  const store = createResourceStore();
  await loadResource(store, async () => 'kept');

  await loadResource(store, async () => { throw new Error('Server unavailable'); }, { force: true });

  assert.deepEqual(store.getState(), { status: 'error', data: 'kept', error: 'Server unavailable' });
});

test('purchaseOffer reports success and refreshes', async () => {
  const purchase = createPurchaseStore();
  const posted = [];
  let refreshed = false;
  const http = { post: async (url) => { posted.push(url); return { gladiator: { name: 'Felix' } }; } };

  await purchaseOffer(purchase, http, 7, async () => { refreshed = true; });

  assert.deepEqual(posted, ['/api/trader/offers/7/purchase']);
  assert.equal(refreshed, true);
  assert.deepEqual(purchase.getState(), { pendingOfferId: null, message: 'Felix has joined your school.', error: null });
});

test('purchaseOffer shows the server error and still refreshes', async () => {
  const purchase = createPurchaseStore();
  let refreshed = false;
  const http = { post: async () => { throw new Error('You do not have enough denarii.'); } };

  await purchaseOffer(purchase, http, 7, async () => { refreshed = true; });

  assert.equal(purchase.getState().error, 'You do not have enough denarii.');
  assert.equal(refreshed, true);
});

test('only one purchase runs at a time', async () => {
  const purchase = createPurchaseStore();
  let posts = 0;
  let resolve;
  const http = { post: () => { posts++; return new Promise((r) => { resolve = r; }); } };

  const first = purchaseOffer(purchase, http, 1, async () => {});
  await purchaseOffer(purchase, http, 2, async () => {});
  resolve({ gladiator: { name: 'A' } });
  await first;

  assert.equal(posts, 1);
});

test('findGladiator matches ids given as strings from the URL', () => {
  const state = { data: [{ id: 3, name: 'A' }, { id: 12, name: 'B' }] };

  assert.equal(findGladiator(state, '12').name, 'B');
  assert.equal(findGladiator(state, '99'), null);
  assert.equal(findGladiator({ data: null }, '1'), null);
});
