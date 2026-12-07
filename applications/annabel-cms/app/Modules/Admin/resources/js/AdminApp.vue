<script setup>
import { computed } from 'vue';
import { locale, translateLabel } from '../../../../resources/js/i18n.js';
import { CmThemeProvider } from '@codemonster-ru/ui-vue';
import LoginScreen from './screens/LoginScreen.vue';
import ForgotPasswordScreen from './screens/ForgotPasswordScreen.vue';
import ResetPasswordScreen from './screens/ResetPasswordScreen.vue';
import AdminShellScreen from './screens/AdminShellScreen.vue';
import AccountEmailScreen from './screens/AccountEmailScreen.vue';
import { resolveAdminScreen } from './adminFeatures';

const props = defineProps({
  boot: {
    type: Object,
    default: () => ({}),
  },
});

const authenticated = computed(() => Boolean(props.boot.authenticated));
const screen = computed(() => props.boot.screen || 'login');
const csrfToken = computed(() => props.boot.csrfToken || '');
const user = computed(() => props.boot.user || null);
const builtInNavigation = new Set([
  'dashboard', 'admin.users', 'admin.users.list', 'admin.users.roles', 'admin.pages', 'admin.media', 'admin.publication-categories',
  'appearance', 'admin.appearance.themes', 'settings', 'admin.settings.general', 'admin.settings.modules', 'admin.settings.system-updates',
  'admin.settings.licenses',
]);

function localizeNavigation(items) {
  return items.map((item) => ({
    ...item,
    label: item.value === 'admin.settings.licenses' && locale === 'ru'
      ? 'Лицензии' : (builtInNavigation.has(item.value) ? translateLabel(item.label) : item.label),
    children: item.children ? localizeNavigation(item.children) : undefined,
  }));
}

const navigation = computed(() => localizeNavigation(props.boot.navigation || []));
const navigationValue = computed(() => props.boot.navigationValue || '');
const pageTitle = computed(() => screen.value === 'admin.settings.licenses' && locale === 'ru'
  ? 'Лицензии' : props.boot.pageTitle || '');
const resetToken = computed(() => props.boot.resetToken || '');
const screenComponent = computed(() => resolveAdminScreen(screen.value));
const screenError = computed(() => (
  authenticated.value && !screenComponent.value
    ? screen.value
    : ''
));
</script>

<template>
  <CmThemeProvider storage-key="annabel-admin-theme">
    <LoginScreen
      v-if="!authenticated && screen === 'login'"
      :csrf-token="csrfToken"
      :email-reset-available="Boolean(boot.emailResetAvailable)"
    />
    <ForgotPasswordScreen
      v-else-if="!authenticated && screen === 'forgot-password'"
      :csrf-token="csrfToken"
      :email-reset-available="Boolean(boot.emailResetAvailable)"
    />
    <ResetPasswordScreen
      v-else-if="!authenticated && ['reset-password', 'change-password'].includes(screen)"
      :csrf-token="csrfToken"
      :reset-token="resetToken"
      :changing-password="screen === 'change-password'"
    />
    <AccountEmailScreen
      v-else-if="!authenticated && ['invitation', 'verify-email'].includes(screen)"
      :token="resetToken"
      :invitation="screen === 'invitation'"
    />
    <AdminShellScreen
      v-else
      :csrf-token="csrfToken"
      :navigation="navigation"
      :navigation-value="navigationValue"
      :page-title="pageTitle"
      :screen-component="screenComponent"
      :screen-error="screenError"
      :user="user"
      :email-verification-available="Boolean(boot.emailVerificationAvailable)"
    />
  </CmThemeProvider>
</template>
