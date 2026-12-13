import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { ClassBadge, ClassPortrait, HealthBar, TraitList } from '../components/gladiator.js';

/**
 * @param {{ rosterState: object, schoolState: object, onRetry: () => void }} props
 */
export function RosterPage({ rosterState, schoolState, onRetry }) {
  const barracks = schoolState.data?.barracks;

  return h('section', { class: 'page' },
    SchoolTabs('gladiators'),
    h('header', { class: 'page-header' },
      h('h1', null, 'Gladiators'),
      barracks ? h('p', { class: 'muted' }, `${barracks.occupied} / ${barracks.capacity} places in the barracks`) : null,
    ),
    ResourceView(rosterState, (gladiators) => (gladiators.length === 0
      ? h('div', { class: 'empty' },
        h('p', null, 'Your school has no gladiators yet.'),
        h('a', { class: 'button button--primary', href: '/school/trader', 'data-link': true }, 'Visit the slave trader'),
      )
      : h('ul', { class: 'card-grid' },
        gladiators.map((gladiator) => h('li', { key: gladiator.id, class: 'card' },
          h('div', { class: 'card__identity' },
            ClassPortrait(gladiator.class, 56),
            h('div', null,
              h('a', { class: 'card__title', href: `/school/gladiators/${gladiator.id}`, 'data-link': true }, gladiator.name),
              ClassBadge(gladiator.class),
            ),
          ),
          HealthBar(gladiator.health),
          TraitList(gladiator.traits),
        )),
      )
    ), onRetry, 'Loading your gladiators…'),
  );
}
