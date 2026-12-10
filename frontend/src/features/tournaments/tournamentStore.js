import { createStore } from '../../core/state/store.js';
import { createResourceStore, loadResource } from '../../core/state/resource.js';

/** The tournament screen of the current cycle (GET /api/tournaments). */
export const createTournamentStore = createResourceStore;

export function loadTournaments(store, http, options) {
  return loadResource(store, () => http.get('/api/tournaments'), options);
}

/**
 * Form state of the tournament screen:
 *  - picked: gladiators ticked for registration, in the order they were ticked;
 *  - choice: unsaved gladiator / strategy for the next round.
 */
export function createTournamentFormStore() {
  return createStore(
    { picked: [], choice: { gladiatorId: null, strategy: null } },
    {
      toggled: (state, id, limit) => {
        if (state.picked.includes(id)) {
          return { picked: state.picked.filter((x) => x !== id) };
        }
        return state.picked.length >= limit ? {} : { picked: [...state.picked, id] };
      },
      chose: (state, changes) => ({ choice: { ...state.choice, ...changes } }),
      reset: () => ({ picked: [], choice: { gladiatorId: null, strategy: null } }),
    },
  );
}

/** The choice shown in the selection form: unsaved choice, else the healthiest available gladiator, Balanced. */
export function choiceDraft(form, roster) {
  const available = roster.filter((g) => g.available);
  const healthiest = [...available].sort((a, b) => b.health.current - a.health.current)[0];
  const picked = available.some((g) => g.id === form.choice.gladiatorId) ? form.choice.gladiatorId : null;
  return {
    gladiatorId: picked ?? healthiest?.id ?? null,
    strategy: form.choice.strategy ?? 'balanced',
  };
}

const DECIDED_BY = {
  fight: '',
  health: 'draw, more health left',
  tiebreak: 'draw, earlier registration',
  technical: 'technical defeat',
  double_technical: 'nobody could fight; earlier registration',
};

export function decidedByText(decidedBy) {
  return DECIDED_BY[decidedBy] ?? '';
}

/**
 * One line about the school's place in the cycle.
 *
 * @returns {{ tone: 'info'|'success'|'warning', text: string }|null}
 */
export function registrationStatus(data) {
  const registration = data.registration;
  if (!registration) {
    return null;
  }
  if (registration.status === 'registered') {
    return { tone: 'info', text: 'Registered. Groups are formed when registration closes.' };
  }
  if (registration.status === 'excluded') {
    return {
      tone: 'warning',
      text: 'Your group did not reach 8 players, so no tournament was formed for you this cycle. '
        + 'Your four gladiators have been unlocked. Registration is not carried over: register again in the next cycle.',
    };
  }
  const tournament = data.tournament;
  if (tournament?.status === 'completed') {
    return tournament.winner?.mine
      ? { tone: 'success', text: 'Your school won the tournament! Your gladiators are free again.' }
      : { tone: 'info', text: `The tournament is over; ${tournament.winner?.school ?? 'another school'} won. Your gladiators are free again.` };
  }
  if (tournament?.next?.eliminated) {
    return { tone: 'info', text: 'Your school is out of this tournament. Your gladiators stay locked until it is over.' };
  }
  return { tone: 'info', text: `Playing in tournament group ${tournament?.groupNumber ?? ''}.` };
}

/**
 * Difference between the server clock and this device's clock, measured when the screen arrived, so the page can
 * show a ticking server time even if the device clock is wrong.
 */
export function serverClockOffset(serverTime, receivedAt = Date.now()) {
  const server = Date.parse(serverTime);
  return Number.isNaN(server) ? 0 : server - receivedAt;
}

/**
 * Milliseconds until the screen should be reloaded: the next stage change plus a grace period for the scheduler.
 * A change already past (the scheduler is late) is retried after the grace period.
 */
export function stageRefreshDelay(nextChangeAt, serverNow, graceMs) {
  const change = Date.parse(nextChangeAt);
  if (Number.isNaN(change) || serverNow === null) {
    return graceMs;
  }
  return Math.max(graceMs, change - serverNow + graceMs);
}

/**
 * The "Current cycle" block is shown only while something is going on: registration is open, or tournaments of this
 * cycle are still being played. After the final, or when no tournament was formed, it is left out.
 */
export function cycleInProgress(cycle) {
  if (cycle.stage === 'registration') {
    return true;
  }
  return cycle.stage !== 'finished' && cycle.tournaments > 0;
}
