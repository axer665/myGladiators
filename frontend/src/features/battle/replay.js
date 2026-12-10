/**
 * Replay state derived from a battle event log (schema version 1, docs/06 §8).
 *
 * The server is the only source of truth: this module never decides hits, damage, or the winner.
 * It only answers "what does the arena look like at tick T?" by applying the logged events in order.
 * Moving backwards resets and re-applies from the start (a log has a few thousand events at most).
 */

export const SUPPORTED_SCHEMA = 1;

/** Ticks a strike animation stays visible after the attack resolves. */
const STRIKE_TICKS = 2;
/** Ticks a floating label (damage, "Blocked") stays visible. */
const FLOATER_TICKS = 12;
/** Ticks a knockback slide takes on screen. */
const KNOCKBACK_TICKS = 2;

const RESOLUTION_TYPES = new Set(['hit', 'blocked', 'dodged', 'missed']);

export class UnsupportedLogError extends Error {}

/**
 * @param {object} log the battle log from the server
 */
export function createReplay(log) {
  if (!log || log.schemaVersion !== SUPPORTED_SCHEMA || !Array.isArray(log.events) || !Array.isArray(log.fighters)) {
    throw new UnsupportedLogError('This battle was recorded in a format this page cannot replay.');
  }
  const events = log.events;
  const endEvent = events.findLast((event) => event.type === 'end') ?? null;
  const duration = endEvent ? endEvent.t : (events.at(-1)?.t ?? 0);

  let cursor = 0;
  let appliedTick = -1;
  let fighters = [];
  let projectiles = [];
  let floaters = [];
  let result = null;

  function reset() {
    cursor = 0;
    appliedTick = -1;
    projectiles = [];
    floaters = [];
    result = null;
    fighters = log.fighters.map((f) => ({
      index: f.index,
      side: f.side,
      name: f.name,
      className: f.class,
      weapon: f.weapon,
      closeWeapon: f.closeWeapon ?? null,
      shield: Boolean(f.shield),
      spears: f.spears ?? 0,
      net: Boolean(f.net),
      health: f.health,
      maxHealth: f.maxHealth,
      energy: f.energy ?? 100,
      move: { from: [f.x, f.y], to: [f.x, f.y], start: 0, ticks: 0 },
      action: null,
      strike: null,
      stance: false,
      resting: false,
      immobilizedUntil: -1,
      offBalanceUntil: -1,
      defeated: false,
      // Injuries received so far in this fight (server events, D-62); they lower maximum health after it.
      injuries: [],
      defeated: false,
      // Team battles: the enemy this fighter goes after, and the ally it covers with its shield.
      target: null,
      covering: null,
    }));
  }

  function positionAt(fighter, tick) {
    const { from, to, start, ticks } = fighter.move;
    if (ticks <= 0 || tick >= start + ticks) {
      return [to[0], to[1]];
    }
    if (tick <= start) {
      return [from[0], from[1]];
    }
    const progress = (tick - start) / ticks;
    return [from[0] + (to[0] - from[0]) * progress, from[1] + (to[1] - from[1]) * progress];
  }

  function addFloater(event, fighterIndex, text, kind, lift = 0) {
    floaters.push({ t: event.t, f: fighterIndex, text, kind, lift });
  }

  function apply(event) {
    const f = event.f !== undefined ? fighters[event.f] : null;
    switch (event.type) {
      case 'move':
        // intent (approach, retreat, press) only explains the step; the path is the same either way.
        f.move = { from: event.from, to: event.to, start: event.t, ticks: event.ticks };
        break;
      case 'windup':
        f.move = stopped(f, event.t);
        f.action = { attack: event.attack, weapon: event.weapon, start: event.t, ticks: event.ticks, target: event.target };
        break;
      case 'projectile':
        f.action = null;
        if (event.kind === 'spear') {
          f.spears = Math.max(0, f.spears - 1);
        } else {
          f.net = false;
        }
        projectiles.push({
          f: event.f, target: event.target, kind: event.kind, from: event.from, to: event.to,
          y: positionAt(f, event.t)[1], start: event.t, ticks: event.ticks,
        });
        break;
      case 'hit':
      case 'blocked':
      case 'dodged':
      case 'missed': {
        if (f.action && f.action.attack === event.attack) {
          f.strike = { attack: event.attack, weapon: f.action.weapon, start: event.t };
          f.action = null;
        }
        projectiles = projectiles.filter((p) => !(p.f === event.f && p.kind === event.attack && p.start + p.ticks <= event.t));
        const target = fighters[event.target];
        if (event.type === 'hit') {
          target.health = event.health;
          if (event.critical) {
            addFloater(event, event.target, `Critical -${event.damage}`, 'critical');
          } else {
            addFloater(event, event.target, event.damage > 0 ? `-${event.damage}` : 'Netted', 'hit');
          }
        } else if (event.type === 'blocked') {
          addFloater(event, event.target, event.by === 'stance' ? 'Stance' : event.by === 'parry' ? 'Parried' : 'Blocked', 'block');
        } else if (event.type === 'dodged') {
          addFloater(event, event.target, 'Dodged', 'dodge');
        } else {
          addFloater(event, event.f, 'Miss', 'miss');
        }
        break;
      }
      case 'knockback': {
        // Instant on the server; slid over a couple of ticks on screen. The pushed fighter's next move or windup
        // comes at least two ticks later (settle time), so the slide never hides a server position for long.
        const [, y] = positionAt(f, event.t);
        f.move = { from: [event.from, y], to: [event.to, y], start: event.t, ticks: KNOCKBACK_TICKS, knockback: true };
        break;
      }
      case 'target':
        f.target = event.target;
        break;
      case 'protect':
        f.covering = event.ally;
        break;
      case 'intercepted':
        f.covering = null;
        // Drawn above the block or hit the bearer takes in the same tick.
        addFloater(event, event.f, 'Covered!', 'block', 18);
        break;
      case 'off_balance':
        f.move = stopped(f, event.t);
        f.offBalanceUntil = event.until;
        break;
      case 'immobilized':
        f.move = stopped(f, event.t);
        f.immobilizedUntil = event.until;
        f.action = null;
        break;
      case 'freed':
        f.immobilizedUntil = event.t;
        break;
      case 'interrupted':
        f.move = stopped(f, event.t);
        f.action = null;
        break;
      case 'stance_start':
        f.stance = true;
        break;
      case 'stance_end':
        f.stance = false;
        break;
      case 'rest_start':
        f.move = stopped(f, event.t);
        f.resting = true;
        break;
      case 'rest_end':
        f.resting = false;
        break;
      case 'energy':
        event.values.forEach((value, i) => {
          fighters[i].energy = value;
        });
        break;
      case 'injury':
        // Decided by the server (D-62); the replay only shows it. Maximum health drops after the battle.
        f.injuries = [...f.injuries, { name: event.name, part: event.part, penalty: event.penalty }];
        addFloater(event, event.f, `Injured: ${event.name}`, 'injury', 18);
        break;
      case 'defeated':
        f.defeated = true;
        f.action = null;
        addFloater(event, event.f, 'Defeated', 'defeat');
        break;
      case 'end':
        result = { outcome: event.outcome, winnerSide: event.winnerSide, reason: event.reason };
        break;
      default:
        // Unknown event types from newer servers are ignored; the replay stays usable.
        break;
    }
  }

  /**
   * Whom a fighter faces: the target of the strike it winds up, else the enemy it goes after (`target` events),
   * else the nearest standing enemy (logs from before team battles have no `target` events).
   */
  function facingTarget(fighter, x, y, tick) {
    const chosen = fighter.action?.target ?? fighter.target;
    if (chosen !== null && chosen !== undefined && fighters[chosen]) {
      return fighters[chosen];
    }
    let nearest = null;
    let best = Infinity;
    for (const other of fighters) {
      if (other.side === fighter.side || other.defeated) {
        continue;
      }
      const [ox, oy] = positionAt(other, tick);
      const distance = Math.abs(ox - x) + 2 * Math.abs(oy - y);
      if (distance < best) {
        best = distance;
        nearest = other;
      }
    }
    return nearest ?? fighters.find((other) => other.side !== fighter.side) ?? null;
  }

  function stopped(fighter, tick) {
    if (fighter.move.knockback) {
      // The server already has the fighter at the end of the push; let the slide finish there.
      return fighter.move;
    }
    const position = positionAt(fighter, tick);
    return { from: position, to: position, start: tick, ticks: 0 };
  }

  /**
   * Applies every event up to and including `tick`.
   * @param {number} tick
   */
  function advanceTo(tick) {
    const whole = Math.floor(tick);
    if (whole < appliedTick) {
      reset();
    }
    while (cursor < events.length && events[cursor].t <= whole) {
      apply(events[cursor]);
      cursor += 1;
    }
    appliedTick = whole;
  }

  /**
   * Display state at a (possibly fractional) tick.
   * @param {number} tick
   */
  function frameAt(tick) {
    advanceTo(tick);
    return {
      tick,
      fighters: fighters.map((fighter) => {
        const [x, y] = positionAt(fighter, tick);
        const opponent = facingTarget(fighter, x, y, tick);
        const opponentX = opponent ? positionAt(opponent, tick)[0] : x + 1;
        return {
          index: fighter.index,
          side: fighter.side,
          name: fighter.name,
          className: fighter.className,
          weapon: fighter.weapon,
          closeWeapon: fighter.closeWeapon,
          shield: fighter.shield,
          spears: fighter.spears,
          net: fighter.net,
          injuries: fighter.injuries,
          x,
          y,
          facing: opponentX >= x ? 1 : -1,
          health: fighter.health,
          maxHealth: fighter.maxHealth,
          energy: fighter.energy,
          stance: fighter.stance,
          resting: fighter.resting,
          immobilized: tick < fighter.immobilizedUntil,
          offBalance: tick < fighter.offBalanceUntil,
          defeated: fighter.defeated,
          covering: fighter.covering,
          windup: fighter.action
            ? { ...fighter.action, progress: Math.min(1, (tick - fighter.action.start) / Math.max(1, fighter.action.ticks)) }
            : null,
          strike: fighter.strike && tick - fighter.strike.start < STRIKE_TICKS
            ? { ...fighter.strike, progress: (tick - fighter.strike.start) / STRIKE_TICKS }
            : null,
        };
      }),
      projectiles: projectiles
        .filter((p) => tick >= p.start && tick < p.start + p.ticks)
        .map((p) => ({ ...p, x: p.from + (p.to - p.from) * ((tick - p.start) / p.ticks) })),
      floaters: floaters
        .filter((fl) => tick - fl.t < FLOATER_TICKS)
        .map((fl) => ({ ...fl, age: (tick - fl.t) / FLOATER_TICKS })),
      result: tick >= duration ? result : null,
    };
  }

  /**
   * Events that happened up to `tick`, newest first, for the text feed.
   * @param {number} tick
   * @param {number} limit
   */
  function recentEvents(tick, limit) {
    const lines = [];
    for (let i = events.length - 1; i >= 0 && lines.length < limit; i -= 1) {
      const event = events[i];
      if (event.t > tick) {
        continue;
      }
      const line = describeEvent(event, log.fighters);
      if (line) {
        lines.push({ key: i, t: event.t, text: line });
      }
    }
    return lines;
  }

  reset();

  return { duration, tickMs: log.tickMs, frameAt, recentEvents };
}

const ATTACK_NAMES = {
  normal: 'attack',
  heavy: 'heavy attack',
  kick: 'kick',
  counter: 'counterattack',
  second_strike: 'second strike',
  shield_bash: 'shield bash',
  spear: 'spear',
  net: 'net',
};

/**
 * One line of the combat feed for an event, or null for events that are only animated.
 *
 * @param {object} event
 * @param {Array<{ name: string }>} fighters log header fighters
 */
export function describeEvent(event, fighters) {
  const name = (index) => fighters[index]?.name ?? '?';
  const attack = ATTACK_NAMES[event.attack] ?? event.attack;
  switch (event.type) {
    case 'start':
      return 'The fight begins.';
    case 'windup':
      if (event.attack === 'spear' || event.attack === 'net') {
        return `${name(event.f)} prepares to throw the ${attack}.`;
      }
      return null;
    case 'hit':
      if (event.critical) {
        return `${name(event.f)}'s ${attack} lands a critical hit on ${name(event.target)} for ${event.damage}.`;
      }
      return event.attack === 'net'
        ? `${name(event.f)}'s net entangles ${name(event.target)}.`
        : `${name(event.f)}'s ${attack} hits ${name(event.target)} for ${event.damage}.`;
    case 'blocked':
      return `${name(event.target)} ${event.by === 'stance' ? 'holds the stance against' : event.by === 'parry' ? 'parries' : 'blocks'} ${name(event.f)}'s ${attack}.`;
    case 'dodged':
      return `${name(event.target)} dodges ${name(event.f)}'s ${attack}.`;
    case 'missed':
      return `${name(event.f)}'s ${attack} misses.`;
    case 'knockback':
      // Light pushes from ordinary hits and blocks happen all the time; only the big ones get a line.
      return event.cause === 'hit' || event.cause === 'block' ? null : `${name(event.f)} is pushed back.`;
    case 'observe':
      return fighters.length === 2
        ? `${name(event.f)} pauses to watch ${name(1 - event.f)}.`
        : `${name(event.f)} pauses to watch the fight.`;
    case 'protect':
      return `${name(event.f)} moves to cover ${name(event.ally)} from ${name(event.attacker)}'s ${attack}.`;
    case 'intercepted':
      return `${name(event.f)} steps in front of ${name(event.ally)} and takes ${name(event.attacker)}'s ${attack}.`;
    case 'stance_start':
      return `${name(event.f)} takes a defensive stance.`;
    case 'stance_end':
      return `${name(event.f)} leaves the stance.`;
    case 'rest_start':
      return `${name(event.f)} stops to catch breath.`;
    case 'freed':
      return `${name(event.f)} breaks free of the net.`;
    case 'injury':
      return `${name(event.f)} is injured: ${event.name} (${event.part}), -${event.penalty} maximum health after the fight.`;
    case 'defeated':
      return `${name(event.f)} is defeated.`;
    case 'end':
      return event.outcome === 'draw' ? 'Time is up: the fight ends in a draw.' : 'The fight is over.';
    default:
      return null;
  }
}

/** "1:05" from ticks. */
export function formatFightTime(ticks, tickMs = 100) {
  const seconds = Math.max(0, Math.floor((ticks * tickMs) / 1000));
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}
