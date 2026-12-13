import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { ClassBadge, ClassPortrait, TraitList } from '../components/gladiator.js';
import { formatCoins, formatTime } from '../features/shared/format.js';

/**
 * Whether there is enough money or barracks space is decided by the server when
 * the player buys; the page only shows the result.
 *
 * @param {{
 *   traderState: object,
 *   schoolState: object,
 *   purchaseState: { pendingOfferId: number|null, message: string|null, error: string|null },
 *   onRetry: () => void,
 *   onBuy: (offerId: number) => void,
 * }} props
 */
export function TraderPage({ traderState, schoolState, purchaseState, onRetry, onBuy }) {
  const school = schoolState.data;

  return h('section', { class: 'page' },
    SchoolTabs('trader'),
    h('header', { class: 'page-header' },
      h('h1', null, 'Slave trader'),
      school ? h('p', { class: 'balance' }, formatCoins(school.balance, school.currency)) : null,
    ),
    purchaseState.message ? h('div', { class: 'alert alert--success', role: 'status' }, purchaseState.message) : null,
    purchaseState.error ? h('div', { class: 'alert alert--error', role: 'alert' }, purchaseState.error) : null,
    ResourceView(traderState, (batch) => [
      h('p', { class: 'muted' },
        `New gladiators arrive at ${formatTime(batch.nextBatchAt)}. Gladiators you do not buy leave with the trader.`),
      h('ul', { class: 'card-grid' },
        batch.offers.map((offer) => OfferCard(offer, school?.currency, purchaseState.pendingOfferId, onBuy)),
      ),
    ], onRetry, 'Loading the trader’s gladiators…'),
  );
}

function OfferCard(offer, currency, pendingOfferId, onBuy) {
  const buying = pendingOfferId === offer.id;

  return h('li', { key: offer.id, class: { card: true, 'card--sold': offer.sold } },
    h('div', { class: 'card__identity' },
      ClassPortrait(offer.class, 56),
      h('div', null,
        h('span', { class: 'card__title' }, offer.name),
        ClassBadge(offer.class),
      ),
    ),
    TraitList(offer.traits),
    h('p', { class: 'card__price' }, formatCoins(offer.price, currency)),
    h('button', {
      type: 'button',
      class: 'button button--primary',
      disabled: offer.sold || pendingOfferId !== null,
      onClick: () => onBuy(offer.id),
    }, offer.sold ? 'Sold' : (buying ? 'Buying…' : 'Buy')),
  );
}
