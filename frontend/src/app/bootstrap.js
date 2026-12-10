import { render } from '../core/vdom/vdom.js';
import { createStore } from '../core/state/store.js';
import { createHttpClient } from '../core/http/client.js';
import { createRouter } from './router.js';
import { routes } from './routes.js';
import { createSessionStore } from '../features/session/sessionStore.js';
import { createSchoolStore, loadSchool } from '../features/school/schoolStore.js';
import { createReleaseStore, createRosterStore, loadRoster, releaseGladiator } from '../features/gladiators/rosterStore.js';
import { createPurchaseStore, createTraderStore, loadTrader, purchaseOffer } from '../features/trader/traderStore.js';
import {
  createArenaActionStore,
  createArenaFormStore,
  createArenaStore,
  createKeyedResourceStore,
  loadArena,
  loadBattle,
  loadRequest,
  runArenaAction,
} from '../features/arena/arenaStore.js';
import { createReplay } from '../features/battle/replay.js';
import { createReplayPlayer } from '../features/battle/player.js';
import { AppLayout } from '../components/layout.js';
import { SchoolPage } from '../pages/schoolPage.js';
import { RosterPage } from '../pages/rosterPage.js';
import { GladiatorPage } from '../pages/gladiatorPage.js';
import { TraderPage } from '../pages/traderPage.js';
import { ArenaPage } from '../pages/arenaPage.js';
import { ArenaRequestPage } from '../pages/arenaRequestPage.js';
import { BattlePage } from '../pages/battlePage.js';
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
const arena = createArenaStore();
const arenaRequest = createKeyedResourceStore();
const battle = createKeyedResourceStore();
const arenaAction = createArenaActionStore();
const arenaForm = createArenaFormStore();
const replay = createStore(
  { tick: 0, playing: false, speed: 1, error: null },
  {
    changed: (_state, { tick, playing, speed }) => ({ tick, playing, speed }),
    failed: (_state, error) => ({ error }),
    reset: () => ({ tick: 0, playing: false, speed: 1, error: null }),
  },
);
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
  arena: () => loadArena(arena, http, { force: true }),
  request: () => loadRequest(arenaRequest, http, route.getState().params.id, { force: true }),
  battle: () => loadBattle(battle, http, route.getState().params.id, { force: true }),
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

// Arena actions. The server decides whether each is allowed; the page shows its answer.
async function onCreate(format, allowedClasses) {
  const { ok, result } = await runArenaAction(arenaAction, 'create',
    () => http.post('/api/arena/requests', { format, allowedClasses }));
  if (ok) {
    arenaForm.actions.createReset();
    router.navigate(`/arena/requests/${result.id}`);
  }
}

async function onJoin(requestId) {
  const { ok } = await runArenaAction(arenaAction, `join:${requestId}`,
    () => http.post(`/api/arena/requests/${requestId}/join`));
  if (ok) {
    router.navigate(`/arena/requests/${requestId}`);
  } else if (route.getState().name === 'arena') {
    reload.arena();
  }
}

async function onLeave(requestId) {
  if (!window.confirm('Leave this request? It reopens for other schools.')) {
    return;
  }
  const { ok } = await runArenaAction(arenaAction, 'leave', () => http.post(`/api/arena/requests/${requestId}/leave`));
  if (ok) {
    router.navigate('/arena');
  }
}

async function onCancel(requestId) {
  if (!window.confirm('Cancel this request?')) {
    return;
  }
  const { ok } = await runArenaAction(arenaAction, 'cancel', () => http.post(`/api/arena/requests/${requestId}/cancel`));
  if (ok) {
    router.navigate('/arena');
  }
}

async function onSaveLineup(requestId, lineup) {
  const { ok, result } = await runArenaAction(arenaAction, 'lineup',
    () => http.post(`/api/arena/requests/${requestId}/lineup`, { fighters: lineup }));
  if (ok) {
    arenaForm.actions.lineupReset();
    arenaRequest.actions.loaded(String(requestId), result);
  } else {
    reload.request();
  }
}

async function onReady(requestId) {
  const { ok, result } = await runArenaAction(arenaAction, 'ready', () => http.post(`/api/arena/requests/${requestId}/ready`));
  if (ok) {
    arenaRequest.actions.loaded(String(requestId), result.request);
  } else {
    reload.request();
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
      return ArenaPage({
        arenaState: arena.getState(),
        formState: arenaForm.getState(),
        actionState: arenaAction.getState(),
        onRetry: reload.arena,
        onToggleClass: arenaForm.actions.classToggled,
        onChooseFormat: arenaForm.actions.formatChosen,
        onCreate,
        onJoin,
      });
    case 'arenaRequest':
      return ArenaRequestPage({
        id: params.id,
        requestState: arenaRequest.getState(),
        rosterState: roster.getState(),
        formState: arenaForm.getState(),
        actionState: arenaAction.getState(),
        onRetry: reload.request,
        onJoin,
        onLeave,
        onCancel,
        onLineupChange: (id, slot, changes) => arenaForm.actions.lineupChanged(String(id), slot, changes),
        onSaveLineup,
        onReady,
      });
    case 'battle':
      return BattlePage({
        id: params.id,
        battleState: battle.getState(),
        replayState: replay.getState(),
        feed: replayModel ? replayModel.recentEvents(replay.getState().tick, 8) : [],
        onRetry: reload.battle,
        onTogglePlay: () => replayPlayer?.toggle(),
        onRestart: () => {
          replayPlayer?.seek(0);
          replayPlayer?.play();
        },
        onSeek: (tick) => replayPlayer?.seek(tick),
        onSpeed: (speed) => replayPlayer?.setSpeed(speed),
      });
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
  syncReplayPlayer();
}

// The replay player draws on the battle page's canvas. It is created once per battle and canvas
// element, and destroyed when the page changes.
let replayPlayer = null;
let replayModel = null;
let replayKey = null;

function destroyReplayPlayer() {
  replayPlayer?.destroy();
  replayPlayer = null;
  replayModel = null;
  replayKey = null;
}

function syncReplayPlayer() {
  const { name, params } = route.getState();
  const state = battle.getState();
  const canvas = name === 'battle' ? container.querySelector('canvas[data-replay]') : null;
  if (!canvas || !state.data || state.key !== params.id) {
    if (replayPlayer) {
      destroyReplayPlayer();
      replay.actions.reset();
    }
    return;
  }
  if (replayPlayer && replayPlayer.canvas === canvas && replayKey === state.key) {
    return;
  }
  destroyReplayPlayer();
  try {
    replayModel = createReplay(state.data.log);
  } catch (error) {
    replay.actions.failed(error.message);
    return;
  }
  replayKey = state.key;
  replayPlayer = createReplayPlayer({
    canvas,
    replay: replayModel,
    drawOptions: {
      arenaWidth: state.data.log.arena.width,
      // One label per fighter, in log order (fighters are indexed slot by slot, side 0 first).
      labels: state.data.log.fighters.map((fighter) =>
        `${fighter.name} · ${state.data.sides.find((side) => side.side === fighter.side)?.school ?? ''}`),
    },
    onChange: (playerState) => replay.actions.changed(playerState),
  });
  replayPlayer.play();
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

for (const store of [
  session, school, roster, release, trader, purchase, route,
  arena, arenaRequest, battle, arenaAction, arenaForm, replay,
]) {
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

// The other player's moves (joining, lineups, ready) are picked up by polling while an arena page is open.
const ARENA_POLL_MS = { arena: 10000, arenaRequest: 3000 };
let arenaPollTimer = null;
function scheduleArenaPoll() {
  clearTimeout(arenaPollTimer);
  const { name } = route.getState();
  const delay = ARENA_POLL_MS[name];
  if (!delay) {
    return;
  }
  arenaPollTimer = setTimeout(async () => {
    const request = arenaRequest.getState().data;
    const settled = name === 'arenaRequest' && request !== null && request.status !== 'open';
    if (!document.hidden && !settled && arenaAction.getState().pending === null) {
      await (name === 'arena' ? reload.arena() : reload.request());
    }
    if (route.getState().name === name) {
      scheduleArenaPoll();
    }
  }, delay);
}

// When the battle starts while the request page is open (by either player's confirmation), go to its replay.
// A request that was already fought when opened stays on its page.
let watchedRequest = { key: null, status: null };
arenaRequest.subscribe(() => {
  const { key, data } = arenaRequest.getState();
  const previous = watchedRequest;
  watchedRequest = { key, status: data?.status ?? previous.status };
  if (!data || key !== previous.key || previous.status !== 'open' || data.status !== 'fought' || !data.battleId) {
    return;
  }
  const { name, params } = route.getState();
  if (name === 'arenaRequest' && params.id === key) {
    router.navigate(`/arena/battles/${data.battleId}`);
  }
});

// Server data is refreshed on every visit to a page; the previous data stays visible meanwhile.
const router = createRouter({
  routes,
  onChange: (match, path) => {
    route.actions.changed(match, path);
    purchase.actions.cleared();
    arenaAction.actions.cleared();
    scheduleBatchRefresh();
    scheduleArenaPoll();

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
      case 'arena':
        reload.arena();
        break;
      case 'arenaRequest':
        reload.request();
        reload.roster();
        break;
      case 'battle':
        reload.battle();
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
