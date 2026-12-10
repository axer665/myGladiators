import { h } from '../core/vdom/vdom.js';
import { ResourceView } from '../components/resource.js';
import { BackLink, RESULT_LABELS } from '../components/arena.js';
import { formatFightTime } from '../features/battle/replay.js';
import { formatCoins, formatDate } from '../features/shared/format.js';

const SPEEDS = [0.5, 1, 2, 4];

/**
 * Battle replay. The canvas is driven by the replay player (attached after render);
 * this page renders the controls, the combat feed, and the server's result.
 *
 * @param {{
 *   id: string,
 *   battleState: object,
 *   replayState: { tick: number, playing: boolean, speed: number, error: string|null },
 *   feed: Array<{ key: number, t: number, text: string }>,
 *   onRetry: () => void,
 *   onTogglePlay: () => void,
 *   onRestart: () => void,
 *   onSeek: (tick: number) => void,
 *   onSpeed: (speed: number) => void,
 * }} props
 */
export function BattlePage(props) {
  return h('section', { class: 'page arena battle' },
    BackLink('/arena', 'Arena'),
    ResourceView(props.battleState, (battle) => BattleView(battle, props), props.onRetry, 'Loading the battle…'),
  );
}

function BattleView(battle, { replayState, feed, onTogglePlay, onRestart, onSeek, onSpeed }) {
  const me = battle.sides.find((side) => side.mine);
  const [left, right] = battle.sides;
  const tickMs = battle.log.tickMs ?? 100;
  const names = (side) => side.fighters.map((fighter) => fighter.gladiator.name).join(' & ');

  return [
    h('header', { class: 'page-header' },
      h('h1', null, `${names(left)} vs ${names(right)}`),
      me ? h('p', { class: `result result--large result--${me.result}` },
        RESULT_LABELS[me.result], me.reward > 0 ? ` · +${formatCoins(me.reward)}` : '') : null,
    ),
    h('p', { class: 'muted' }, `${left.school} vs ${right.school} · ${formatDate(battle.foughtAt)}`),

    replayState.error
      ? h('div', { class: 'alert alert--error', role: 'alert' }, replayState.error)
      : h('div', { class: 'replay' },
        h('canvas', {
          class: 'replay__canvas',
          'data-replay': String(battle.id),
          role: 'img',
          'aria-label': `Replay of ${names(left)} against ${names(right)}`,
        }),
        h('div', { class: 'replay__controls' },
          h('button', { type: 'button', class: 'button button--primary', onClick: onTogglePlay },
            replayState.playing ? 'Pause' : (replayState.tick >= battle.ticks ? 'Replay' : 'Play')),
          h('button', { type: 'button', class: 'button', onClick: onRestart }, 'Restart'),
          h('input', {
            type: 'range',
            class: 'replay__seek',
            min: '0',
            max: String(battle.ticks),
            step: '1',
            value: String(replayState.tick),
            'aria-label': 'Replay position',
            onInput: (event) => onSeek(Number(event.target.value)),
          }),
          h('span', { class: 'replay__time' }, `${formatFightTime(replayState.tick, tickMs)} / ${formatFightTime(battle.ticks, tickMs)}`),
          h('label', { class: 'replay__speed' }, 'Speed ',
            h('select', {
              class: 'input input--small',
              value: String(replayState.speed),
              onChange: (event) => onSpeed(Number(event.target.value)),
            }, SPEEDS.map((speed) => h('option', { key: speed, value: String(speed) }, `${speed}×`))),
          ),
        ),
        h('ol', { class: 'replay__feed', 'aria-live': 'off' },
          feed.map((line) => h('li', { key: line.key },
            h('span', { class: 'replay__feed-time' }, formatFightTime(line.t, tickMs)), ' ', line.text)),
        ),
      ),

    h('h2', null, 'Result'),
    h('table', { class: 'result-table' },
      h('thead', null, h('tr', null,
        ['School', 'Gladiator', 'Strategy', 'Health', 'Result', 'Reward'].map((label) => h('th', { key: label }, label)))),
      // One row per gladiator; school, result and the school's reward span its rows.
      h('tbody', null, battle.sides.flatMap((side) => side.fighters.map((fighter, slot) => h('tr', {
        key: `${side.side}-${slot}`, class: { 'result-table__mine': side.mine },
      },
        slot === 0 ? h('td', { rowspan: String(side.fighters.length) }, side.school) : null,
        h('td', null, `${fighter.gladiator.name} (${fighter.gladiator.class.name})`),
        h('td', null, fighter.strategy ? fighter.strategy.name : '—'),
        h('td', null, `${fighter.health.before} → ${fighter.health.after}`),
        slot === 0
          ? h('td', { rowspan: String(side.fighters.length) },
            h('span', { class: `result result--${side.result}` }, RESULT_LABELS[side.result] ?? side.result))
          : null,
        slot === 0 ? h('td', { rowspan: String(side.fighters.length) }, side.reward > 0 ? formatCoins(side.reward) : '—') : null,
      )))),
    ),
    battle.outcome === 'draw' ? h('p', { class: 'muted' }, 'Nobody was defeated before the time limit.') : null,
  ];
}
