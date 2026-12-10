import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { ActionError } from '../components/arena.js';
import { EquipmentSetCard } from '../components/equipment.js';
import { formatCoins, formatTime } from '../features/shared/format.js';

/**
 * The forge (D-66): sets for sale, sets kept in storage, sets worn by gladiators. Whether an offer can be bought is
 * the server's answer (`unavailableReason`); it checks again when the player buys.
 *
 * @param {{
 *   forgeState: object,
 *   actionState: { pending: string|null, error: string|null },
 *   currency?: string,
 *   onRetry: () => void,
 *   onBuy: (setId: number) => void,
 * }} props
 */
export function ForgePage({ forgeState, actionState, currency, onRetry, onBuy }) {
  const data = forgeState.data;
  return h('section', { class: 'page forge' },
    SchoolTabs('forge'),
    h('header', { class: 'page-header' },
      h('h1', null, data ? `Forge · level ${data.building.level}` : 'Forge'),
      data ? h('p', { class: 'balance' }, formatCoins(data.balance, currency)) : null,
    ),
    ActionError(actionState),
    ResourceView(forgeState, (forge) => [
      Offers(forge, actionState, currency, onBuy),
      Storage(forge.storage),
      Equipped(forge.equipped),
    ], onRetry, 'Loading the forge…'),
  );
}

function Offers(forge, actionState, currency, onBuy) {
  return h('div', { class: 'panel' },
    h('h2', { class: 'panel__title' }, 'For sale'),
    h('p', { class: 'muted' },
      `New sets at ${formatTime(forge.nextBatchAt)}. Sets you do not buy are gone then. A set is sold whole and goes into the forge storage.`),
    h('ul', { class: 'card-grid' }, forge.offers.map((offer) => {
      const buying = actionState.pending === `buy-${offer.id}`;
      const reason = offer.unavailableReason;
      return EquipmentSetCard(offer,
        h('p', { class: 'card__price' }, formatCoins(offer.price, currency)),
        reason && !offer.sold ? h('p', { class: 'muted equipment-set__reason' }, reason) : null,
        h('button', {
          type: 'button',
          class: 'button button--primary',
          disabled: reason !== null || actionState.pending !== null,
          title: reason ?? undefined,
          onClick: () => onBuy(offer.id),
        }, offer.sold ? 'Sold' : (buying ? 'Buying…' : 'Buy set')),
      );
    })),
  );
}

function Storage(storage) {
  return h('div', { class: 'panel' },
    h('h2', { class: 'panel__title' }, 'Forge storage'),
    h('dl', { class: 'facts' },
      h('dt', null, 'Occupied'),
      h('dd', { class: 'forge__slots' }, `${storage.used} of ${storage.capacity} slots`),
      h('dt', null, 'Free'),
      h('dd', null, String(storage.free)),
    ),
    storage.sets.length === 0
      ? h('p', { class: 'muted' }, 'No sets in storage.')
      : [
        h('p', { class: 'muted' }, 'Equip a stored set from the page of a gladiator of its class.'),
        h('ul', { class: 'card-grid' }, storage.sets.map((set) => EquipmentSetCard(set))),
      ],
  );
}

function Equipped(sets) {
  return h('div', { class: 'panel' },
    h('h2', { class: 'panel__title' }, 'Worn by gladiators'),
    h('p', { class: 'muted' }, 'Worn sets do not take storage slots.'),
    sets.length === 0
      ? h('p', { class: 'muted' }, 'None of your gladiators wears a forge set.')
      : h('ul', { class: 'card-grid' }, sets.map((set) => EquipmentSetCard(set,
        h('p', null, 'Worn by ', h('a', { href: `/school/gladiators/${set.gladiator.id}`, 'data-link': true }, set.gladiator.name)),
      ))),
  );
}
