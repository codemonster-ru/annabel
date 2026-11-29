<script setup>
import { computed, ref } from 'vue';
import { CmAvatar, CmIcon } from '@codemonster-ru/ui-vue';
import { CmButton } from '@codemonster-ru/ui-vue';
import { CmDivider } from '@codemonster-ru/ui-vue';
import AppConfirmDialog from '../components/AppConfirmDialog.vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';
import AppDropdown from '../components/AppDropdown.vue';
import AppIconButton from '../components/AppIconButton.vue';
import AppMenuItem from '../components/AppMenuItem.vue';
import AppMenu from '../components/AppMenu.vue';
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
const confirmationOpen = ref(false);
const confirmationPending = ref(false);
const confirmationError = ref('');
const confirmationPassword = ref('');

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
    const response = await fetch('/admin/confirm-password', {
      method: 'POST', headers: { Accept: 'application/json' }, body, credentials: 'same-origin',
    });
    const payload = await response.json();
    if (!response.ok) throw new Error(payload.message || 'Unable to confirm password.');
    closeConfirmation();
  } catch (exception) {
    confirmationError.value = exception instanceof Error ? exception.message : 'Unable to confirm password.';
  } finally {
    confirmationPending.value = false;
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
const pageHeading = computed(() => props.pageTitle || activeNavigationPath.value[activeNavigationPath.value.length - 1]?.label || 'Dashboard');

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
    const response = await fetch('/admin/logout', {
      method: 'POST',
      headers: { Accept: 'application/json' },
      body,
      credentials: 'same-origin',
    });
    const payload = await response.json();

    if (!response.ok) {
      error.value = payload.message || 'Unable to sign out.';
      return;
    }

    window.location.assign('/admin/login');
  } catch (e) {
    error.value = 'Unable to sign out. Please try again.';
  } finally {
    loading.value = false;
  }
}

</script>

<template>
  <AppConfirmDialog
    :open="confirmationOpen"
    title="Confirm your password"
    confirm-variant="primary"
    :loading="confirmationPending"
    :disabled="!confirmationPassword"
    :close-on-confirm="false"
    @update:open="!$event && closeConfirmation()"
    @confirm="confirmPassword"
  >
    <label for="admin-confirm-password">Current password</label>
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
        <a class="admin-layout__brand-content" href="/admin" aria-label="Admin dashboard">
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
            <span>View site</span>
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
        aria-label="Admin navigation"
      />
    </template>

    <template #mobile-brand>
      <a class="admin-layout__mobile-brand-content" href="/admin" aria-label="Admin dashboard">
        <img class="admin-layout__brand-logo" :src="brandLogoUrl" alt="" aria-hidden="true" />
        <span class="admin-layout__brand-title">Annabel</span>
      </a>
    </template>

    <template #header="{ toggleSidebarCollapsed }">
      <AppIconButton
        v-if="isDesktopViewport"
        class="admin-layout__sidebar-toggle"
        :icon="bars"
        :aria-label="sidebarCollapsed ? 'Развернуть боковую панель' : 'Свернуть боковую панель'"
        :title="sidebarCollapsed ? 'Развернуть боковую панель' : 'Свернуть боковую панель'"
        :aria-pressed="sidebarCollapsed"
        @click="toggleSidebarCollapsed"
      />
      <div class="admin-layout__actions">
        <AppThemeSwitch v-if="isDesktopViewport" variant="button" button-variant="ghost" />
        <CmDivider v-if="isDesktopViewport" orientation="vertical" />
        <AppDropdown placement="bottom-end">
          <template #trigger>
            <CmButton
              type="button"
              variant="ghost"
              size="sm"
              class="admin-layout__account-trigger"
              aria-label="Account menu"
              :title="user?.email || 'Current user'"
            >
              <CmAvatar :label="avatarLabel" shape="circle" aria-hidden="true" />
            </CmButton>
          </template>

          <div class="admin-user-menu">
            <span class="admin-user-menu__username">{{ user?.username || 'Current user' }}</span>
            <span class="admin-user-menu__email">{{ user?.email || '' }}</span>
          </div>
          <CmDivider v-if="!isDesktopViewport" />
          <div
            v-if="!isDesktopViewport"
            class="admin-user-menu__theme"
            @pointerdown.stop
            @click.stop
          >
            <span class="admin-user-menu__theme-label">Theme</span>
            <AppThemeSwitch variant="switch" />
          </div>
          <CmDivider />
          <AppMenu>
            <AppMenuItem label="Change password" @select="changePassword" />
            <AppMenuItem label="Confirm password" @select="confirmationOpen = true" />
            <AppMenuItem label="Logout" :icon="logOut" :disabled="loading" @select="logout" />
          </AppMenu>
        </AppDropdown>
      </div>
    </template>

    <div class="admin-layout__content">
      <AppPageHeader :title="pageHeading">
        <template #actions>
          <div id="admin-page-actions" class="admin-layout__page-actions"></div>
        </template>
        <template v-if="error" #description>
          <p class="field__error">{{ error }}</p>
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
