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
  { name: 'doctor', path: '/school/doctor', section: 'school' },
  { name: 'massage', path: '/school/massage-room', section: 'school' },
  { name: 'forge', path: '/school/forge', section: 'school' },
  { name: 'arena', path: '/arena', section: 'arena' },
  { name: 'tournaments', path: '/arena/tournaments', section: 'arena' },
  { name: 'arenaRequest', path: '/arena/requests/:id', section: 'arena' },
  { name: 'battle', path: '/arena/battles/:id', section: 'arena' },
];

export function sectionOf(routeName) {
  return routes.find((route) => route.name === routeName)?.section ?? null;
}
