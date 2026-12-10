import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { ActionError } from '../components/arena.js';
import { ClassBadge, HealthBar } from '../components/gladiator.js';
import { doctorSelection, maxHealthAfter } from '../features/doctor/doctorStore.js';
import { formatCountdown } from '../features/shared/format.js';

const BODY_PARTS = { head: 'Head', torso: 'Torso', arm: 'Arm', leg: 'Leg' };

/**
 * The doctor: one procedure treats one injury of one gladiator, instantly. Procedures come back one hour after use.
 * Whether a treatment is allowed is decided by the server; the page shows its answer.
 *
 * @param {{
 *   doctorState: object,
 *   formState: { gladiatorId: number|null, injuryId: number|null },
 *   actionState: { pending: string|null, error: string|null },
 *   serverNow?: number|null, server time in ms, ticking (falls back to the screen's serverTime)
 *   onRetry: () => void,
 *   onChooseGladiator: (gladiatorId: number) => void,
 *   onChooseInjury: (injuryId: number) => void,
 *   onTreat: (injuryId: number) => void,
 * }} props
 */
export function DoctorPage(props) {
  return h('section', { class: 'page doctor' },
    h('header', { class: 'page-header' }, h('h1', null, 'School')),
    SchoolTabs('doctor'),
    ActionError(props.actionState),
    ResourceView(props.doctorState, (data) => DoctorView(data, props), props.onRetry, 'Loading the doctor…'),
  );
}

function DoctorView(data, props) {
  const now = props.serverNow ?? Date.parse(data.serverTime);
  return [
    StatusPanel(data, now),
    data.gladiators.length === 0
      ? h('div', { class: 'panel' }, h('p', null, 'None of your gladiators is injured. Injuries come from critical hits in battle.'))
      : Treatment(data, props, now),
  ];
}

function nextProcedureText(procedures, now) {
  if (procedures.nextAt === null) {
    return 'All procedures are ready.';
  }
  return `Next procedure in ${formatCountdown(Date.parse(procedures.nextAt) - now)}.`;
}

function StatusPanel(data, now) {
  const { building, procedures } = data;
  return h('div', { class: 'panel' },
    h('h2', { class: 'panel__title' }, `${building.name} · level ${building.level}`),
    h('dl', { class: 'facts' },
      h('dt', null, 'Procedures available'),
      h('dd', { class: 'doctor__procedures' }, `${procedures.available} of ${procedures.capacity}`),
      h('dt', null, 'Next procedure'),
      h('dd', null, procedures.nextAt === null ? 'All ready' : formatCountdown(Date.parse(procedures.nextAt) - now)),
    ),
    h('p', { class: 'muted' }, 'One procedure fully treats one injury and restores the maximum health it took. '
      + 'Each used procedure is ready again one hour later. Current health is not restored by the doctor.'),
  );
}

function Treatment(data, props, now) {
  const { gladiator, injury } = doctorSelection(props.formState, data.gladiators);
  return [
    h('div', { class: 'panel' },
      h('h2', { class: 'panel__title' }, 'Injured gladiators'),
      h('ul', { class: 'doctor__list' }, data.gladiators.map((g) => h('li', { key: g.id },
        h('button', {
          type: 'button',
          class: { 'doctor__gladiator': true, 'doctor__gladiator--active': g.id === gladiator.id },
          'aria-pressed': g.id === gladiator.id ? 'true' : 'false',
          onClick: () => props.onChooseGladiator(g.id),
        },
          h('span', { class: 'doctor__name' }, g.name),
          h('span', { class: 'muted' }, ` ${g.class.name} · health ${g.health.current}/${g.health.max} · `
            + `${g.injuries.length} ${g.injuries.length === 1 ? 'injury' : 'injuries'}`),
        ),
      ))),
    ),
    SelectedGladiator(data, gladiator, injury, props, now),
  ];
}

function SelectedGladiator(data, gladiator, injury, { actionState, onChooseInjury, onTreat }, now) {
  const { procedures } = data;
  const canTreat = procedures.available > 0;
  return h('form', {
    class: 'panel',
    onSubmit: (event) => {
      event.preventDefault();
      if (injury && canTreat) {
        onTreat(injury.id);
      }
    },
  },
    h('div', { class: 'doctor__header' },
      h('h2', { class: 'panel__title' }, gladiator.name),
      ClassBadge(gladiator.class),
    ),
    HealthBar(gladiator.health),
    h('p', null, `Maximum health now ${gladiator.health.max} of ${gladiator.health.base}`
      + (injury ? `; after treating ${injury.name}: ${maxHealthAfter(gladiator, injury)}.` : '.')),
    h('fieldset', { class: 'form-row' },
      h('legend', { class: 'form-label' }, 'Choose the injury to treat'),
      gladiator.injuries.map((i) => h('label', { key: i.id, class: 'choice choice--block' },
        h('input', {
          type: 'radio',
          name: 'doctor-injury',
          value: String(i.id),
          checked: injury?.id === i.id,
          onChange: () => onChooseInjury(i.id),
        }),
        ` ${i.name} (${BODY_PARTS[i.bodyPart] ?? i.bodyPart}) · -${i.penalty} maximum health`,
        i.description ? h('span', { class: 'muted choice__hint' }, i.description) : null,
      )),
    ),
    canTreat
      ? null
      : h('p', { class: 'alert alert--warning', role: 'status' }, `No procedures available. ${nextProcedureText(procedures, now)}`),
    h('button', {
      type: 'submit',
      class: 'button button--primary',
      disabled: !canTreat || !injury || actionState.pending !== null,
    }, actionState.pending === 'treat' ? 'Treating…' : injury ? `Confirm treatment: ${injury.name}` : 'Choose an injury'),
  );
}
