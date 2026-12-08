import { h } from '../core/vdom/vdom.js';

export const STRATEGY_HINTS = {
  aggressive: 'Attacks often and hard, defends less, rests late.',
  balanced: 'Mixes attack and defence, rests at a moderate pace.',
  defensive: 'Defends whenever it can, waits for openings, rests early.',
};

export const RESULT_LABELS = { win: 'Victory', loss: 'Defeat', draw: 'Draw' };

export function ClassList(classes) {
  return h('ul', { class: 'tag-list' },
    classes.map((c) => h('li', { key: c.id, class: 'class-badge', title: c.role }, c.name)),
  );
}

export function ActionError(actionState) {
  return actionState.error ? h('div', { class: 'alert alert--error', role: 'alert' }, actionState.error) : null;
}

export function BackLink(href, label) {
  return h('p', { class: 'back-link' }, h('a', { href, 'data-link': true }, `← ${label}`));
}
