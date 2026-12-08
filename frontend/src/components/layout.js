import { h } from '../core/vdom/vdom.js';
import { sectionOf } from '../app/routes.js';

const NAV_ITEMS = [
  { section: 'school', href: '/school', label: 'School' },
  { section: 'arena', href: '/arena', label: 'Arena' },
];

/**
 * Shell layout: header with navigation and account controls, then the current page.
 * @param {{ session: object, route: { name: string|null }, page: object }} props
 */
export function AppLayout({ session, route, page }) {
  const activeSection = sectionOf(route.name);

  return h('div', { class: 'app' },
    h('header', { class: 'app-header' },
      h('div', { class: 'container app-header__inner' },
        h('a', { class: 'brand', href: '/school', 'data-link': true }, 'Gladiator School'),
        h('nav', { class: 'app-nav', 'aria-label': 'Main' },
          NAV_ITEMS.map((item) => h('a', {
            key: item.section,
            href: item.href,
            'data-link': true,
            class: { 'app-nav__link': true, 'app-nav__link--active': activeSection === item.section },
            'aria-current': activeSection === item.section ? 'page' : null,
          }, item.label)),
        ),
        AccountControls(session),
      ),
    ),
    h('main', { class: 'container app-main' }, page),
  );
}

function AccountControls(session) {
  return h('div', { class: 'account' },
    session.user ? h('span', { class: 'account__name' }, session.user.username) : null,
    // A normal form submit: the server destroys the session and redirects.
    h('form', { method: 'post', action: '/logout', class: 'inline-form' },
      h('input', { type: 'hidden', name: '_csrf', value: session.csrfToken }),
      h('button', { type: 'submit', class: 'link-button' }, 'Log out'),
    ),
  );
}
