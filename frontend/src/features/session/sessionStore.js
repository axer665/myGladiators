import { createStore } from '../../core/state/store.js';

/**
 * Who is logged in, plus the CSRF token for state-changing requests.
 * @param {string} csrfToken initial token from the shell page's <meta> tag
 */
export function createSessionStore(csrfToken) {
  return createStore(
    { status: 'loading', user: null, csrfToken, error: null },
    {
      loaded: (_state, { user, csrfToken: token }) => ({ status: 'ready', user, csrfToken: token, error: null }),
      failed: (_state, message) => ({ status: 'error', error: message }),
    },
  );
}
