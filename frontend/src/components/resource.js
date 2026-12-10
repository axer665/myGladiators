import { h } from '../core/vdom/vdom.js';

/**
 * Renders a resource store's state: the data when available (kept during reloads),
 * otherwise a loading message or an error with a retry button.
 *
 * @param {{ status: string, data: any, error: string|null }} state
 * @param {(data: any) => any} renderData
 * @param {() => void} onRetry
 * @param {string} [loadingText]
 */
export function ResourceView(state, renderData, onRetry, loadingText = 'Loading…') {
  if (state.data !== null && state.data !== undefined) {
    return [
      state.error ? h('div', { class: 'alert alert--error', role: 'alert' }, state.error) : null,
      renderData(state.data),
    ];
  }

  if (state.status === 'error') {
    return [
      h('div', { class: 'alert alert--error', role: 'alert' }, state.error),
      h('button', { type: 'button', class: 'button', onClick: onRetry }, 'Try again'),
    ];
  }

  return h('p', { class: 'muted' }, loadingText);
}

/** Tabs for the school's sections. */
export function SchoolTabs(active) {
  const tabs = [
    { name: 'school', href: '/school', label: 'Overview' },
    { name: 'gladiators', href: '/school/gladiators', label: 'Gladiators' },
    { name: 'trader', href: '/school/trader', label: 'Slave trader' },
    { name: 'forge', href: '/school/forge', label: 'Forge' },
    { name: 'massage', href: '/school/massage-room', label: 'Massage room' },
    { name: 'doctor', href: '/school/doctor', label: 'Doctor' },
  ];

  return h('nav', { class: 'tabs', 'aria-label': 'School sections' },
    tabs.map((tab) => h('a', {
      key: tab.name,
      href: tab.href,
      'data-link': true,
      class: { tabs__tab: true, 'tabs__tab--active': tab.name === active },
      'aria-current': tab.name === active ? 'page' : null,
    }, tab.label)),
  );
}
