import { h } from '../core/vdom/vdom.js';
import { ResourceView } from '../components/resource.js';
import { ActionError, ArenaTabs, ClassList, RESULT_LABELS } from '../components/arena.js';
import { requestStatusText } from '../features/arena/arenaStore.js';
import { formatCoins, formatDate } from '../features/shared/format.js';

/**
 * Arena overview: create a request, your open requests, requests to join, recent battles.
 *
 * @param {{
 *   arenaState: object,
 *   formState: { createFormat: string|null, createClasses: string[]|null },
 *   actionState: { pending: string|null, error: string|null },
 *   onRetry: () => void,
 *   onToggleClass: (classId: string, allClassIds: string[]) => void,
 *   onChooseFormat: (format: string) => void,
 *   onCreate: (format: string, classIds: string[]) => void,
 *   onJoin: (requestId: number) => void,
 * }} props
 */
export function ArenaPage({ arenaState, formState, actionState, onRetry, onToggleClass, onChooseFormat, onCreate, onJoin }) {
  return h('section', { class: 'page arena' },
    h('header', { class: 'page-header' }, h('h1', null, 'Arena')),
    ArenaTabs('arena'),
    ActionError(actionState),
    ResourceView(arenaState, (arena) => [
      h('p', { class: 'muted' },
        `Rewards: victory ${formatCoins(arena.rewards.win)}, draw ${formatCoins(arena.rewards.draw)}, defeat ${formatCoins(arena.rewards.loss)}.`),
      CreateForm(arena, formState, actionState, onToggleClass, onChooseFormat, onCreate),
      h('h2', null, 'Your requests'),
      arena.mine.length === 0
        ? h('p', { class: 'muted' }, 'You have no open requests.')
        : h('ul', { class: 'request-list' }, arena.mine.map((request) => h('li', { key: request.id, class: 'request-row' },
          h('div', null,
            h('a', { href: `/arena/requests/${request.id}`, 'data-link': true, class: 'request-row__title' },
              `${request.format} · ${request.joiner ? `${request.creator} vs ${request.joiner}` : 'open'}`),
            h('p', { class: 'muted request-row__status' }, requestStatusText(request)),
          ),
          h('a', { href: `/arena/requests/${request.id}`, 'data-link': true, class: 'button' }, 'Open'),
        ))),
      h('h2', null, 'Open requests'),
      arena.joinable.length === 0
        ? h('p', { class: 'muted' }, 'No other school is looking for an opponent right now.')
        : h('ul', { class: 'request-list' }, arena.joinable.map((request) => h('li', { key: request.id, class: 'request-row' },
          h('div', null,
            h('span', { class: 'request-row__title' }, `${request.format} · ${request.creator}`),
            ClassList(request.allowedClasses),
          ),
          h('button', {
            type: 'button',
            class: 'button button--primary',
            disabled: actionState.pending !== null,
            onClick: () => onJoin(request.id),
          }, actionState.pending === `join:${request.id}` ? 'Joining…' : 'Join'),
        ))),
      h('h2', null, 'Recent battles'),
      arena.battles.length === 0
        ? h('p', { class: 'muted' }, 'Your gladiators have not fought yet.')
        : h('ul', { class: 'request-list' }, arena.battles.map((battle) => h('li', { key: battle.id, class: 'request-row' },
          h('div', null,
            h('span', { class: `result result--${battle.result}` }, RESULT_LABELS[battle.result] ?? battle.result),
            ' ',
            h('span', null, `${battle.gladiator} vs ${battle.opponentGladiator} (${battle.opponent})`),
            h('p', { class: 'muted request-row__status' },
              `${formatDate(battle.foughtAt)}${battle.reward > 0 ? ` · +${formatCoins(battle.reward)}` : ''}`),
          ),
          h('a', { href: `/arena/battles/${battle.id}`, 'data-link': true, class: 'button' }, 'Watch'),
        ))),
    ], onRetry, 'Loading the arena…'),
  );
}

function CreateForm(arena, formState, actionState, onToggleClass, onChooseFormat, onCreate) {
  const allIds = arena.classes.map((c) => c.id);
  const selected = formState.createClasses ?? allIds;
  const format = formState.createFormat ?? arena.formats[0];
  const teamSize = Number(format.split('x')[0]);

  return h('form', {
    class: 'panel',
    onSubmit: (event) => {
      event.preventDefault();
      onCreate(format, selected);
    },
  },
    h('h2', { class: 'panel__title' }, 'New request'),
    h('div', { class: 'form-row' },
      h('span', { class: 'form-label' }, 'Format'),
      h('div', { class: 'choice-list' },
        arena.formats.map((f) => h('label', { key: f, class: 'choice' },
          h('input', { type: 'radio', name: 'format', value: f, checked: f === format, onChange: () => onChooseFormat(f) }), ` ${f}`)),
        arena.upcomingFormats.map((format) => h('label', { key: format, class: 'choice choice--disabled' },
          h('input', { type: 'radio', name: 'format', value: format, disabled: true }), ` ${format} (coming soon)`)),
      ),
    ),
    h('fieldset', { class: 'form-row' },
      h('legend', { class: 'form-label' }, 'Allowed classes'),
      h('div', { class: 'choice-list' },
        arena.classes.map((c) => h('label', { key: c.id, class: 'choice', title: c.role },
          h('input', {
            type: 'checkbox',
            value: c.id,
            checked: selected.includes(c.id),
            onChange: () => onToggleClass(c.id, allIds),
          }), ` ${c.name}`)),
      ),
    ),
    h('p', { class: 'muted' }, teamSize > 1
      ? `Each school enters ${teamSize} gladiators, chosen after an opponent joins.`
      : 'You choose your gladiator after an opponent joins.'),
    h('button', { type: 'submit', class: 'button button--primary', disabled: actionState.pending !== null },
      actionState.pending === 'create' ? 'Creating…' : 'Create request'),
  );
}
