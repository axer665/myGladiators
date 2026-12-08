/**
 * JSON API client.
 *
 * - Sends cookies (same-origin session) and the CSRF token on state-changing requests.
 * - Unwraps `{ data }` responses; turns `{ error }` responses into ApiError.
 * - Calls onUnauthenticated() on 401 (the session expired or the user logged out elsewhere).
 */

export class ApiError extends Error {
  /**
   * @param {number} status HTTP status (0 for network failures)
   * @param {string} code machine-readable error code from the server
   * @param {string} message message safe to show to the user
   * @param {Record<string, string>} [fields] per-field validation messages
   */
  constructor(status, code, message, fields = {}) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.fields = fields;
  }
}

/**
 * @param {object} options
 * @param {() => string} options.getCsrfToken
 * @param {() => void} [options.onUnauthenticated]
 * @param {typeof fetch} [options.fetchImpl]
 */
export function createHttpClient({ getCsrfToken, onUnauthenticated, fetchImpl }) {
  const doFetch = fetchImpl ?? ((...args) => globalThis.fetch(...args));

  async function request(method, url, body) {
    const headers = { Accept: 'application/json' };
    const init = { method, headers, credentials: 'same-origin' };

    if (method !== 'GET') {
      headers['X-CSRF-Token'] = getCsrfToken();
      if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(body);
      }
    }

    let response;
    try {
      response = await doFetch(url, init);
    } catch {
      throw new ApiError(0, 'network_error', 'Could not reach the server. Check your connection and try again.');
    }

    let payload = null;
    try {
      payload = await response.json();
    } catch {
      payload = null;
    }

    if (response.status === 401 && onUnauthenticated) {
      onUnauthenticated();
    }

    if (!response.ok) {
      const error = payload?.error ?? {};
      throw new ApiError(
        response.status,
        error.code ?? 'http_error',
        error.message ?? `The request failed (HTTP ${response.status}).`,
        error.fields ?? {},
      );
    }

    return payload?.data;
  }

  return {
    get: (url) => request('GET', url),
    post: (url, body) => request('POST', url, body),
  };
}
