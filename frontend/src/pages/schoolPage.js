import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { ClassPortrait, HealthBar } from '../components/gladiator.js';
import { formatCoins, formatDate } from '../features/shared/format.js';

/** Where each building leads and what it is for. Buildings without a page are not open yet. */
const BUILDINGS = {
  barracks: { href: '/school/gladiators', label: 'View gladiators' },
  slave_trader: { href: '/school/trader', label: 'Visit the trader', about: 'New fighters every 3 hours' },
  forge: { href: '/school/forge', label: 'Visit the forge', about: 'Equipment sets for each class' },
  massage_room: { href: '/school/massage-room', label: 'Visit the massage room', about: 'Restores current health' },
  healer: { href: '/school/doctor', label: 'Visit the doctor', about: 'Treats injuries' },
};

const RESULT_LABELS = { win: 'Win', loss: 'Loss', draw: 'Draw' };

/** The recent battles shown on the overview (the arena page lists all of them). */
const RECENT_BATTLES = 3;

/**
 * The school overview: banner, buildings, gladiators and recent battles. The roster and battles are optional extras
 * loaded alongside the school; the page works without them.
 *
 * @param {{
 *   schoolState: object,
 *   rosterState?: object,
 *   arenaState?: object,
 *   onRetry: () => void,
 * }} props
 */
export function SchoolPage({ schoolState, rosterState = null, arenaState = null, onRetry }) {
  return h('section', { class: 'page school' },
    SchoolTabs('school'),
    ResourceView(schoolState, (school) => [
      Banner(school),
      h('h2', null, 'Buildings'),
      h('ul', { class: 'building-grid' }, school.buildings.map((building) => BuildingCard(building, school))),
      Gladiators(rosterState, school),
      Battles(arenaState),
    ], onRetry, 'Loading your school…'),
  );
}

function Banner(school) {
  return h('header', { class: 'school-banner' },
    h('img', { class: 'school-banner__image', src: '/static/assets/school-banner.svg', alt: '', width: '960', height: '200' }),
    h('div', { class: 'school-banner__text' },
      h('h1', { class: 'school-banner__title' }, `${school.owner.username}'s school`),
      h('p', { class: 'school-banner__facts' },
        `Founded ${formatDate(school.createdAt)} · ${school.barracks.occupied} of ${school.barracks.capacity} places in the barracks`),
    ),
    h('p', { class: 'school-banner__balance balance' }, formatCoins(school.balance, school.currency)),
  );
}

function BuildingCard(building, school) {
  const info = BUILDINGS[building.type];
  const about = building.type === 'barracks'
    ? `${school.barracks.occupied} of ${school.barracks.capacity} places`
    : info?.about ?? 'Not yet available';

  return h('li', { key: building.type, class: 'building-card' },
    h('img', { class: 'building-card__image', src: `/static/assets/buildings/${building.type}.svg`, alt: '', width: '120', height: '72' }),
    h('div', { class: 'building-card__body' },
      h('span', { class: 'building-card__name' }, building.name),
      h('span', { class: 'muted building-card__level' }, `Level ${building.level}`),
      h('span', { class: 'muted building-card__about' }, about),
      info
        ? h('a', { href: info.href, 'data-link': true }, info.label)
        : h('span', { class: 'badge' }, 'Not yet available'),
    ),
  );
}

function Gladiators(rosterState, school) {
  const gladiators = rosterState?.data;
  if (!Array.isArray(gladiators)) {
    return null;
  }
  const free = Math.max(0, school.barracks.capacity - school.barracks.occupied);

  return [
    h('h2', null, 'Your gladiators'),
    h('ul', { class: 'portrait-grid' },
      gladiators.map((g) => h('li', { key: g.id, class: 'gladiator-card' },
        ClassPortrait(g.class, 64),
        h('div', { class: 'gladiator-card__body' },
          h('a', { class: 'gladiator-card__name', href: `/school/gladiators/${g.id}`, 'data-link': true }, g.name),
          h('span', { class: 'muted' }, g.class.name),
          HealthBar(g.health),
        ),
      )),
      free > 0
        ? h('li', { key: 'free', class: 'gladiator-card gladiator-card--free' },
          h('span', null, free === 1 ? '1 free place' : `${free} free places`),
          h('a', { href: '/school/trader', 'data-link': true }, 'Visit the trader'),
        )
        : null,
    ),
  ];
}

function Battles(arenaState) {
  const battles = arenaState?.data?.battles;
  if (!Array.isArray(battles)) {
    return null;
  }

  return [
    h('h2', null, 'Recent battles'),
    battles.length === 0
      ? h('p', { class: 'muted' }, 'Your gladiators have not fought yet. ',
        h('a', { href: '/arena', 'data-link': true }, 'Go to the arena'), '.')
      : h('ul', { class: 'battle-list' }, battles.slice(0, RECENT_BATTLES).map((battle) => h('li', { key: battle.id, class: 'battle-list__item' },
        h('img', { src: '/static/assets/battle.svg', alt: '', width: '26', height: '26' }),
        h('span', { class: `result result--${battle.result}` }, RESULT_LABELS[battle.result] ?? battle.result),
        h('span', { class: 'battle-list__fighters' }, `${battle.gladiator} vs ${battle.opponentGladiator} (${battle.opponent}) · ${battle.format}`),
        h('span', { class: 'muted' }, battle.reward > 0 ? `+${formatCoins(battle.reward)}` : formatDate(battle.foughtAt)),
        h('a', { href: `/arena/battles/${battle.id}`, 'data-link': true }, 'Replay'),
      ))),
  ];
}
