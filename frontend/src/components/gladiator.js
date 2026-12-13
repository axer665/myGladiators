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

/** Classes with their own portrait in /static/assets/classes/. */
const PORTRAITS = new Set(['murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius', 'provocator']);

/**
 * The class's portrait (an SVG file). Decorative: the class name is always shown next to it.
 */
export function ClassPortrait(gladiatorClass, size = 56) {
  const file = PORTRAITS.has(gladiatorClass.id) ? gladiatorClass.id : 'unknown';
  return h('img', {
    class: 'portrait',
    src: `/static/assets/classes/${file}.svg`,
    alt: '',
    width: String(size),
    height: String(size),
  });
}
