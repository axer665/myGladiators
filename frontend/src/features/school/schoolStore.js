import { createResourceStore, loadResource } from '../../core/state/resource.js';

/** The current user's school: balance, buildings, barracks occupancy. */
export const createSchoolStore = createResourceStore;

export function loadSchool(store, http, options) {
  return loadResource(store, () => http.get('/api/school'), options);
}
