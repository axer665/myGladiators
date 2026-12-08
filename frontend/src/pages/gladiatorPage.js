import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { ClassBadge, HealthBar, TraitList } from '../components/gladiator.js';
import { findGladiator } from '../features/gladiators/rosterStore.js';
import { formatDate } from '../features/shared/format.js';

/**
 * @param {{
 *   id: string,
 *   rosterState: object,
 *   releaseState: { pendingId: number|null, error: string|null },
 *   onRetry: () => void,
 *   onRelease: (gladiator: object) => void,
 * }} props
 */
export function GladiatorPage({ id, rosterState, releaseState, onRetry, onRelease }) {
  return h('section', { class: 'page' },
    SchoolTabs('gladiators'),
    ResourceView(rosterState, () => {
      const gladiator = findGladiator(rosterState, id);
      if (!gladiator) {
        return [
          h('h1', null, 'Gladiator not found'),
          h('p', null, h('a', { href: '/school/gladiators', 'data-link': true }, 'Back to your gladiators')),
        ];
      }

      const releasing = releaseState.pendingId === gladiator.id;
      return h('article', { class: 'gladiator' },
        h('header', { class: 'page-header' },
          h('h1', null, gladiator.name),
          ClassBadge(gladiator.class),
        ),
        h('p', { class: 'muted' }, gladiator.class.role),
        h('h2', null, 'Health'),
        HealthBar(gladiator.health),
        h('h2', null, 'Natural traits'),
        TraitList(gladiator.traits),
        h('p', { class: 'muted' }, `Joined your school: ${formatDate(gladiator.acquiredAt)}`),
        h('h2', null, 'Release'),
        h('p', null, 'A released gladiator leaves your school for good. You get no denarii back.'),
        releaseState.error ? h('div', { class: 'alert alert--error', role: 'alert' }, releaseState.error) : null,
        h('button', {
          type: 'button',
          class: 'button button--danger',
          disabled: releasing,
          onClick: () => onRelease(gladiator),
        }, releasing ? 'Releasing…' : `Release ${gladiator.name}`),
      );
    }, onRetry, 'Loading gladiator…'),
  );
}
