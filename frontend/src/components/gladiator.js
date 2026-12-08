import { h } from '../core/vdom/vdom.js';
import { TRAIT_LABELS } from '../features/shared/format.js';

/**
 * The four natural traits as words (the numbers never reach the client).
 * @param {Record<string, string>} traits
 */
export function TraitList(traits) {
  return h('dl', { class: 'traits' },
    Object.entries(TRAIT_LABELS).map(([key, label]) => [
      h('dt', { key: `${key}-label` }, label),
      h('dd', { key: `${key}-value`, class: `trait trait--${traits[key]}` }, traits[key]),
    ]),
  );
}

export function ClassBadge(gladiatorClass) {
  return h('span', { class: 'class-badge', title: gladiatorClass.role }, gladiatorClass.name);
}

export function HealthBar({ current, max }) {
  const percent = max > 0 ? Math.round((current / max) * 100) : 0;
  return h('div', { class: 'health', title: `Health ${current} / ${max}` },
    h('div', { class: 'health__track' },
      h('div', { class: 'health__fill', style: { width: `${percent}%` } }),
    ),
    h('span', { class: 'health__text' }, `${current} / ${max}`),
  );
}
