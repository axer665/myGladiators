import { h } from '../core/vdom/vdom.js';

export function ArenaPage() {
  return h('section', { class: 'page' },
    h('h1', null, 'Arena'),
    h('p', { class: 'muted' }, 'Match requests and battles are not available yet.'),
  );
}
