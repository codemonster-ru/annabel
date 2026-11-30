import { defineAsyncComponent } from 'vue';
import AdminScreenLoading from './screens/AdminScreenLoading.vue';
import AdminScreenLoadError from './screens/AdminScreenLoadError.vue';

import * as admin from './admin.js';
import * as modules from '../../../AdminModules/resources/js/admin.js';
import * as pages from '../../../AdminPages/resources/js/admin.js';
import * as settings from '../../../AdminSettings/resources/js/admin.js';
import * as users from '../../../AdminUsers/resources/js/admin.js';

const featureModules = { admin, modules, pages, settings, users };

const screens = {};

for (const [path, featureModule] of Object.entries(featureModules)) {
  for (const [id, loader] of Object.entries(featureModule.adminScreens || {})) {
    if (screens[id]) {
      throw new Error('Admin screen is registered more than once: ' + id + ' (' + path + ')');
    }

    if (typeof loader !== 'function') {
      throw new Error('Admin screen loader must be a function: ' + id + ' (' + path + ')');
    }

    screens[id] = defineAsyncComponent({
      loader,
      loadingComponent: AdminScreenLoading,
      errorComponent: AdminScreenLoadError,
      delay: 150,
      timeout: 15000,
      onError: (_error, _retry, fail) => fail(),
    });
  }
}

export function resolveAdminScreen(id) {
  return screens[id] || null;
}
