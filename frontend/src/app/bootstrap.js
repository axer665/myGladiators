import { render } from '../core/vdom/vdom.js';
import { createStore } from '../core/state/store.js';
import { createHttpClient } from '../core/http/client.js';
import { createRouter } from './router.js';
import { routes } from './routes.js';
import { createSessionStore } from '../features/session/sessionStore.js';
import { createSchoolStore, loadSchool } from '../features/school/schoolStore.js';
import { createReleaseStore, createRosterStore, loadRoster, releaseGladiator } from '../features/gladiators/rosterStore.js';
import { createPurchaseStore, createTraderStore, loadTrader, purchaseOffer } from '../features/trader/traderStore.js';
import { AppLayout } from '../components/layout.js';
import { SchoolPage } from '../pages/schoolPage.js';
import { RosterPage } from '../pages/rosterPage.js';
import { GladiatorPage } from '../pages/gladiatorPage.js';
import { TraderPage } from '../pages/traderPage.js';
import { ArenaPage } from '../pages/arenaPage.js';
import { NotFoundPage } from '../pages/notFoundPage.js';

const container = document.getElementById('app');
const csrfMeta = document.querySelector('meta[name="csrf-token"]');

// Separate stores per concern.
const session = createSessionStore(csrfMeta ? csrfMeta.getAttribute('content') : '');
const school = createSchoolStore();
const roster = createRosterStore();
const release = createReleaseStore();
const trader = createTraderStore();
const purchase = createPurchaseStore();
const route = createStore(
  { name: null, params: {}, path: '/' },
  { changed: (_state, match, path) => ({ name: match.name, params: match.params, path }) },
);

const http = createHttpClient({
  getCsrfToken: () => session.getState().csrfToken,
  // The session ended (logout in another tab, expiry): go back to the login page.
  onUnauthenticated: () => window.location.assign('/login'),
});

const reload = {
  school: () => loadSchool(school, http, { force: true }),
  roster: () => loadRoster(roster, http, { force: true }),
  trader: () => loadTrader(trader, http, { force: true }),
};

async function onBuy(offerId) {
  await purchaseOffer(purchase, http, offerId, () => Promise.all([reload.trader(), reload.school(), reload.roster()]));
}

async function onRelease(gladiator) {
  if (!window.confirm(`Release ${gladiator.name}? They will leave your school for good, and you get no denarii back.`)) {
    return;
  }
  release.actions.started(gladiator.id);
  try {
    await releaseGladiator(http, gladiator.id);
    release.actions.finished();
    router.navigate('/school/gladiators');
    await Promise.all([reload.roster(), reload.school()]);
  } catch (error) {
    release.actions.failed(error.message);
  }
}

function currentPage() {
  const { name, params } = route.getState();
  switch (name) {
    case 'school':
      return SchoolPage({ schoolState: school.getState(), onRetry: reload.school });
    case 'gladiators':
      return RosterPage({ rosterState: roster.getState(), schoolState: school.getState(), onRetry: reload.roster });
    case 'gladiator':
      return GladiatorPage({
        id: params.id,
        rosterState: roster.getState(),
        releaseState: release.getState(),
        onRetry: reload.roster,
        onRelease,
      });
    case 'trader':
      return TraderPage({
        traderState: trader.getState(),
        schoolState: school.getState(),
        purchaseState: purchase.getState(),
        onRetry: reload.trader,
        onBuy,
      });
    case 'arena':
      return ArenaPage();
    default:
      return NotFoundPage();
  }
}

function renderApp() {
  render(container, AppLayout({
    session: session.getState(),
    route: route.getState(),
    page: currentPage(),
  }));
}

// Batch several store updates in the same tick into one render.
let renderScheduled = false;
function scheduleRender() {
  if (renderScheduled) {
    return;
  }
  renderScheduled = true;
  queueMicrotask(() => {
    renderScheduled = false;
    renderApp();
  });
}

for (const store of [session, school, roster, release, trader, purchase, route]) {
  store.subscribe(scheduleRender);
}

// Reload the trader when the next batch arrives while the page is open.
let batchTimer = null;
function scheduleBatchRefresh() {
  clearTimeout(batchTimer);
  const nextBatchAt = trader.getState().data?.nextBatchAt;
  if (route.getState().name !== 'trader' || !nextBatchAt) {
    return;
  }
  const delay = Math.max(1000, new Date(nextBatchAt).getTime() - Date.now() + 1000);
  batchTimer = setTimeout(() => reload.trader(), Math.min(delay, 2 ** 31 - 1));
}
trader.select((state) => state.data, scheduleBatchRefresh);

// Server data is refreshed on every visit to a page; the previous data stays visible meanwhile.
const router = createRouter({
  routes,
  onChange: (match, path) => {
    route.actions.changed(match, path);
    purchase.actions.cleared();
    scheduleBatchRefresh();

    switch (match.name) {
      case 'school':
        reload.school();
        break;
      case 'gladiators':
        reload.school();
        reload.roster();
        break;
      case 'gladiator':
        reload.roster();
        break;
      case 'trader':
        reload.school();
        reload.trader();
        break;
      default:
        break;
    }
  },
});

async function start() {
  try {
    session.actions.loaded(await http.get('/api/session'));
  } catch (error) {
    session.actions.failed(error.message);
  }
  router.start();
  renderApp();
}

start();
