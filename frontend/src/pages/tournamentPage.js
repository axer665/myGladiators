import { h } from '../core/vdom/vdom.js';
import { ResourceView } from '../components/resource.js';
import { ActionError, ArenaTabs, STRATEGIES, STRATEGY_HINTS } from '../components/arena.js';
import { ClassBadge, HealthBar } from '../components/gladiator.js';
import { choiceDraft, cycleInProgress, decidedByText, registrationStatus } from '../features/tournaments/tournamentStore.js';
import { formatCoins, formatTime, formatUtcClock, formatUtcTime } from '../features/shared/format.js';

/**
 * Tournaments of the current cycle: timetable, registration with four gladiators, the school's bracket and the
 * gladiator / strategy choice before each round. Every rule is checked by the server; the page shows its answers.
 *
 * @param {{
 *   tournamentState: object,
 *   formState: { picked: number[], choice: { gladiatorId: number|null, strategy: string|null } },
 *   actionState: { pending: string|null, error: string|null },
 *   serverNow?: number|null, server time in ms, ticking (falls back to the screen's serverTime)
 *   onRetry: () => void,
 *   onToggle: (gladiatorId: number, limit: number) => void,
 *   onRegister: (gladiatorIds: number[]) => void,
 *   onCancel: () => void,
 *   onChoose: (changes: object) => void,
 *   onSelect: (choice: { gladiatorId: number, strategy: string }) => void,
 * }} props
 */
export function TournamentPage(props) {
  return h('section', { class: 'page arena tournaments' },
    h('header', { class: 'page-header' }, h('h1', null, 'Arena')),
    ArenaTabs('tournaments'),
    ActionError(props.actionState),
    ResourceView(props.tournamentState, (data) => TournamentView(data, props), props.onRetry, 'Loading tournaments…'),
  );
}

function TournamentView(data, props) {
  const status = registrationStatus(data);
  return [
    ServerClock(props.serverNow ?? Date.parse(data.serverTime)),
    cycleInProgress(data.cycle) ? CyclePanel(data) : null,
    status ? h('div', { class: `alert alert--${status.tone}`, role: 'status' }, status.text) : null,
    data.registration ? RegisteredView(data, props) : RegistrationForm(data, props),
    data.registration && !cycleInProgress(data.cycle)
      ? h('p', { class: 'muted' }, `The next registration opens at ${formatUtcTime(data.cycle.nextCycleAt)}.`)
      : null,
    SchedulePanel(data),
  ];
}

/** All tournament times are server times (UTC); the local time helps players in other time zones. */
function ServerClock(serverNow) {
  if (!Number.isFinite(serverNow)) {
    return null;
  }
  return h('p', { class: 'server-clock', role: 'timer', 'aria-live': 'off' },
    h('span', { class: 'server-clock__label' }, 'Server time '),
    h('strong', { class: 'server-clock__time' }, formatUtcClock(serverNow)),
    h('span', { class: 'muted' }, ` · your local time ${formatTime(new Date(serverNow).toISOString())}`),
  );
}

function CyclePanel(data) {
  const { cycle } = data;
  const facts = [
    ['Cycle', `started ${formatUtcTime(cycle.startsAt)}`],
    ['Stage', cycle.stageLabel],
    [cycle.registrationOpen ? 'Registration closes' : 'Next stage', formatUtcTime(cycle.registrationOpen ? cycle.registrationClosesAt : cycle.nextChangeAt)],
    ['Registered players', String(cycle.registered)],
    [cycle.formed ? 'Tournaments formed' : 'Tournaments so far', String(cycle.tournaments)],
    [cycle.formed ? 'Players left out' : 'Waiting for a full group', String(cycle.remaining)],
  ];

  return h('div', { class: 'panel' },
    h('h2', { class: 'panel__title' }, 'Current cycle'),
    h('dl', { class: 'facts' }, facts.flatMap(([label, value]) => [
      h('dt', { key: `${label}-t` }, label),
      h('dd', { key: `${label}-d` }, value),
    ])),
    cycle.registrationOpen
      ? h('p', { class: 'muted' }, 'Players are grouped in eights in order of registration. Only complete groups of 8 play; '
        + 'the rest are not entered and get their gladiators back.')
      : h('p', { class: 'muted' }, `Next registration opens at ${formatUtcTime(cycle.nextCycleAt)}.`),
  );
}

function SchedulePanel(data) {
  const { schedule, cycle } = data;
  return h('div', { class: 'panel' },
    h('h2', { class: 'panel__title' }, 'Schedule'),
    h('p', null, `Registration opens every day at ${schedule.dailyStarts.join(', ')} (${schedule.timezone}) and lasts 30 minutes.`),
    h('ol', { class: 'timetable' },
      h('li', null, `${formatUtcTime(cycle.startsAt)}–${formatUtcTime(cycle.registrationClosesAt)} Registration`),
      schedule.rounds.flatMap((round) => [
        h('li', { key: `${round.round}-p` }, `${formatUtcTime(round.prepareAt)}–${formatUtcTime(round.fightAt)} ${round.name} preparation`),
        h('li', { key: `${round.round}-f` }, `${formatUtcTime(round.fightAt)} ${round.name}`),
      ]),
    ),
  );
}

function RegistrationForm(data, { formState, actionState, onToggle, onRegister }) {
  const { cycle, rosterSize } = data;
  if (!cycle.registrationOpen) {
    return h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, 'Registration'),
      h('p', null, `Registration for this cycle is closed. The next one opens at ${formatUtcTime(cycle.nextCycleAt)}.`),
    );
  }
  const eligible = data.candidates.filter((g) => g.eligible);
  const picked = formState.picked.filter((id) => eligible.some((g) => g.id === id));
  if (data.candidates.length < rosterSize || eligible.length < rosterSize) {
    return h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, 'Registration'),
      h('p', null, `A tournament needs ${rosterSize} of your gladiators who can fight and are not in an arena request; `
        + `you have ${eligible.length}.`),
      h('p', null, h('a', { href: '/school/trader', 'data-link': true }, 'Visit the slave trader')),
    );
  }

  return h('form', {
    class: 'panel',
    onSubmit: (event) => {
      event.preventDefault();
      onRegister(picked);
    },
  },
    h('h2', { class: 'panel__title' }, 'Registration'),
    h('p', null, `Choose exactly ${rosterSize} gladiators. They stay locked out of ordinary battles until the tournament is over `
      + `(or until you cancel before ${formatUtcTime(cycle.registrationClosesAt)}).`),
    h('ul', { class: 'pick-list' }, data.candidates.map((g) => h('li', { key: g.id },
      h('label', { class: { choice: true, 'choice--block': true, 'choice--disabled': !g.eligible } },
        h('input', {
          type: 'checkbox',
          value: String(g.id),
          checked: picked.includes(g.id),
          disabled: !g.eligible || (!picked.includes(g.id) && picked.length >= rosterSize),
          onChange: () => onToggle(g.id, rosterSize),
        }),
        ` ${g.name} · ${g.class.name} · health ${g.health.current}/${g.health.max}`,
        g.reason ? h('span', { class: 'muted choice__hint' }, g.reason) : null,
      ),
    ))),
    h('p', { class: 'muted' }, `${picked.length} of ${rosterSize} chosen. Registration closes at ${formatUtcTime(cycle.registrationClosesAt)}.`),
    h('button', { type: 'submit', class: 'button button--primary', disabled: picked.length !== rosterSize || actionState.pending !== null },
      actionState.pending === 'register' ? 'Registering…' : 'Confirm registration'),
  );
}

function RegisteredView(data, props) {
  const { registration, cycle, tournament } = data;
  return [
    h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, 'Your registered gladiators'),
      h('div', { class: 'card-grid' }, data.roster.map((g) => h('article', { key: g.id, class: 'card' },
        h('span', { class: 'card__title' }, g.name),
        ClassBadge(g.class),
        HealthBar(g.health),
        h('p', { class: 'muted' }, `Injuries: ${g.injuries.length === 0 ? 'none' : g.injuries.join(', ')}`),
        h('p', { class: g.available ? 'muted' : 'result result--loss' }, g.available ? 'Able to fight' : 'Cannot fight (no health left)'),
        h('p', { class: 'muted' }, g.locked ? 'Locked for the tournament' : 'Free for ordinary battles'),
      ))),
      registration.status === 'registered' && cycle.registrationOpen
        ? h('p', null, h('button', {
          type: 'button', class: 'button button--danger', disabled: props.actionState.pending !== null, onClick: props.onCancel,
        }, props.actionState.pending === 'cancel' ? 'Cancelling…' : 'Cancel registration'))
        : null,
    ),
    tournament ? NextRound(data, props) : null,
    tournament ? Bracket(tournament) : null,
  ];
}

function NextRound(data, { formState, actionState, onChoose, onSelect }) {
  const next = data.tournament.next;
  if (!next || next.eliminated) {
    return null;
  }
  const title = `${next.name} against ${next.opponent ?? '…'}`;
  if (next.selection) {
    const gladiator = data.roster.find((g) => g.id === next.selection.gladiatorId);
    return h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, title),
      h('p', null, `${next.selection.automatic ? 'Chosen automatically' : 'Confirmed'}: ${gladiator?.name ?? 'your gladiator'}, `
        + `${STRATEGIES.find((s) => s.id === next.selection.strategy)?.name ?? next.selection.strategy}. This choice is final.`),
      h('p', { class: 'muted' }, `The match is fought at ${formatUtcTime(next.fightAt)}.`),
    );
  }
  if (!next.preparing) {
    return h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, title),
      h('p', null, `Choose your gladiator between ${formatUtcTime(next.prepareAt)} and ${formatUtcTime(next.fightAt)}.`),
    );
  }

  const draft = choiceDraft(formState, data.roster);
  return h('form', {
    class: 'panel',
    onSubmit: (event) => {
      event.preventDefault();
      if (draft.gladiatorId !== null) {
        onSelect(draft);
      }
    },
  },
    h('h2', { class: 'panel__title' }, title),
    h('p', null, `Confirm before ${formatUtcTime(next.fightAt)}. Without a confirmation the healthiest of your four fights, `
      + 'with the Balanced strategy. Once confirmed, neither can be changed.'),
    h('label', { class: 'form-row' },
      h('span', { class: 'form-label' }, 'Gladiator'),
      h('select', {
        class: 'input',
        value: String(draft.gladiatorId),
        onChange: (event) => onChoose({ gladiatorId: Number(event.target.value) }),
      }, data.roster.filter((g) => g.available).map((g) => h('option', { key: g.id, value: String(g.id) },
        `${g.name} · ${g.class.name} · health ${g.health.current}/${g.health.max}`))),
    ),
    h('fieldset', { class: 'form-row' },
      h('legend', { class: 'form-label' }, 'Strategy'),
      STRATEGIES.map((s) => h('label', { key: s.id, class: 'choice choice--block' },
        h('input', {
          type: 'radio', name: 'tournament-strategy', value: s.id, checked: draft.strategy === s.id,
          onChange: () => onChoose({ strategy: s.id }),
        }),
        ` ${s.name}`,
        h('span', { class: 'muted choice__hint' }, STRATEGY_HINTS[s.id]),
      )),
    ),
    h('button', { type: 'submit', class: 'button button--primary', disabled: draft.gladiatorId === null || actionState.pending !== null },
      actionState.pending === 'select' ? 'Confirming…' : 'Confirm choice'),
  );
}

function Bracket(tournament) {
  return h('div', { class: 'panel' },
    h('h2', { class: 'panel__title' }, `Tournament group ${tournament.groupNumber}`),
    h('p', { class: 'muted' }, `Entrants in registration order: ${tournament.entrants.map((e) => e.school).join(', ')}.`),
    h('div', { class: 'bracket' }, tournament.rounds.map((round) => h('section', { key: round.round, class: 'bracket__round' },
      h('h3', { class: 'bracket__title' }, round.name),
      h('p', { class: 'muted' }, formatUtcTime(round.fightAt)),
      Array.from({ length: round.slots }, (_, position) => MatchCard(round.matches.find((m) => m.position === position), position)),
    ))),
    tournament.winner ? h('p', { class: 'bracket__winner' }, `Winner: ${tournament.winner.school}`) : null,
    tournament.rewards.length > 0
      ? h('p', null, tournament.rewards.map((r) => `${r.school}: ${formatCoins(r.amount)}`).join(' · '))
      : null,
  );
}

function MatchCard(match, position) {
  if (!match) {
    return h('div', { key: position, class: 'bracket__match bracket__match--empty' }, h('span', { class: 'muted' }, 'To be decided'));
  }
  const note = decidedByText(match.decidedBy);
  return h('div', { key: position, class: 'bracket__match' },
    match.sides.map((side) => h('div', {
      key: side.registrationId,
      class: { bracket__side: true, 'bracket__side--mine': side.mine, 'bracket__side--won': side.won === true, 'bracket__side--lost': side.won === false },
    },
      h('span', { class: 'bracket__school' }, side.school),
      side.gladiator ? h('span', { class: 'muted' }, ` ${side.gladiator.name} (${side.gladiator.class.name}) ${side.gladiator.health.after}/${side.gladiator.health.before}`) : null,
    )),
    note ? h('p', { class: 'muted bracket__note' }, note) : null,
    match.battleId ? h('a', { href: `/arena/battles/${match.battleId}`, 'data-link': true }, 'Watch') : null,
  );
}
