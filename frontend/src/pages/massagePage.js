import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { ActionError } from '../components/arena.js';
import { ClassBadge, HealthBar } from '../components/gladiator.js';
import { energyAt, healingPlan, massageSelection } from '../features/massage/massageStore.js';
import { formatCountdown } from '../features/shared/format.js';

/**
 * The massage room: the therapist's energy restores current health, instantly. The amount, cost and limits shown here
 * are a preview; the server recomputes and checks everything when the player confirms.
 *
 * @param {{
 *   massageState: object,
 *   formState: { gladiatorId: number|null, amount: number|null },
 *   actionState: { pending: string|null, error: string|null },
 *   serverNow?: number|null, server time in ms, ticking (falls back to the screen's serverTime)
 *   onRetry: () => void,
 *   onChooseGladiator: (gladiatorId: number) => void,
 *   onChooseAmount: (amount: number) => void,
 *   onHeal: (treatment: { gladiatorId: number, health: number }) => void,
 * }} props
 */
export function MassagePage(props) {
  return h('section', { class: 'page massage' },
    h('header', { class: 'page-header' }, h('h1', null, 'School')),
    SchoolTabs('massage'),
    ActionError(props.actionState),
    ResourceView(props.massageState, (data) => MassageView(data, props), props.onRetry, 'Loading the massage room…'),
  );
}

function MassageView(data, props) {
  const now = props.serverNow ?? Date.parse(data.serverTime);
  const energy = energyAt(data, now);
  return [
    TherapistPanel(data, energy),
    data.gladiators.length === 0
      ? h('div', { class: 'panel' }, h('p', null, 'All your gladiators are at full health.'))
      : Treatment(data, props, energy),
  ];
}

function TherapistPanel(data, energy) {
  const { building, therapist } = data;
  const full = energy >= therapist.maxEnergy;
  const progress = full ? 100 : Math.floor((energy % 1) * 100);
  const toNext = full ? null : ((1 - (energy % 1)) * 3_600_000) / therapist.energyPerHour;
  return h('div', { class: 'panel' },
    h('h2', { class: 'panel__title' }, `${building.name} · level ${building.level}`),
    h('dl', { class: 'facts' },
      h('dt', null, 'Therapist energy'),
      h('dd', { class: 'massage__energy' }, `${Math.floor(energy)} / ${therapist.maxEnergy}`),
      h('dt', null, 'Regeneration'),
      h('dd', null, `${therapist.energyPerHour} energy per hour`),
      h('dt', null, 'Healing'),
      h('dd', null, `${therapist.healthPerEnergy} health per energy`),
      h('dt', null, 'Next energy point'),
      h('dd', null, full ? 'Energy is full' : `${progress}% · in ${formatCountdown(toNext)}`),
    ),
    full ? null : h('div', {
      class: 'massage__progress', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(progress),
    }, h('span', { style: { width: `${progress}%` } })),
    h('p', { class: 'muted' }, 'The therapist restores current health only, up to each gladiator\'s current maximum. '
      + 'Injuries and the maximum health they take are treated by the doctor.'),
  );
}

function Treatment(data, props, energy) {
  const gladiator = massageSelection(props.formState, data.gladiators);
  return [
    h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, 'Gladiators who need healing'),
      h('ul', { class: 'doctor__list' }, data.gladiators.map((g) => h('li', { key: g.id },
        h('button', {
          type: 'button',
          class: { doctor__gladiator: true, 'doctor__gladiator--active': g.id === gladiator.id },
          'aria-pressed': g.id === gladiator.id ? 'true' : 'false',
          onClick: () => props.onChooseGladiator(g.id),
        },
          h('span', { class: 'doctor__name' }, g.name),
          h('span', { class: 'muted' }, ` ${g.class.name} · health ${g.health.current}/${g.health.max}`
            + (g.injuries.length > 0 ? ` · injured: ${g.injuries.map((i) => i.name).join(', ')}` : '')),
        ),
      ))),
    ),
    HealingForm(data, gladiator, props, energy),
  ];
}

function HealingForm(data, gladiator, { formState, actionState, onChooseAmount, onHeal }, energy) {
  const plan = healingPlan(gladiator, formState, energy, data.therapist.healthPerEnergy);
  const reduced = gladiator.health.max < gladiator.health.base;
  return h('form', {
    class: 'panel',
    onSubmit: (event) => {
      event.preventDefault();
      if (plan.amount > 0) {
        onHeal({ gladiatorId: gladiator.id, health: plan.amount });
      }
    },
  },
    h('div', { class: 'doctor__header' },
      h('h2', { class: 'panel__title' }, gladiator.name),
      ClassBadge(gladiator.class),
    ),
    HealthBar(gladiator.health),
    reduced
      ? h('p', { class: 'muted' }, `Injuries hold maximum health at ${gladiator.health.max} of ${gladiator.health.base} `
        + `(${gladiator.injuries.map((i) => i.name).join(', ')}). The massage cannot go above it.`)
      : null,
    plan.max === 0
      ? h('p', { class: 'alert alert--warning', role: 'status' }, 'The therapist does not have enough energy to heal yet.')
      : [
        h('label', { class: 'form-row' },
          h('span', { class: 'form-label' }, `Health to restore: ${plan.amount}`),
          h('input', {
            type: 'range',
            class: 'massage__slider',
            min: '1',
            max: String(plan.max),
            step: '1',
            value: String(plan.amount),
            onInput: (event) => onChooseAmount(Number(event.target.value)),
          }),
        ),
        h('dl', { class: 'facts' },
          h('dt', null, 'Resulting health'),
          h('dd', null, `${plan.resultingHealth} / ${gladiator.health.max}`),
          h('dt', null, 'Energy cost'),
          h('dd', null, String(plan.cost)),
          h('dt', null, 'Energy left'),
          h('dd', null, String(plan.remainingEnergy)),
        ),
        plan.max < plan.missing
          ? h('p', { class: 'muted' }, `Missing ${plan.missing} health; the therapist's energy covers ${plan.max} now.`)
          : null,
      ],
    h('button', {
      type: 'submit',
      class: 'button button--primary',
      disabled: plan.amount === 0 || actionState.pending !== null,
    }, actionState.pending === 'heal' ? 'Healing…' : `Confirm massage: +${plan.amount} health`),
  );
}
