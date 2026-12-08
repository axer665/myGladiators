import { test } from 'node:test';
import assert from 'node:assert/strict';
import { compileRoutes, matchRoute, normalizePath, createRouter } from '../src/app/router.js';

const routes = compileRoutes([
  { name: 'school', path: '/school' },
  { name: 'arena', path: '/arena' },
  { name: 'match', path: '/arena/:id' },
  { name: 'nested', path: '/a/:first/b/:second' },
]);

test('matches static routes', () => {
  assert.deepEqual(matchRoute(routes, '/school'), { name: 'school', params: {} });
});

test('extracts and decodes parameters', () => {
  assert.deepEqual(matchRoute(routes, '/arena/42'), { name: 'match', params: { id: '42' } });
  assert.deepEqual(matchRoute(routes, '/a/x%20y/b/z'), { name: 'nested', params: { first: 'x y', second: 'z' } });
});

test('ignores trailing and duplicate slashes', () => {
  assert.equal(normalizePath('//school/'), '/school');
  assert.deepEqual(matchRoute(routes, '/school/'), { name: 'school', params: {} });
});

test('returns null for unknown paths and partial matches', () => {
  assert.equal(matchRoute(routes, '/missing'), null);
  assert.equal(matchRoute(routes, '/arena/1/extra'), null);
  assert.equal(matchRoute(routes, '/schoolhouse'), null);
});

function fakeWindow(pathname) {
  const listeners = {};
  const win = {
    location: { pathname, href: `http://localhost${pathname}`, origin: 'http://localhost' },
    history: {
      pushState: (_state, _title, path) => {
        win.location.pathname = path;
        win.location.href = `http://localhost${path}`;
      },
    },
    addEventListener: (type, fn) => { listeners[type] = fn; },
    removeEventListener: (type) => { delete listeners[type]; },
    document: { addEventListener() {}, removeEventListener() {} },
    listeners,
  };
  return win;
}

test('router resolves the current path on start and on navigate', () => {
  const win = fakeWindow('/school');
  const changes = [];
  const router = createRouter({
    routes: [{ name: 'school', path: '/school' }, { name: 'arena', path: '/arena' }],
    onChange: (match, path) => changes.push([match.name, path]),
    win,
  });

  router.start();
  router.navigate('/arena');
  router.navigate('/nowhere');

  assert.deepEqual(changes, [['school', '/school'], ['arena', '/arena'], ['not-found', '/nowhere']]);
  assert.equal(win.location.pathname, '/nowhere');
});

test('router follows browser back/forward (popstate)', () => {
  const win = fakeWindow('/school');
  const changes = [];
  const router = createRouter({
    routes: [{ name: 'school', path: '/school' }, { name: 'arena', path: '/arena' }],
    onChange: (match) => changes.push(match.name),
    win,
  });
  router.start();

  win.location.pathname = '/arena';
  win.listeners.popstate();

  assert.deepEqual(changes, ['school', 'arena']);
});
