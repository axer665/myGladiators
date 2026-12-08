/** Formatting helpers for display only. */

export function formatCoins(amount, currency = 'denarii') {
  return `${Number(amount).toLocaleString('en-US')} ${currency}`;
}

export function formatDate(iso) {
  const date = new Date(iso);
  return Number.isNaN(date.getTime()) ? String(iso) : date.toLocaleDateString(undefined, { dateStyle: 'long' });
}

export function formatTime(iso) {
  const date = new Date(iso);
  return Number.isNaN(date.getTime()) ? String(iso) : date.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
}

export const TRAIT_LABELS = {
  strength: 'Strength',
  agility: 'Agility',
  accuracy: 'Accuracy',
  endurance: 'Endurance',
};
