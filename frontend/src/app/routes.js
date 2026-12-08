/**
 * Client routes of the game shell. Each path must also be served by the
 * backend shell route (backend/routes/web.php) behind the Authenticate middleware.
 * `section` picks the highlighted item in the main navigation.
 */
export const routes = [
  { name: 'school', path: '/school', section: 'school' },
  { name: 'gladiators', path: '/school/gladiators', section: 'school' },
  { name: 'gladiator', path: '/school/gladiators/:id', section: 'school' },
  { name: 'trader', path: '/school/trader', section: 'school' },
  { name: 'arena', path: '/arena', section: 'arena' },
];

export function sectionOf(routeName) {
  return routes.find((route) => route.name === routeName)?.section ?? null;
}
