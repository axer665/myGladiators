/**
 * Client-side router for the authenticated game shell (History API).
 *
 * The server decides who may load the shell at all; this router only picks which
 * section to show. Every route here must also exist on the server (routes/web.php),
 * so that reloading the page or opening a link directly works.
 */

/**
 * @typedef {{ name: string, path: string }} RouteDefinition
 * @typedef {{ name: string, params: Record<string, string> }} RouteMatch
 */

/**
 * Compiles patterns such as "/arena/:id" into matchers.
 * @param {RouteDefinition[]} definitions
 */
export function compileRoutes(definitions) {
  return definitions.map(({ name, path }) => {
    const keys = [];
    const source = path
      .split('/')
      .map((segment) => {
        if (segment.startsWith(':')) {
          keys.push(segment.slice(1));
          return '([^/]+)';
        }
        return segment.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      })
      .join('/');
    return { name, path, keys, regex: new RegExp(`^${source}$`) };
  });
}

/**
 * @param {ReturnType<typeof compileRoutes>} routes
 * @param {string} pathname
 * @returns {RouteMatch|null}
 */
export function matchRoute(routes, pathname) {
  const path = normalizePath(pathname);
  for (const route of routes) {
    const match = route.regex.exec(path);
    if (match) {
      const params = {};
      route.keys.forEach((key, index) => {
        params[key] = decodeURIComponent(match[index + 1]);
      });
      return { name: route.name, params };
    }
  }
  return null;
}

export function normalizePath(pathname) {
  const collapsed = `/${pathname.split('/').filter(Boolean).join('/')}`;
  return collapsed;
}

/**
 * @param {object} options
 * @param {RouteDefinition[]} options.routes
 * @param {(match: RouteMatch, path: string) => void} options.onChange
 * @param {Window} [options.win]
 */
export function createRouter({ routes, onChange, win = window }) {
  const compiled = compileRoutes(routes);

  function resolve() {
    const path = normalizePath(win.location.pathname);
    onChange(matchRoute(compiled, path) ?? { name: 'not-found', params: {} }, path);
  }

  function navigate(path) {
    if (normalizePath(path) !== normalizePath(win.location.pathname)) {
      win.history.pushState({}, '', path);
    }
    resolve();
  }

  function onClick(event) {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
      return;
    }
    const link = event.target instanceof Element ? event.target.closest('a[data-link]') : null;
    if (!link || link.target === '_blank') {
      return;
    }
    const url = new URL(link.href, win.location.href);
    if (url.origin !== win.location.origin) {
      return;
    }
    event.preventDefault();
    navigate(url.pathname);
  }

  function start() {
    win.addEventListener('popstate', resolve);
    win.document.addEventListener('click', onClick);
    resolve();
  }

  function stop() {
    win.removeEventListener('popstate', resolve);
    win.document.removeEventListener('click', onClick);
  }

  return { start, stop, navigate };
}
