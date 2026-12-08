import { h } from '../core/vdom/vdom.js';

export function NotFoundPage() {
  return h('section', { class: 'page' },
    h('h1', null, 'Page not found'),
    h('p', null, h('a', { href: '/school', 'data-link': true }, 'Back to your school')),
  );
}
