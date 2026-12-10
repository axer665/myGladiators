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

/** Server schedules are in UTC (tournaments, trader batches): "12:30 UTC". */
export function formatUtcTime(iso) {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) {
    return String(iso);
  }
  const pad = (n) => String(n).padStart(2, '0');
  return `${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())} UTC`;
}

/** A ticking clock in UTC: "13:05:42 UTC". */
export function formatUtcClock(ms) {
  const date = new Date(ms);
  if (Number.isNaN(date.getTime())) {
    return '';
  }
  const pad = (n) => String(n).padStart(2, '0');
  return `${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())}:${pad(date.getUTCSeconds())} UTC`;
}

export const TRAIT_LABELS = {
  strength: 'Strength',
  agility: 'Agility',
  accuracy: 'Accuracy',
  endurance: 'Endurance',
};

/** Time left as "4:05" or "1:02:03"; "0:00" once past. */
export function formatCountdown(ms) {
  const total = Math.max(0, Math.ceil(ms / 1000));
  const h = Math.floor(total / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = String(total % 60).padStart(2, '0');
  return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}
