<script setup>
import { t, translateLabel } from '../../../../../resources/js/i18n.js';
import { requestAdmin } from '../support/adminApi.js';
import { computed, ref } from 'vue';
import { CmAvatar, CmButton, CmDivider, CmIcon, useCmTheme } from '@codemonster-ru/ui-vue';
import AppConfirmDialog from '../components/AppConfirmDialog.vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';
import AppDropdown from '../components/AppDropdown.vue';
import AppIconButton from '../components/AppIconButton.vue';
import AppMenuItem from '../components/AppMenuItem.vue';
import { bars, externalLink, logOut } from '@codemonster-ru/ui-icons';
import AppNavMenu from '../../../../../resources/js/components/AppNavMenu.vue';
import AppAdminLayout from '../components/AppAdminLayout.vue';
import AppPageHeader from '../components/AppPageHeader.vue';
import AppThemeSwitch from '../components/AppThemeSwitch.vue';
import brandLogoUrl from '../../images/codemonster-icon.svg';
import AuthFooter from '../components/AuthFooter.vue';
import MissingAdminScreen from './MissingAdminScreen.vue';
import { useMediaQuery } from '../support/useMediaQuery.js';

const props = defineProps({
  emailVerificationAvailable: Boolean,
  csrfToken: {
    type: String,
    required: true,
  },
  navigation: {
    type: Array,
    default: () => [],
  },
  navigationValue: {
    type: String,
    default: '',
  },
  pageTitle: {
    type: String,
    default: '',
  },
  screenComponent: {
    type: [Object, Function],
    default: null,
  },
  screenError: {
    type: String,
    default: '',
  },
  user: {
    type: Object,
    default: null,
  },
});

const error = ref('');
const notice = ref('');
const accountPending = ref(false);
const { theme, resolvedTheme, setTheme } = useCmTheme();
const confirmationOpen = ref(false);
const confirmationPending = ref(false);
const confirmationError = ref('');
const confirmationPassword = ref('');
const accountButton = ref(null);

function closeConfirmation() {
  confirmationPassword.value = '';
  confirmationError.value = '';
  confirmationOpen.value = false;
}

async function confirmPassword() {
  confirmationPending.value = true;
  confirmationError.value = '';
  const body = new FormData();
  body.append('_token', props.csrfToken);
  body.append('password', confirmationPassword.value);
  confirmationPassword.value = '';
  try {
    const response = await requestAdmin('/admin/confirm-password', {
      method: 'POST', body,
    });
    const payload = response.payload;
    if (!response.ok) throw new Error(payload.message || t('error.unable_to_confirm_password'));
    closeConfirmation();
    notice.value = payload.message || t('ui.password_confirmed');
  } catch (exception) {
    confirmationError.value = exception instanceof Error ? exception.message : t('error.unable_to_confirm_password');
  } finally {
    confirmationPending.value = false;
  }
}

async function accountAction(endpoint, locale) {
  if (accountPending.value) return;
  accountPending.value = true;
  error.value = '';
  notice.value = '';
  const body = new FormData();
  if (locale) body.set('locale', locale);
  try {
    const response = await requestAdmin(endpoint, { method: 'POST', body });
    if (!response.ok) {
      if (response.code === 'recent_confirmation_required') confirmationOpen.value = true;
      throw new Error(response.payload.message || t('error.unable_to_update_your_account'));
    }
    if (locale) window.location.reload();
    else notice.value = response.payload.message || t('ui.verification_email_queued_for_delivery');
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : t('error.unable_to_update_your_account');
  } finally {
    accountPending.value = false;
  }
}

function changePassword() {
  window.location.assign('/admin/password');
}
const loading = ref(false);
const sidebarStorageKey = 'annabel-admin-sidebar-collapsed';
const sidebarCollapsed = ref(readSidebarCollapsed());
const isDesktopViewport = useMediaQuery('(min-width: 1024px)');
const avatarLabel = computed(() => props.user?.email?.trim().slice(0, 2).toUpperCase() || '?');
const activeNavigationPath = computed(() => findNavigationPath(props.navigation, props.navigationValue));
const pageHeading = computed(() => translateLabel(props.pageTitle || activeNavigationPath.value.at(-1)?.label) || t('ui.dashboard'));

function readSidebarCollapsed() {
  try {
    return window.localStorage.getItem(sidebarStorageKey) === 'true';
  } catch {
    return false;
  }
}

function openSite() {
  window.open('/', '_blank', 'noopener,noreferrer');
}

function updateSidebarCollapsed(value) {
  sidebarCollapsed.value = value;

  try {
    window.localStorage.setItem(sidebarStorageKey, String(value));
  } catch {
    // The sidebar remains usable when browser storage is unavailable.
  }
}

function findNavigationPath(items, value, path = []) {
  for (const item of items) {
    const currentPath = [...path, item];

    if (item.value === value) {
      return currentPath;
    }

    const nestedPath = findNavigationPath(item.children || [], value, currentPath);

    if (nestedPath.length > 0) {
      return nestedPath;
    }
  }

  return [];
}

async function logout() {
  error.value = '';
  loading.value = true;

  const body = new FormData();
  body.append('_token', props.csrfToken);

  try {
    const response = await requestAdmin('/admin/logout', {
      method: 'POST', body,
    });
    const payload = response.payload;

    if (!response.ok) {
      error.value = payload.message || t('error.unable_to_sign_out');
      return;
    }

    window.location.assign('/admin/login');
  } catch (e) {
    error.value = t('error.unable_to_sign_out_please_try_again');
  } finally {
    loading.value = false;
  }
}

</script>

<template>
  <AppConfirmDialog
    :open="confirmationOpen"
    :return-focus="() => accountButton?.$el"
    :title="t('ui.confirm_your_password')"
    confirm-variant="primary"
    :loading="confirmationPending"
    :disabled="!confirmationPassword"
    :close-on-confirm="false"
    @update:open="!$event && closeConfirmation()"
    @confirm="confirmPassword"
  >
    <label for="admin-confirm-password">{{ t('ui.current_password') }}</label>
    <AppInput id="admin-confirm-password" v-model="confirmationPassword" type="password" autocomplete="current-password" />
    <p v-if="confirmationError" role="alert">{{ confirmationError }}</p>
  </AppConfirmDialog>
  <AppAdminLayout
    class="admin-layout"
    :sidebar-collapsed="sidebarCollapsed"
    fill-viewport
    @update:sidebar-collapsed="updateSidebarCollapsed"
  >
    <template #brand="{ isSidebarCompact }">
      <div
        class="admin-layout__brand-row"
        :class="{ 'admin-layout__brand-row--compact': isSidebarCompact }"
      >
        <a class="admin-layout__brand-content" href="/admin" :aria-label="`Annabel · ${t('ui.admin_dashboard')}`">
          <span class="admin-layout__brand-logo-column" aria-hidden="true">
            <img class="admin-layout__brand-logo" :src="brandLogoUrl" alt="" />
          </span>
          <span class="admin-layout__brand-title">Annabel</span>
        </a>
        <span
          class="admin-layout__brand-site-action"
          :aria-hidden="isSidebarCompact"
        >
          <CmButton
            variant="ghost"
            :tabindex="isSidebarCompact ? -1 : undefined"
            @click="openSite"
          >
            <CmIcon :icon="externalLink" aria-hidden="true" />
            <span>{{ t('ui.view_site') }}</span>
          </CmButton>
        </span>
      </div>
    </template>

    <template #aside="{ isSidebarCompact }">
      <AppNavMenu
        :items="navigation"
        :model-value="navigationValue"
        :compact="isSidebarCompact"
        expand-mode="multiple"
        variant="sidebar"
        :aria-label="t('ui.admin_navigation')"
      />
    </template>

    <template #mobile-brand>
      <a class="admin-layout__mobile-brand-content" href="/admin" :aria-label="`Annabel · ${t('ui.admin_dashboard')}`">
        <img class="admin-layout__brand-logo" :src="brandLogoUrl" alt="" aria-hidden="true" />
        <span class="admin-layout__brand-title">Annabel</span>
      </a>
    </template>

    <template #header="{ toggleSidebarCollapsed }">
      <AppIconButton
        v-if="isDesktopViewport"
        class="admin-layout__sidebar-toggle"
        :icon="bars"
        :aria-label="sidebarCollapsed ? t('ui.expand_sidebar') : t('ui.collapse_sidebar')"
        :title="sidebarCollapsed ? t('ui.expand_sidebar') : t('ui.collapse_sidebar')"
        :aria-pressed="sidebarCollapsed"
        @click="toggleSidebarCollapsed"
      />
      <div class="admin-layout__actions">
        <AppThemeSwitch v-if="isDesktopViewport" variant="button" button-variant="ghost" />
        <CmDivider v-if="isDesktopViewport" orientation="vertical" />
        <AppDropdown :label="t('ui.account_menu')" placement="bottom-end">
          <template #trigger>
            <CmButton
              ref="accountButton"
              type="button"
              variant="ghost"
              size="sm"
              class="admin-layout__account-trigger"
              :aria-label="`${avatarLabel} · ${t('ui.account_menu')}`"
              :title="user?.email || t('ui.current_user')"
            >
              <CmAvatar :label="avatarLabel" shape="circle" aria-hidden="true" />
            </CmButton>
          </template>

          <div class="admin-user-menu" role="presentation">
            <span class="admin-user-menu__username">{{ user?.username || t('ui.current_user') }}</span>
            <span class="admin-user-menu__email">{{ user?.email || '' }}</span>
          </div>
          <AppMenuItem
            v-if="!isDesktopViewport"
            :label="resolvedTheme === 'dark' ? t('ui.switch_to_light_theme') : t('ui.switch_to_dark_theme')"
            @select="setTheme(resolvedTheme === 'dark' ? 'light' : 'dark')"
          />
          <AppMenuItem v-if="theme !== 'system'" :label="t('ui.use_system_theme')" @select="setTheme('system')" />
          <AppMenuItem label="English" :disabled="accountPending" @select="accountAction('/admin/account/locale', 'en')" />
          <AppMenuItem label="Русский" :disabled="accountPending" @select="accountAction('/admin/account/locale', 'ru')" />
          <AppMenuItem v-if="emailVerificationAvailable" :label="t('ui.verify_my_email')" :disabled="accountPending" @select="accountAction('/admin/account/verify-email')" />
            <AppMenuItem :label="t('ui.change_password')" @select="changePassword" />
            <AppMenuItem :label="t('ui.confirm_password')" @select="confirmationOpen = true" />
            <AppMenuItem :label="t('ui.logout')" :icon="logOut" :disabled="loading" @select="logout" />

        </AppDropdown>
      </div>
    </template>

    <div class="admin-layout__content">
      <AppPageHeader :title="pageHeading">
        <template #actions>
          <div id="admin-page-actions" class="admin-layout__page-actions"></div>
        </template>
        <template v-if="error || notice" #description>
          <p v-if="error" class="field__error" role="alert">{{ error }}</p>
          <p v-else role="status">{{ notice }}</p>
        </template>
      </AppPageHeader>
      <component :is="screenComponent" v-if="screenComponent" :user="user" />
      <MissingAdminScreen v-else-if="screenError" :screen="screenError" />
    </div>

    <template #footer>
      <AuthFooter />
    </template>
  </AppAdminLayout>
</template>

<style scoped>
.admin-layout__account-trigger { min-inline-size: 0; padding: 0; }
</style>
