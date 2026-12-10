import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createReplay, describeEvent, formatFightTime, UnsupportedLogError } from '../src/features/battle/replay.js';
import { createReplayPlayer } from '../src/features/battle/player.js';
import { drawFrame } from '../src/features/battle/renderer.js';

// A real log written by the PHP simulator (BattleSimulator, schema version 1).
const log = JSON.parse(readFileSync(new URL('./fixtures/battle-log.json', import.meta.url), 'utf8'));
const eventsOf = (type) => log.events.filter((e) => e.type === type);
const end = eventsOf('end')[0];

test('rejects logs it cannot replay', () => {
  assert.throws(() => createReplay({ ...log, schemaVersion: 2 }), UnsupportedLogError);
  assert.throws(() => createReplay(null), UnsupportedLogError);
  assert.throws(() => createReplay({ schemaVersion: 1 }), UnsupportedLogError);
});

test('starts from the header and lasts until the end event', () => {
  const replay = createReplay(log);
  assert.equal(replay.duration, end.t);
  const frame = replay.frameAt(0);
  assert.deepEqual(frame.fighters.map((f) => [f.x, f.y, f.health, f.energy]),
    log.fighters.map((f) => [f.x, f.y, f.health, 100]));
  assert.equal(frame.fighters[0].facing, 1);
  assert.equal(frame.fighters[1].facing, -1);
  assert.equal(frame.result, null);
});

test('health follows the server’s hit events only and the end shows the server’s result', () => {
  const replay = createReplay(log);
  for (const hit of eventsOf('hit')) {
    assert.equal(replay.frameAt(hit.t).fighters[hit.target].health, hit.health);
  }
  const last = replay.frameAt(replay.duration);
  assert.deepEqual(last.result, { outcome: end.outcome, winnerSide: end.winnerSide, reason: end.reason });
  const defeated = eventsOf('defeated')[0];
  assert.equal(last.fighters[defeated.f].defeated, true);
  assert.equal(last.fighters[defeated.f].health, 0);
});

test('seeking backwards gives the same frame as a fresh replay', () => {
  const replay = createReplay(log);
  const late = replay.frameAt(replay.duration);
  const middle = Math.floor(replay.duration / 2);
  const rewound = replay.frameAt(middle);
  assert.deepEqual(rewound, createReplay(log).frameAt(middle));
  assert.notDeepEqual(rewound, late);
});

test('shows statuses, projectiles and movement between events', () => {
  const replay = createReplay(log);
  const net = eventsOf('immobilized')[0];
  assert.equal(replay.frameAt(net.t).fighters[net.f].immobilized, true);
  assert.equal(replay.frameAt(net.until).fighters[net.f].immobilized, false);

  const stance = eventsOf('stance_start')[0];
  assert.equal(replay.frameAt(stance.t).fighters[stance.f].stance, true);

  const throwEvent = eventsOf('projectile')[0];
  const flying = replay.frameAt(throwEvent.t + throwEvent.ticks / 2).projectiles;
  assert.equal(flying.length, 1);
  assert.equal(flying[0].kind, throwEvent.kind);
  assert.ok(flying[0].x > Math.min(throwEvent.from, throwEvent.to) && flying[0].x < Math.max(throwEvent.from, throwEvent.to));

  const move = eventsOf('move')[0];
  const halfway = createReplay(log).frameAt(move.t + move.ticks / 2).fighters[move.f];
  assert.equal(halfway.x, (move.from[0] + move.to[0]) / 2);

  const windup = eventsOf('windup').find((e) => e.attack === 'normal');
  const winding = createReplay(log).frameAt(windup.t + windup.ticks / 2).fighters[windup.f].windup;
  assert.equal(winding.attack, 'normal');
  assert.equal(winding.progress, 0.5);
});

test('the feed lists described events up to the current tick, newest first', () => {
  const replay = createReplay(log);
  const hit = eventsOf('hit').find((e) => e.attack !== 'net');
  const lines = replay.recentEvents(hit.t, 3);
  assert.ok(lines.length <= 3);
  assert.ok(lines.every((line) => line.t <= hit.t));
  assert.ok(lines[0].t >= lines.at(-1).t);
  assert.equal(replay.recentEvents(0, 5)[0].text, 'The fight begins.');
});

test('describes events in plain words', () => {
  const fighters = [{ name: 'Aulus' }, { name: 'Brutus' }];
  assert.equal(describeEvent({ type: 'hit', f: 0, target: 1, attack: 'heavy', damage: 15 }, fighters), "Aulus's heavy attack hits Brutus for 15.");
  assert.equal(describeEvent({ type: 'blocked', f: 1, target: 0, attack: 'normal', by: 'parry' }, fighters), "Aulus parries Brutus's attack.");
  assert.equal(describeEvent({ type: 'blocked', f: 0, target: 1, attack: 'spear', by: 'stance' }, fighters), "Brutus holds the stance against Aulus's spear.");
  assert.equal(describeEvent({ type: 'hit', f: 0, target: 1, attack: 'net', damage: 0 }, fighters), "Aulus's net entangles Brutus.");
  assert.equal(describeEvent({ type: 'end', outcome: 'draw' }, fighters), 'Time is up: the fight ends in a draw.');
  assert.equal(describeEvent({ type: 'move', f: 0 }, fighters), null);
  assert.equal(formatFightTime(0), '0:00');
  assert.equal(formatFightTime(655), '1:05');
});

function recordingContext() {
  const calls = [];
  const gradient = { addColorStop() {} };
  return {
    calls,
    ctx: new Proxy({}, {
      get(target, name) {
        if (name in target) {
          return target[name];
        }
        if (name === 'createLinearGradient') {
          return () => gradient;
        }
        return (...args) => calls.push(name);
      },
      set(target, name, value) {
        target[name] = value;
        return true;
      },
    }),
  };
}

test('every frame of the fixture can be drawn', () => {
  const replay = createReplay(log);
  const { ctx, calls } = recordingContext();
  for (let tick = 0; tick <= replay.duration; tick += 0.5) {
    drawFrame(ctx, replay.frameAt(tick), { arenaWidth: log.arena.width, labels: ['A', 'B'] });
  }
  assert.ok(calls.includes('fillText'));
  assert.ok(calls.includes('arc'));
});

test('the player advances with animation frames, seeks, and stops at the end', () => {
  const { ctx } = recordingContext();
  const canvas = { width: 0, height: 0, getContext: () => ctx };
  const frames = [];
  const states = [];
  let clock = 1000;
  const player = createReplayPlayer({
    canvas,
    replay: createReplay(log),
    drawOptions: { arenaWidth: 1000, labels: ['A', 'B'] },
    onChange: (state) => states.push(state),
    env: { requestFrame: (cb) => frames.push(cb), cancelFrame: () => {}, now: () => clock, pixelRatio: 2 },
  });
  assert.equal(canvas.width, 1600);
  assert.deepEqual(states.at(-1), { tick: 0, playing: false, speed: 1 });

  player.play();
  clock += 500;
  frames.shift()(clock);
  assert.equal(states.at(-1).tick, 5);

  player.setSpeed(2);
  clock += 500;
  frames.shift()(clock);
  assert.equal(states.at(-1).tick, 15);
  assert.equal(states.at(-1).speed, 2);

  player.seek(end.t - 1);
  clock += 1000;
  frames.shift()(clock);
  assert.deepEqual(states.at(-1), { tick: end.t, playing: false, speed: 2 });
  assert.equal(frames.length, 0, 'no more frames after the end');

  player.play();
  assert.equal(states.at(-1).tick, 0, 'playing again restarts');
  player.destroy();
  const count = states.length;
  frames.shift()(clock + 100);
  assert.equal(states.length, count, 'a destroyed player reports nothing');
});

// Server positions after every tick of the same battle (BattleSimulator::withTrace), written next to the log.
const trace = JSON.parse(readFileSync(new URL('./fixtures/battle-trace.json', import.meta.url), 'utf8'));

test('the replay puts both fighters where the server had them on every tick', () => {
  const replay = createReplay(log);
  const sliding = (f, t) => eventsOf('knockback').some((k) => k.f === f && t >= k.t && t < k.t + 2);
  let compared = 0;
  trace.forEach((positions, t) => {
    const frame = replay.frameAt(t);
    positions.forEach(([x, y], f) => {
      // The client interpolates with fractions, the server with integer division; knockback is instant on
      // the server and a 2-tick slide on screen.
      if (!sliding(f, t)) {
        assert.ok(Math.abs(frame.fighters[f].x - x) < 1, `tick ${t} fighter ${f} x ${frame.fighters[f].x} != ${x}`);
        compared += 1;
      }
      assert.ok(Math.abs(frame.fighters[f].y - y) < 1, `tick ${t} fighter ${f} y ${frame.fighters[f].y} != ${y}`);
    });
  });
  assert.ok(compared > trace.length * 1.8);
});

test('knockback slides the fighter to the logged spot, away from the opponent', () => {
  const replay = createReplay(log);
  const causes = new Set();
  for (const k of eventsOf('knockback')) {
    causes.add(k.cause);
    const after = replay.frameAt(k.t + 2).fighters;
    const pushed = after[k.f];
    const other = after[1 - k.f];
    if (!eventsOf('move').some((m) => m.f === k.f && m.t >= k.t && m.t <= k.t + 2)) {
      assert.equal(pushed.x, k.to);
    }
    assert.ok(Math.abs(k.to - other.x) > Math.abs(k.from - other.x) - 12);
  }
  assert.ok(causes.has('hit') && causes.has('block'), 'the fixture has light knockback from hits and blocks');
});

test('pauses, retreats and light pushes appear in the log and feed sensibly', () => {
  assert.ok(eventsOf('observe').length > 0);
  assert.ok(eventsOf('move').some((m) => m.intent === 'retreat'));
  const names = log.fighters;
  const observe = eventsOf('observe')[0];
  assert.match(describeEvent(observe, names), /pauses to watch/);
  assert.equal(describeEvent({ t: 1, type: 'knockback', f: 0, from: 300, to: 288, cause: 'hit' }, names), null);
  assert.equal(describeEvent({ t: 1, type: 'knockback', f: 0, from: 300, to: 230, cause: 'kick' }, names), 'Aulus is pushed back.');
  // An observing fighter stands still in the replay until the pause ends or it acts.
  const replay = createReplay(log);
  const firstX = replay.frameAt(observe.t + 1).fighters[observe.f].x;
  const nextAction = log.events.find((e) => e.f === observe.f && e.t > observe.t && ['move', 'windup', 'knockback'].includes(e.type));
  const until = Math.min(observe.until, nextAction ? nextAction.t : observe.until);
  for (let t = observe.t + 1; t <= until; t += 1) {
    assert.equal(replay.frameAt(t).fighters[observe.f].x, firstX);
  }
});

// A 2v2 battle (Secutor + Dimachaerus against Retiarius + Hoplomachus) with a shield interception.
const teamLog = JSON.parse(readFileSync(new URL('./fixtures/team-battle-log.json', import.meta.url), 'utf8'));
const teamTrace = JSON.parse(readFileSync(new URL('./fixtures/team-battle-trace.json', import.meta.url), 'utf8'));

test('2v2: the replay puts all four fighters where the server had them on every tick', () => {
  const replay = createReplay(teamLog);
  assert.equal(replay.frameAt(0).fighters.length, 4);
  const sliding = (f, t) => teamLog.events.some((k) => k.type === 'knockback' && k.f === f && t >= k.t && t < k.t + 2);
  let compared = 0;
  teamTrace.forEach((positions, t) => {
    const frame = replay.frameAt(t);
    positions.forEach(([x, y], f) => {
      if (!sliding(f, t)) {
        assert.ok(Math.abs(frame.fighters[f].x - x) < 1, `tick ${t} fighter ${f} x ${frame.fighters[f].x} != ${x}`);
        compared += 1;
      }
      assert.ok(Math.abs(frame.fighters[f].y - y) < 1, `tick ${t} fighter ${f} y ${frame.fighters[f].y} != ${y}`);
    });
  });
  assert.ok(compared > teamTrace.length * 3.6);
});

test('2v2: fighters face their own target, cover shows, and every frame can be drawn', () => {
  const replay = createReplay(teamLog);
  for (const event of teamLog.events.filter((e) => e.type === 'windup')) {
    const frame = replay.frameAt(event.t + 1);
    const self = frame.fighters[event.f];
    const target = frame.fighters[event.target];
    if (target.x !== self.x) {
      assert.equal(self.facing, Math.sign(target.x - self.x), `tick ${event.t}: ${self.name} faces ${target.name}`);
    }
  }
  const protect = teamLog.events.find((e) => e.type === 'protect');
  assert.equal(replay.frameAt(protect.t + 1).fighters[protect.f].covering, protect.ally);
  const intercepted = teamLog.events.find((e) => e.type === 'intercepted');
  const names = teamLog.fighters.map((f) => f.name);
  const line = describeEvent(intercepted, teamLog.fighters);
  assert.ok(line.startsWith(`${names[intercepted.f]} steps in front of ${names[intercepted.ally]} and takes ${names[intercepted.attacker]}'s `), line);
  assert.equal(describeEvent(teamLog.events.find((e) => e.type === 'target'), teamLog.fighters), null);

  const { ctx, calls } = recordingContext();
  for (let tick = 0; tick <= replay.duration; tick += 1) {
    drawFrame(ctx, replay.frameAt(tick), { arenaWidth: teamLog.arena.width, labels: names });
  }
  assert.ok(calls.includes('fillText'));
});
