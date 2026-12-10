import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { formatCoins, formatDate } from '../features/shared/format.js';

/** Where each building leads. Buildings without a page are not open yet. */
const BUILDING_LINKS = {
  barracks: { href: '/school/gladiators', label: 'View gladiators' },
  slave_trader: { href: '/school/trader', label: 'Visit the trader' },
  massage_room: { href: '/school/massage-room', label: 'Visit the massage room' },
  forge: { href: '/school/forge', label: 'Visit the forge' },
  healer: { href: '/school/doctor', label: 'Visit the doctor' },
};

/**
 * @param {{ schoolState: object, onRetry: () => void }} props
 */
export function SchoolPage({ schoolState, onRetry }) {
  return h('section', { class: 'page' },
    SchoolTabs('school'),
    ResourceView(schoolState, (school) => [
      h('header', { class: 'page-header' },
        h('h1', null, `${school.owner.username}'s school`),
        h('p', { class: 'balance' }, formatCoins(school.balance, school.currency)),
      ),
      h('dl', { class: 'facts' },
        h('dt', null, 'Founded'),
        h('dd', null, formatDate(school.createdAt)),
        h('dt', null, 'Gladiators'),
        h('dd', null, `${school.barracks.occupied} of ${school.barracks.capacity} places in the barracks`),
      ),
      h('h2', null, 'Buildings'),
      h('ul', { class: 'building-list' },
        school.buildings.map((building) => BuildingItem(building)),
      ),
    ], onRetry, 'Loading your school…'),
  );
}

function BuildingItem(building) {
  const link = BUILDING_LINKS[building.type];

  return h('li', { key: building.type, class: 'building-list__item' },
    h('span', { class: 'building-list__name' },
      building.name,
      h('span', { class: 'muted' }, ` · level ${building.level}`),
    ),
    link
      ? h('a', { href: link.href, 'data-link': true }, link.label)
      : h('span', { class: 'badge' }, 'Not yet available'),
  );
}
