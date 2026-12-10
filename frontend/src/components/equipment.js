import { h } from '../core/vdom/vdom.js';
import { ClassBadge } from './gladiator.js';
import { bonusText } from '../features/forge/forgeStore.js';

/** Quality badge: Common / Good / Excellent. */
export function QualityBadge(quality) {
  return h('span', { class: `quality-badge quality-badge--${quality.id}` }, quality.name);
}

/**
 * The contents of one equipment set: class, quality, pieces and its own rolled bonuses.
 * `extra` is appended inside the card (price, buttons, wearer).
 */
export function EquipmentSetCard(set, ...extra) {
  return h('li', { key: set.id, class: { card: true, 'equipment-set': true, 'card--sold': Boolean(set.sold) } },
    h('div', { class: 'equipment-set__header' },
      h('span', { class: 'card__title' }, `${set.class.name} set`),
      QualityBadge(set.quality),
    ),
    ClassBadge(set.class),
    h('p', { class: 'muted equipment-set__components' }, set.components.join(' · ')),
    h('ul', { class: 'equipment-set__bonuses' },
      set.bonuses.map((bonus) => h('li', { key: bonus.attribute }, bonusText(bonus))),
    ),
    ...extra,
  );
}
