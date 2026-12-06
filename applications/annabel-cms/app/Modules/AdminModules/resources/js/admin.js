export const adminScreens = {
  'admin.settings.modules': () => import('./screens/ModuleListScreen.vue'),
  'admin.settings.system-updates': () => import('./screens/SystemUpdateScreen.vue'),
  'admin.settings.licenses': () => import('./screens/LicenseScreen.vue'),
};
