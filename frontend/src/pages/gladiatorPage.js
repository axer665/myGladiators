import { h } from '../core/vdom/vdom.js';
import { ResourceView, SchoolTabs } from '../components/resource.js';
import { ClassBadge, ClassPortrait, HealthBar, TraitList } from '../components/gladiator.js';
import { findGladiator } from '../features/gladiators/rosterStore.js';
import { formatDate } from '../features/shared/format.js';
import { ActionError } from '../components/arena.js';
import { EquipmentSetCard } from '../components/equipment.js';

/**
 * @param {{
 *   id: string,
 *   rosterState: object,
 *   releaseState: { pendingId: number|null, error: string|null },
 *   onRetry: () => void,
 *   onRelease: (gladiator: object) => void,
 *   equipmentState?: object, the gladiator's equipment (GET /api/gladiators/{id}/equipment)
 *   equipmentAction?: { pending: string|null, error: string|null },
 *   onEquip?: (setId: number) => void,
 *   onUnequip?: () => void,
 * }} props
 */
export function GladiatorPage({
  id, rosterState, releaseState, onRetry, onRelease,
  equipmentState = null, equipmentAction = { pending: null, error: null }, onEquip = () => {}, onUnequip = () => {},
}) {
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
        h('header', { class: 'page-header gladiator__header' },
          ClassPortrait(gladiator.class, 96),
          h('h1', null, gladiator.name),
          ClassBadge(gladiator.class),
        ),
        h('p', { class: 'muted' }, gladiator.class.role),
        h('h2', null, 'Health'),
        HealthBar(gladiator.health),
        h('h2', null, 'Natural traits'),
        TraitList(gladiator.traits),
        h('p', { class: 'muted' }, `Joined your school: ${formatDate(gladiator.acquiredAt)}`),
        Equipment(gladiator, equipmentState, equipmentAction, onEquip, onUnequip),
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

/**
 * The gladiator's forge set (D-66). Equip, replace and remove are decided by the server; the buttons only reflect
 * the last screen it sent, with the reason when an action is not possible.
 */
function Equipment(gladiator, equipmentState, action, onEquip, onUnequip) {
  const data = equipmentState?.data;
  if (!data || data.gladiator.id !== gladiator.id) {
    return [h('h2', null, 'Equipment'), h('p', { class: 'muted' }, equipmentState?.error ?? 'Loading equipment…')];
  }
  const { equipped, compatible, storage } = data;
  const className = gladiator.class.name;
  const busy = action.pending !== null;
  const storageFull = storage.free === 0;

  return h('section', { class: 'gladiator__equipment' },
    h('h2', null, 'Equipment'),
    ActionError(action),
    equipped
      ? h('ul', { class: 'card-grid' }, EquipmentSetCard(equipped,
        h('p', { class: 'muted' }, 'Worn now.'),
        storageFull
          ? h('p', { class: 'muted equipment-set__reason' },
            `The forge storage is full (${storage.used} of ${storage.capacity}), so this set cannot be taken off. You can still replace it with a stored set.`)
          : null,
        h('button', {
          type: 'button',
          class: 'button',
          disabled: busy || storageFull,
          onClick: () => onUnequip(),
        }, action.pending === 'unequip' ? 'Removing…' : 'Remove (back to storage)'),
      ))
      : h('p', { class: 'muted' }, `No forge set: ${gladiator.name} fights with the standard ${className} kit.`),
    h('h3', null, `${className} sets in the forge storage`),
    compatible.length === 0
      ? h('p', { class: 'muted' }, `No ${className} sets in storage. `,
        h('a', { href: '/school/forge', 'data-link': true }, 'Buy one at the forge'), '.')
      : h('ul', { class: 'card-grid' }, compatible.map((set) => EquipmentSetCard(set,
        h('button', {
          type: 'button',
          class: 'button button--primary',
          disabled: busy,
          onClick: () => onEquip(set.id),
        }, action.pending === `equip-${set.id}` ? 'Equipping…' : (equipped ? 'Replace with this set' : 'Equip')),
      ))),
    h('p', { class: 'muted' }, `Forge storage: ${storage.used} of ${storage.capacity} slots used.`),
  );
}
