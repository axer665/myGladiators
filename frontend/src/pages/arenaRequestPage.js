import { h } from '../core/vdom/vdom.js';
import { ResourceView } from '../components/resource.js';
import { ActionError, BackLink, ClassList, STRATEGY_HINTS } from '../components/arena.js';
import { ClassBadge, HealthBar } from '../components/gladiator.js';
import { eligibleGladiators, lineupDraft, lineupSaved, requestStatusText } from '../features/arena/arenaStore.js';

const STRATEGIES = [
  { id: 'aggressive', name: 'Aggressive' },
  { id: 'balanced', name: 'Balanced' },
  { id: 'defensive', name: 'Defensive' },
];

/**
 * One arena request: both lineups, the viewer's lineup form, ready / leave / cancel.
 * Every rule (allowed class, health, ready reset) is enforced by the server; the page shows its answers.
 *
 * @param {{
 *   id: string,
 *   requestState: object,
 *   rosterState: object,
 *   formState: object,
 *   actionState: { pending: string|null, error: string|null },
 *   onRetry: () => void,
 *   onJoin: (id: number) => void,
 *   onLeave: (id: number) => void,
 *   onCancel: (id: number) => void,
 *   onLineupChange: (id: number, slot: number, changes: object) => void,
 *   onSaveLineup: (id: number, lineup: Array<{ gladiatorId: number, strategy: string }>) => void,
 *   onReady: (id: number) => void,
 * }} props
 */
export function ArenaRequestPage(props) {
  const { requestState, onRetry } = props;
  return h('section', { class: 'page arena' },
    BackLink('/arena', 'Arena'),
    ActionError(props.actionState),
    ResourceView(requestState, (request) => RequestView(request, props), onRetry, 'Loading the request…'),
  );
}

function RequestView(request, props) {
  const { actionState, onJoin, onLeave, onCancel, onReady } = props;
  const busy = actionState.pending !== null;
  const open = request.status === 'open';
  const mine = request.sides.find((side) => side.mine) ?? null;
  const theirs = request.sides.find((side) => !side.mine && side.side !== mine?.side) ?? null;

  return [
    h('header', { class: 'page-header' },
      h('h1', null, `${request.format} arena request`),
      h('p', { class: 'request-status' }, requestStatusText(request)),
    ),
    h('p', { class: 'muted' }, `Created by ${request.creator}. Allowed classes:`),
    ClassList(request.allowedClasses),

    request.role === 'visitor' && open
      ? h('p', null, h('button', {
        type: 'button', class: 'button button--primary', disabled: busy, onClick: () => onJoin(request.id),
      }, actionState.pending === `join:${request.id}` ? 'Joining…' : 'Join this request'))
      : null,

    h('div', { class: 'versus' },
      request.sides.map((side) => SideCard(side)),
    ),

    request.status === 'fought' && request.battleId
      ? h('p', null, h('a', { href: `/arena/battles/${request.battleId}`, 'data-link': true, class: 'button button--primary' }, 'Watch the battle'))
      : null,

    open && mine && request.joiner ? LineupForm(request, mine, props) : null,

    open && mine && mine.lineup && theirs?.lineup
      ? h('div', { class: 'panel' },
        mine.ready
          ? h('p', null, `You are ready. Waiting for ${theirs.school} to confirm.`)
          : h('button', {
            type: 'button', class: 'button button--primary button--large', disabled: busy, onClick: () => onReady(request.id),
          }, actionState.pending === 'ready' ? 'Confirming…' : 'Confirm ready'),
        h('p', { class: 'muted' }, 'The battle starts as soon as both schools confirm. Changing either lineup clears both confirmations.'),
      )
      : null,

    open && request.role === 'joiner'
      ? h('p', null, h('button', { type: 'button', class: 'button button--danger', disabled: busy, onClick: () => onLeave(request.id) },
        actionState.pending === 'leave' ? 'Leaving…' : 'Leave this request'))
      : null,
    open && request.role === 'creator'
      ? h('p', null, h('button', { type: 'button', class: 'button button--danger', disabled: busy, onClick: () => onCancel(request.id) },
        actionState.pending === 'cancel' ? 'Cancelling…' : 'Cancel this request'))
      : null,
  ];
}

function SideCard(side) {
  return h('article', { key: side.side, class: { card: true, 'side-card': true, 'side-card--mine': side.mine } },
    h('header', { class: 'side-card__header' },
      h('span', { class: 'side-card__school' }, side.school ?? 'Waiting for an opponent'),
      side.school ? h('span', { class: { 'ready-badge': true, 'ready-badge--ready': side.ready } }, side.ready ? 'Ready' : 'Not ready') : null,
    ),
    side.lineup
      ? side.lineup.map((member, slot) => h('div', { key: slot, class: 'side-card__member' },
        h('span', { class: 'card__title' }, member.gladiator.name),
        ClassBadge(member.gladiator.class),
        HealthBar(member.gladiator.health),
        member.strategy ? h('p', { class: 'muted' }, `Strategy: ${member.strategy.name}`) : null,
      ))
      : h('p', { class: 'muted' }, side.school ? 'No lineup chosen yet.' : ''),
  );
}

function LineupForm(request, mine, { rosterState, formState, actionState, onLineupChange, onSaveLineup }) {
  const roster = rosterState.data;
  if (!roster) {
    return h('p', { class: 'muted' }, rosterState.status === 'error' ? rosterState.error : 'Loading your gladiators…');
  }
  const eligible = eligibleGladiators(roster, request);
  if (eligible.length === 0) {
    return h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, 'Your lineup'),
      h('p', null, 'None of your gladiators can enter: they must be of an allowed class and have health left.'),
      h('p', null, h('a', { href: '/school/trader', 'data-link': true }, 'Visit the slave trader')),
    );
  }
  const draft = lineupDraft(formState, request, eligible);
  const unchanged = lineupSaved(draft, request);
  const id = request.id;
  const team = draft.length > 1;
  if (eligible.length < draft.length) {
    return h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, 'Your lineup'),
      h('p', null, `This format needs ${draft.length} gladiators of an allowed class with health left; you have ${eligible.length}.`),
      h('p', null, h('a', { href: '/school/trader', 'data-link': true }, 'Visit the slave trader')),
    );
  }

  return h('form', {
    class: 'panel',
    onSubmit: (event) => {
      event.preventDefault();
      onSaveLineup(id, draft);
    },
  },
    h('h2', { class: 'panel__title' }, 'Your lineup'),
    draft.map((member, slot) => h('div', { key: slot, class: 'lineup-slot' },
      team ? h('h3', { class: 'lineup-slot__title' }, `Gladiator ${slot + 1}`) : null,
      h('label', { class: 'form-row' },
        h('span', { class: 'form-label' }, 'Gladiator'),
        h('select', {
          class: 'input',
          value: String(member.gladiatorId),
          onChange: (event) => onLineupChange(id, slot, { gladiatorId: Number(event.target.value) }),
        }, eligible.map((g) => h('option', { key: g.id, value: String(g.id) },
          `${g.name} · ${g.class.name} · health ${g.health.current}/${g.health.max}`))),
      ),
      h('fieldset', { class: 'form-row' },
        h('legend', { class: 'form-label' }, 'Strategy'),
        STRATEGIES.map((s) => h('label', { key: s.id, class: 'choice choice--block' },
          h('input', {
            type: 'radio',
            name: `strategy-${slot}`,
            value: s.id,
            checked: member.strategy === s.id,
            onChange: () => onLineupChange(id, slot, { strategy: s.id }),
          }),
          ` ${s.name}`,
          h('span', { class: 'muted choice__hint' }, STRATEGY_HINTS[s.id]),
        )),
      ),
    )),
    h('button', { type: 'submit', class: 'button button--primary', disabled: actionState.pending !== null || unchanged },
      actionState.pending === 'lineup' ? 'Saving…' : unchanged ? 'Lineup saved' : 'Save lineup'),
  );
}
