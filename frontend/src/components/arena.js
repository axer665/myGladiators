import { h } from '../core/vdom/vdom.js';

export const STRATEGY_HINTS = {
  aggressive: 'Attacks often and hard, defends less, rests late.',
  balanced: 'Mixes attack and defence, rests at a moderate pace.',
  defensive: 'Defends whenever it can, waits for openings, rests early.',
};

export const STRATEGIES = [
  { id: 'aggressive', name: 'Aggressive' },
  { id: 'balanced', name: 'Balanced' },
  { id: 'defensive', name: 'Defensive' },
];

export const RESULT_LABELS = { win: 'Victory', loss: 'Defeat', draw: 'Draw' };

/** The arena's two sections: ordinary battles and tournaments. */
export function ArenaTabs(active) {
  const tabs = [
    { name: 'arena', href: '/arena', label: 'Ordinary battles' },
    { name: 'tournaments', href: '/arena/tournaments', label: 'Tournaments' },
  ];

  return h('nav', { class: 'tabs', 'aria-label': 'Arena sections' },
    tabs.map((tab) => h('a', {
      key: tab.name,
      href: tab.href,
      'data-link': true,
      class: { tabs__tab: true, 'tabs__tab--active': tab.name === active },
      'aria-current': tab.name === active ? 'page' : null,
    }, tab.label)),
  );
}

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
