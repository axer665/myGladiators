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
import {
  createTournamentFormStore,
  createTournamentStore,
  loadTournaments,
  serverClockOffset,
  stageRefreshDelay,
} from '../features/tournaments/tournamentStore.js';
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
import { TournamentPage } from '../pages/tournamentPage.js';
import { DoctorPage } from '../pages/doctorPage.js';
import { createDoctorFormStore, createDoctorStore, loadDoctor } from '../features/doctor/doctorStore.js';
import { MassagePage } from '../pages/massagePage.js';
import { createMassageFormStore, createMassageStore, loadMassage } from '../features/massage/massageStore.js';
import { ForgePage } from '../pages/forgePage.js';
import { createEquipmentStore, createForgeStore, loadEquipment, loadForge } from '../features/forge/forgeStore.js';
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
const tournaments = createTournamentStore();
const tournamentForm = createTournamentFormStore();
// Server time shown on the tournament page: the device clock corrected by the offset measured on each load.
const doctor = createDoctorStore();
const doctorForm = createDoctorFormStore();
const doctorAction = createArenaActionStore();
const massage = createMassageStore();
const massageForm = createMassageFormStore();
const massageAction = createArenaActionStore();
const forge = createForgeStore();
const forgeAction = createArenaActionStore();
const equipment = createEquipmentStore();
const equipmentAction = createArenaActionStore();
const serverClock = createStore({ now: null }, { ticked: (_state, now) => ({ now }) });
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
  tournaments: () => loadTournaments(tournaments, http, { force: true }),
  doctor: () => loadDoctor(doctor, http, { force: true }),
  massage: () => loadMassage(massage, http, { force: true }),
  forge: () => loadForge(forge, http, { force: true }),
  equipment: (gladiatorId) => loadEquipment(equipment, http, gladiatorId, { force: true }),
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

// Tournament actions answer with the whole tournament screen.
async function runTournamentAction(name, perform) {
  const { ok, result } = await runArenaAction(arenaAction, name, perform);
  if (ok) {
    tournamentForm.actions.reset();
    tournaments.actions.loaded(result);
  } else {
    reload.tournaments();
  }
}

function onRegisterTournament(gladiatorIds) {
  return runTournamentAction('register', () => http.post('/api/tournaments/registration', { gladiatorIds }));
}

function onCancelTournament() {
  if (!window.confirm('Cancel your tournament registration? Your four gladiators are unlocked.')) {
    return Promise.resolve();
  }
  return runTournamentAction('cancel', () => http.post('/api/tournaments/registration/cancel'));
}

function onSelectTournament(choice) {
  if (!window.confirm('Confirm this gladiator and strategy? The choice cannot be changed.')) {
    return Promise.resolve();
  }
  return runTournamentAction('select', () => http.post('/api/tournaments/selection', choice));
}

// The doctor answers a treatment with the refreshed screen.
async function onTreat(injuryId) {
  const { ok, result } = await runArenaAction(doctorAction, 'treat', () => http.post('/api/doctor/treatments', { injuryId }));
  if (ok) {
    doctorForm.actions.injuryChosen(null);
    doctor.actions.loaded(result);
    reload.roster();
  } else {
    reload.doctor();
  }
}

// Forge purchases and equipment changes answer with the refreshed screen (D-66).
async function onBuyEquipment(setId) {
  const { ok, result } = await runArenaAction(forgeAction, `buy-${setId}`, () => http.post(`/api/forge/offers/${setId}/purchase`, {}));
  if (ok) {
    forge.actions.loaded(result);
    reload.school();
  } else {
    reload.forge();
  }
}

async function changeEquipment(name, gladiatorId, perform) {
  const { ok, result } = await runArenaAction(equipmentAction, name, perform);
  if (ok) {
    equipment.actions.loaded(result);
  } else {
    reload.equipment(gladiatorId);
  }
}

function onEquip(gladiatorId, setId) {
  return changeEquipment(`equip-${setId}`, gladiatorId, () => http.post(`/api/gladiators/${gladiatorId}/equipment`, { setId }));
}

function onUnequip(gladiatorId) {
  return changeEquipment('unequip', gladiatorId, () => http.post(`/api/gladiators/${gladiatorId}/equipment/remove`, {}));
}

// The massage room answers a treatment with the refreshed screen (D-65).
async function onMassage(treatment) {
  const { ok, result } = await runArenaAction(massageAction, 'heal', () => http.post('/api/massage-room/treatments', treatment));
  if (ok) {
    massageForm.actions.amountChosen(null);
    massage.actions.loaded(result);
    reload.roster();
  } else {
    reload.massage();
  }
}

function currentPage() {
  const { name, params } = route.getState();
  switch (name) {
    case 'school':
      return SchoolPage({
        schoolState: school.getState(),
        rosterState: roster.getState(),
        arenaState: arena.getState(),
        onRetry: reload.school,
      });
    case 'gladiators':
      return RosterPage({ rosterState: roster.getState(), schoolState: school.getState(), onRetry: reload.roster });
    case 'gladiator':
      return GladiatorPage({
        id: params.id,
        rosterState: roster.getState(),
        releaseState: release.getState(),
        onRetry: reload.roster,
        onRelease,
        equipmentState: equipment.getState(),
        equipmentAction: equipmentAction.getState(),
        onEquip: (setId) => onEquip(Number(params.id), setId),
        onUnequip: () => onUnequip(Number(params.id)),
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
    case 'doctor':
      return DoctorPage({
        doctorState: doctor.getState(),
        formState: doctorForm.getState(),
        actionState: doctorAction.getState(),
        serverNow: serverClock.getState().now,
        onRetry: reload.doctor,
        onChooseGladiator: doctorForm.actions.gladiatorChosen,
        onChooseInjury: doctorForm.actions.injuryChosen,
        onTreat,
      });
    case 'forge':
      return ForgePage({
        forgeState: forge.getState(),
        actionState: forgeAction.getState(),
        currency: school.getState().data?.currency ?? 'denarii',
        onRetry: reload.forge,
        onBuy: onBuyEquipment,
      });
    case 'massage':
      return MassagePage({
        massageState: massage.getState(),
        formState: massageForm.getState(),
        actionState: massageAction.getState(),
        serverNow: serverClock.getState().now,
        onRetry: reload.massage,
        onChooseGladiator: massageForm.actions.gladiatorChosen,
        onChooseAmount: massageForm.actions.amountChosen,
        onHeal: onMassage,
      });
    case 'tournaments':
      return TournamentPage({
        tournamentState: tournaments.getState(),
        serverNow: serverClock.getState().now,
        formState: tournamentForm.getState(),
        actionState: arenaAction.getState(),
        onRetry: reload.tournaments,
        onToggle: tournamentForm.actions.toggled,
        onRegister: onRegisterTournament,
        onCancel: onCancelTournament,
        onChoose: tournamentForm.actions.chose,
        onSelect: onSelectTournament,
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
  arena, arenaRequest, battle, arenaAction, arenaForm, replay, tournaments, tournamentForm, serverClock, doctor, doctorForm, doctorAction,
  massage, massageForm, massageAction,
  forge, forgeAction, equipment, equipmentAction,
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

// The server clock ticks every second while the tournament, doctor or massage page is open. Its offset to the device clock is
// measured once, from the first such screen; after that the pages count on their own, without asking the server again.
const CLOCK_PAGES = new Set(['tournaments', 'doctor', 'massage']);
function measureClock(data) {
  if (data?.serverTime && clockOffset === null) {
    clockOffset = serverClockOffset(data.serverTime);
    tickServerClock();
  }
}
let clockOffset = null;
let clockTimer = null;
function serverNow() {
  return clockOffset === null ? null : Date.now() + clockOffset;
}
function tickServerClock() {
  serverClock.actions.ticked(serverNow());
}
function scheduleServerClock() {
  clearInterval(clockTimer);
  if (!CLOCK_PAGES.has(route.getState().name)) {
    return;
  }
  tickServerClock();
  clockTimer = setInterval(tickServerClock, 1000);
}
// No polling: the screen is reloaded once when the timetable reaches its next stage (registration closes, a round
// is fought, the next cycle opens), a little after it so the scheduler's tick (every 15 s) has run.
const STAGE_REFRESH_GRACE_MS = 20000;
let stageRefreshTimer = null;
function scheduleStageRefresh() {
  clearTimeout(stageRefreshTimer);
  const data = tournaments.getState().data;
  if (route.getState().name !== 'tournaments' || !data) {
    return;
  }
  const delay = stageRefreshDelay(data.cycle.nextChangeAt, serverNow(), STAGE_REFRESH_GRACE_MS);
  stageRefreshTimer = setTimeout(() => reload.tournaments(), Math.min(delay, 2 ** 31 - 1));
}
tournaments.select((state) => state.data, (data) => {
  measureClock(data);
  scheduleStageRefresh();
});

// The doctor screen is reloaded once when the next used procedure is ready again (one hour after use, D-64).
let procedureRefreshTimer = null;
function scheduleProcedureRefresh() {
  clearTimeout(procedureRefreshTimer);
  const nextAt = doctor.getState().data?.procedures.nextAt;
  if (route.getState().name !== 'doctor' || !nextAt) {
    return;
  }
  const delay = Math.max(1000, Date.parse(nextAt) - (serverNow() ?? Date.now()) + 1000);
  procedureRefreshTimer = setTimeout(() => reload.doctor(), Math.min(delay, 2 ** 31 - 1));
}
// The massage screen counts therapist energy on from its server time; no reload is needed for regeneration.
massage.select((state) => state.data, measureClock);

doctor.select((state) => state.data, (data) => {
  measureClock(data);
  scheduleProcedureRefresh();
});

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
    scheduleServerClock();
    scheduleStageRefresh();
    scheduleProcedureRefresh();
    doctorAction.actions.cleared();
    massageAction.actions.cleared();
    forgeAction.actions.cleared();
    equipmentAction.actions.cleared();

    switch (match.name) {
      case 'school':
        reload.school();
        reload.roster();
        reload.arena();
        break;
      case 'gladiators':
        reload.school();
        reload.roster();
        break;
      case 'gladiator':
        reload.roster();
        reload.equipment(match.params.id);
        break;
      case 'trader':
        reload.school();
        reload.trader();
        break;
      case 'arena':
        reload.arena();
        break;
      case 'tournaments':
        reload.tournaments();
        break;
      case 'forge':
        reload.school();
        reload.forge();
        break;
      case 'massage':
        reload.massage();
        break;
      case 'doctor':
        reload.doctor();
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
