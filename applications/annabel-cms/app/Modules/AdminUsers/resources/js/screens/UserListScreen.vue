<script setup>
import { shallowRef } from 'vue';
import { t } from '../../../../../resources/js/i18n.js';
import { useUnsavedChanges } from '../../../../Admin/resources/js/support/useUnsavedChanges.js';
import { focusFormError } from '../../../../Admin/resources/js/support/errors.js';
import { requestAdmin, applyAdminPagination, useLatestAdminRead } from '../../../../Admin/resources/js/support/adminApi.js';
import { computed, onMounted, ref, watch } from 'vue';
import { CmAlert } from '@codemonster-ru/ui-vue';
import { CmButton } from '@codemonster-ru/ui-vue';
import { CmCard } from '@codemonster-ru/ui-vue';
import { CmCheckbox } from '@codemonster-ru/ui-vue';
import AppConfirmDialog from '../../../../Admin/resources/js/components/AppConfirmDialog.vue';
import AppDataTable from '../../../../../resources/js/components/AppDataTable.vue';
import AppDataTableColumnChooser from '../../../../Admin/resources/js/components/AppDataTableColumnChooser.vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';
import AppDropdown from '../../../../Admin/resources/js/components/AppDropdown.vue';
import CmField from '../../../../../resources/js/components/AppField.vue';
import AppFormLayout from '../../../../Admin/resources/js/components/AppFormLayout.vue';
import AppIconButton from '../../../../Admin/resources/js/components/AppIconButton.vue';
import { CmInput } from '@codemonster-ru/ui-vue';
import AppMenuItem from '../../../../Admin/resources/js/components/AppMenuItem.vue';
import { CmTabs } from '@codemonster-ru/ui-vue';
import { bars, pencil, trash } from '@codemonster-ru/ui-icons';
import {
  formatDateTime,
  localDateTimeValueToIso,
  toLocalDateTimeValue,
} from '../../../../Admin/resources/js/support/dateTime';

const props = defineProps({ user: { type: Object, default: null } });

const columns = [
  { key: 'actions', header: t('ui.actions'), width: '1%', align: 'center', verticalAlign: 'middle' },
  { key: 'id', header: 'ID', width: '1%', align: 'center', verticalAlign: 'middle' },
  { key: 'username', header: t('ui.username'), verticalAlign: 'middle' },
  { key: 'email', header: t('ui.email'), verticalAlign: 'middle' },
  { key: 'is_active', header: t('ui.active'), verticalAlign: 'middle' },
  { key: 'created_at', header: t('ui.created'), verticalAlign: 'middle' },
  { key: 'updated_at', header: t('ui.updated'), verticalAlign: 'middle' },
];
const roleColumns = [
  { key: 'selected', header: '', width: '1%', align: 'center', verticalAlign: 'middle' },
  { key: 'id', header: 'ID', width: '1%', align: 'center', verticalAlign: 'middle' },
  { key: 'name', header: t('ui.role'), width: '25%', verticalAlign: 'middle' },
  { key: 'period', header: t('ui.active_period'), verticalAlign: 'top' },
];
const userFormTabs = [
  { value: 'general', label: t('ui.general') },
  { value: 'roles', label: t('ui.roles') },
];
const emptyUser = () => ({ id: null, username: '', email: '', is_active: true, active_from: '', active_until: '' });
const roleFromPayload = (value) => ({
  ...value,
  selected: Boolean(value?.selected),
  stored_selected: Boolean(value?.selected),
  stored_active_from: value?.active_from,
  stored_active_until: value?.active_until,
  active_from: toLocalDateTimeValue(value?.active_from),
  active_until: toLocalDateTimeValue(value?.active_until),
});

const currentPath = typeof window !== 'undefined' ? window.location.pathname : '/admin/users';
const formMode = computed(() => currentPath === '/admin/users/create' || /^\/admin\/users\/\d+\/edit$/.test(currentPath));
const editId = computed(() => currentPath.match(/^\/admin\/users\/(\d+)\/edit$/)?.[1] || null);
const editing = computed(() => editId.value !== null);
const rows = ref([]);
const user = ref(emptyUser());
const roles = ref([]);
const actions = ref({});
const temporaryPassword = ref('');
const temporaryConfirmation = ref('');
const credentialAction = ref('');
const visibleColumns = ref(columns.map((column) => column.key));
const page = ref(1);
const pageSize = ref(10);
const totalRows = ref(0);
const csrfToken = ref('');
const loading = ref(true);
const saving = ref(false);
const deleting = ref(false);
const deleteCandidate = ref(null);
const preferencesSaving = ref(false);
const error = ref('');
const mutationStatus = ref(0); const conflict = ref(false);
const success = ref('');
const errors = ref({});
const activeTab = ref('general');
const activeFromMax = computed(() => shiftLocalDateTime(user.value.active_until, -1));
const activeUntilMin = computed(() => shiftLocalDateTime(user.value.active_from, 1));
const can = (permission) => props.user?.permissions?.includes(permission);
const canSave = computed(() => !editing.value || (Boolean(user.value.id)
  && (actions.value.edit_identity || actions.value.edit_status || roles.value.some((role) => !role.locked))));
const canChangeSystemMembership = computed(() => actions.value.superadministrator
  || (!user.value.temporary_password && user.value.is_active && !user.value.active_from && !user.value.active_until));
const canEdit = computed(() => can('users.update') || can('users.roles.manage'));

function firstError(field) {
  const messages = errors.value[field];
  return Array.isArray(messages) && messages.length > 0 ? messages[0] : '';
}

function shiftLocalDateTime(value, minutes) {
  if (!value) return undefined;

  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return undefined;

  date.setMinutes(date.getMinutes() + minutes);

  return toLocalDateTimeValue(date);
}

function userFromPayload(value) {
  return {
    ...emptyUser(),
    ...value,
    stored_active_from: value?.active_from,
    stored_active_until: value?.active_until,
    active_from: toLocalDateTimeValue(value?.active_from),
    active_until: toLocalDateTimeValue(value?.active_until),
  };
}

function membershipStartMax(role) {
  return shiftLocalDateTime(role.active_until, -1);
}

function membershipEndMin(role) {
  return shiftLocalDateTime(role.active_from, 1);
}

const draft = useUnsavedChanges(() => [user.value, roles.value], () => formMode.value, () => t('ui.discard_unsaved_changes'));

const beginListRead = useLatestAdminRead();
const listFailed = ref(false);

async function loadUsers() {
  const read = beginListRead();
  listFailed.value = false;
  loading.value = true;
  error.value = '';
  const query = new URLSearchParams({ page: String(page.value), per_page: String(pageSize.value) });

  try {
    const response = await read.request(`/admin/users/data?${query}`);
    if (!read.current()) return;
    const payload = response.payload;
    if (!response.ok) throw new Error(payload.message || t('error.unable_to_load_users'));
    applyAdminPagination(payload, page, pageSize);
    rows.value = Array.isArray(payload.data) ? payload.data : [];
    totalRows.value = Number.isFinite(payload.total) ? payload.total : 0;
    csrfToken.value = payload.csrf_token || '';
    if (Array.isArray(payload.visible_columns) && payload.visible_columns.includes('actions')) visibleColumns.value = payload.visible_columns;
  } catch (exception) {
    if (!read.current()) return;
    listFailed.value = true;
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_users');
  } finally {
    if (read.current()) loading.value = false;
  }
}

async function loadUser() {
  loading.value = true;
  error.value = '';
  try {
    const response = await requestAdmin(`/admin/users/data/${editId.value}`);
    const payload = response.payload;
    if (!response.ok) throw new Error(payload.message || t('error.unable_to_load_user'));
    user.value = userFromPayload(payload.user || {});
    actions.value = payload.actions || {};
    roles.value = Array.isArray(payload.roles) ? payload.roles.map(roleFromPayload) : [];
    csrfToken.value = payload.csrf_token || '';
    draft.markSaved();
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_user');
  } finally {
    loading.value = false;
  }
}

async function loadRoleOptions() {
  loading.value = true;
  error.value = '';
  try {
    const response = await requestAdmin('/admin/users/role-options');
    const payload = response.payload;
    if (!response.ok) throw new Error(payload.message || t('error.unable_to_load_roles'));
    roles.value = Array.isArray(payload.roles) ? payload.roles.map(roleFromPayload) : [];
    csrfToken.value = payload.csrf_token || '';
    draft.markSaved();
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_roles');
  } finally {
    loading.value = false;
  }
}

async function saveColumnPreferences(next) {
  const previous = visibleColumns.value;
  visibleColumns.value = columns.map((column) => column.key).filter((key) => next.includes(key));
  preferencesSaving.value = true;
  const body = new FormData();
  body.append('_token', csrfToken.value);
  body.append('visible_columns', JSON.stringify(visibleColumns.value));
  try {
    const response = await requestAdmin('/admin/users/preferences', { method: 'POST', body });
    const payload = response.payload;
    if (!response.ok) throw new Error(payload.message || t('error.unable_to_save_column_preferences'));
  } catch (exception) {
    visibleColumns.value = previous;
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_save_column_preferences');
  } finally {
    preferencesSaving.value = false;
  }
}

function editUser(value) {
  window.location.assign(`/admin/users/${value.id}/edit`);
}

function newUser() {
  window.location.assign('/admin/users/create');
}

function backToUsers() {
  window.location.assign('/admin/users');
}

async function saveUser() {
  if (loading.value || saving.value || !canSave.value) return;
  saving.value = true;
  mutationStatus.value = 0; conflict.value = false;
  error.value = '';
  success.value = '';
  errors.value = {};
  const body = new FormData();
  body.append('_token', csrfToken.value);
  body.append('username', user.value.username);
  body.append('email', user.value.email);
  body.append('access_revision', user.value.access_revision || 0);
  body.append('is_active', user.value.is_active ? '1' : '0');
  body.append('active_from', localDateTimeValueToIso(user.value.active_from, user.value.stored_active_from) ?? user.value.active_from);
  body.append('active_until', localDateTimeValueToIso(user.value.active_until, user.value.stored_active_until) ?? user.value.active_until);
  const hasMembershipChanges = roles.value.some((role) => !role.locked && (
    role.selected !== role.stored_selected || (role.selected && (
      role.active_from !== toLocalDateTimeValue(role.stored_active_from)
      || role.active_until !== toLocalDateTimeValue(role.stored_active_until)
    ))
  ));
  if (editing.value && hasMembershipChanges) {
    body.append('roles', JSON.stringify(roles.value.filter((role) => role.selected).map((role) => ({
      id: role.id,
      active_from: localDateTimeValueToIso(role.active_from, role.stored_active_from) ?? role.active_from,
      active_until: localDateTimeValueToIso(role.active_until, role.stored_active_until) ?? role.active_until,
    }))));
  }
  const endpoint = editing.value ? `/admin/users/data/${user.value.id}` : '/admin/users/data';

  try {
    const response = await requestAdmin(endpoint, { method: 'POST', body });
    const payload = response.payload;
    if (!response.ok) {
      mutationStatus.value = response.status;
      conflict.value = response.code === 'revision_conflict';
      if (response.status === 422) {
        errors.value = payload.errors || {};
        activeTab.value = Object.keys(errors.value).some((field) => field === 'roles' || field.startsWith('roles.')) ? 'roles' : 'general';
        void focusFormError(document.getElementById('users-user-form'));
      }
      throw new Error(payload.message || t('error.unable_to_save_user'));
    }
    user.value = userFromPayload(payload.user || {});
    actions.value = payload.actions || {};
    roles.value = Array.isArray(payload.roles) ? payload.roles.map(roleFromPayload) : roles.value;
    draft.markSaved();
    success.value = payload.message || t('ui.user_saved_successfully');
    if (!editing.value) {
      window.location.assign(actions.value.temporary_password ? `/admin/users/${user.value.id}/edit` : '/admin/users');
    }
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_save_user');
  } finally {
    saving.value = false;
  }
}

async function deleteUser(value) {
  if (!value?.id || deleting.value) return;
  deleting.value = true;
  const body = new FormData();
  body.append('_token', csrfToken.value);
  body.append('access_revision', value.access_revision);
  try {
    const response = await requestAdmin(`/admin/users/data/${value.id}/delete`, { method: 'POST', body });
    const payload = response.payload;
    if (!response.ok) {
      mutationStatus.value = response.status;
      conflict.value = response.code === 'revision_conflict';
      deleteCandidate.value = null;
      throw new Error(payload.message || t('error.unable_to_delete_user'));
    }
    window.location.assign('/admin/users');
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_delete_user');
  } finally {
    deleting.value = false;
  }
}

function closeCredentialAction() {
  credentialAction.value = '';
  temporaryPassword.value = '';
  temporaryConfirmation.value = '';
}

async function updateCredentials() {
  if (saving.value || !draft.allowDiscard()) return;
  saving.value = true;
  mutationStatus.value = 0; conflict.value = false;
  error.value = '';
  const action = credentialAction.value;
  const body = new FormData();
  body.append('_token', csrfToken.value);
  body.append('access_revision', user.value.access_revision);
  if (action === 'temporary-password') {
    body.append('password', temporaryPassword.value);
    body.append('password_confirmation', temporaryConfirmation.value);
  } else {
    body.append('grant', actions.value.superadministrator ? '0' : '1');
  }
  closeCredentialAction();

  try {
    const response = await requestAdmin(`/admin/users/data/${user.value.id}/${action}`, {
      method: 'POST', body,
    });
    const payload = response.payload;
    if (!response.ok) {
      mutationStatus.value = response.status;
      conflict.value = response.code === 'revision_conflict';
      throw new Error(payload.message || t('error.unable_to_update_access'));
    }
    await loadUser();
    success.value = payload.message;
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_update_access');
  } finally {
    saving.value = false;
  }
}

async function inviteUser() {
  if (saving.value || loading.value || !actions.value.invite) return;
  saving.value = true;
  error.value = '';
  success.value = '';
  conflict.value = false;
  mutationStatus.value = 0;
  const body = new FormData();
  body.set('access_revision', String(user.value.access_revision));
  try {
    const response = await requestAdmin(`/admin/users/data/${user.value.id}/invite`, { method: 'POST', body });
    if (!response.ok) {
      mutationStatus.value = response.status;
      conflict.value = response.code === 'revision_conflict';
      throw new Error(response.payload.message || t('error.unable_to_request_an_invitation'));
    }
    success.value = response.payload.message || t('ui.invitation_queued_for_delivery');
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : t('error.unable_to_request_an_invitation');
  } finally {
    saving.value = false;
  }
}

function reloadCurrentPage() {
  if (!draft.allowDiscard()) return;
  if (formMode.value) void loadUser();
  else void loadUsers();
  conflict.value = false;
}

watch([page, pageSize], loadUsers);
onMounted(() => (formMode.value ? (editId.value ? loadUser() : loadRoleOptions()) : loadUsers()));
const dialogTrigger = shallowRef(null);
</script>

<template>
  <div class="users-screen">
    <AppConfirmDialog
      :open="Boolean(credentialAction)"
      :title="credentialAction === 'temporary-password' ? t('ui.set_a_temporary_password') : t('ui.change_superadministrator_membership')"
      :description="credentialAction === 'temporary-password' ? t('ui.the_user_must_choose_a_new_password_before') : t('ui.this_changes_system_access_and_signs_the_user')"
      :disabled="credentialAction === 'temporary-password' && (!temporaryPassword || temporaryPassword !== temporaryConfirmation)"
      @update:open="!$event && closeCredentialAction()"
      @confirm="updateCredentials"
    >
      <template v-if="credentialAction === 'temporary-password'">
        <label for="temporary-password">{{ t('ui.temporary_password') }}</label>
        <AppInput id="temporary-password" v-model="temporaryPassword" type="password" autocomplete="new-password" />
        <label for="confirm-temporary-password">{{ t('ui.confirm_temporary_password') }}</label>
        <AppInput id="confirm-temporary-password" v-model="temporaryConfirmation" type="password" autocomplete="new-password" />
      </template>
    </AppConfirmDialog>
    <AppConfirmDialog
      :open="Boolean(deleteCandidate)" :return-focus="() => dialogTrigger"
      :title="t('ui.delete_user')"
      :description="deleteCandidate ? t('ui.the_user_username_will_be_deleted', { username: deleteCandidate.username }) : ''"
      :confirm-label="t('ui.delete')"
      confirm-variant="danger"
      :loading="deleting"
      :disabled="deleting"
      :close-on-confirm="false"
      @update:open="deleteCandidate = $event ? deleteCandidate : null"
      @confirm="deleteUser(deleteCandidate)"
    />
    <Teleport v-if="formMode" to="#admin-page-actions">
      <CmButton type="submit" form="users-user-form" :loading="saving" :disabled="loading || deleting || !canSave">{{ saving ? t('ui.saving') : t('ui.save_user') }}</CmButton>
      <CmButton v-if="actions.temporary_password" variant="secondary" :disabled="saving" @click="credentialAction = 'temporary-password'">{{ t('ui.set_temporary_password') }}</CmButton>
      <CmButton v-if="actions.invite" variant="secondary" :disabled="saving || loading" @click="inviteUser">{{ t('ui.send_invitation') }}</CmButton>
      <CmButton v-if="actions.manage_superadministrator" variant="secondary" :disabled="saving || !canChangeSystemMembership" @click="credentialAction = 'superadministrator'">
        {{ actions.superadministrator ? t('ui.revoke_superadministrator') : t('ui.grant_superadministrator') }}
      </CmButton>
      <CmButton variant="secondary" :disabled="saving || deleting" @click="backToUsers">{{ t('ui.back') }}</CmButton>
    </Teleport>
    <Teleport v-else-if="can('users.create')" to="#admin-page-actions">
      <CmButton variant="primary" :disabled="loading || saving" @click="newUser">{{ t('ui.new_user') }}</CmButton>
    </Teleport>

    <CmAlert v-if="error" tone="danger" :title="t('ui.users')">
      {{ error }}
      <a v-if="mutationStatus === 401" href="/admin/login">{{ t('ui.sign_in_again') }}</a>
      <CmButton v-if="conflict" variant="secondary" @click="reloadCurrentPage">{{ t('ui.reload_user') }}</CmButton>
    </CmAlert>
    <CmAlert v-if="success" tone="success" :title="t('ui.users')">
      {{ success }}
    </CmAlert>

    <div v-if="!formMode" class="users-screen__list">
      <AppDataTable
        :columns="columns"
        :visible-column-keys="visibleColumns"
        :rows="rows"
        row-key="id"
        striped
        column-dividers
        :loading="loading" :failed="listFailed"
        pagination
        :page="page"
        :page-size="pageSize"
        :total-rows="totalRows"
        :empty-text="t('ui.no_users_found')"
        @update:page="page = $event"
        @update:page-size="pageSize = $event"
      >
        <template #header-actions>
          <AppDataTableColumnChooser
            :columns="columns"
            :model-value="visibleColumns"
            :required-column-keys="['actions']"
            :disabled="preferencesSaving"
            @update:model-value="saveColumnPreferences"
          />
        </template>
        <template #cell-actions="{ row }">
          <AppDropdown :label="t('ui.actions')" v-if="canEdit || row.actions?.delete" placement="bottom-start">
            <template #trigger>
              <AppIconButton :icon="bars" variant="ghost" size="sm" :aria-label="t('ui.actions_for_username', { username: row.username })" :title="t('ui.actions_for_username', { username: row.username })" />
            </template>

              <AppMenuItem v-if="canEdit" :label="t('ui.edit')" :icon="pencil" @select="editUser(row)" />
              <AppMenuItem v-if="row.actions?.delete" :label="t('ui.delete')" :icon="trash" tone="danger" @select="dialogTrigger = $event; deleteCandidate = row" />

          </AppDropdown>
        </template>
        <template #cell-username="{ row }">
          <a v-if="canEdit" class="users-screen__user-link" :href="`/admin/users/${row.id}/edit`">{{ row.username }}</a>
          <span v-else>{{ row.username }}</span>
        </template>
        <template #cell-is_active="{ value }">
          <span :class="['users-screen__status', { 'users-screen__status--active': value }]">{{ value ? t('ui.yes') : t('ui.no') }}</span>
        </template>
        <template #cell-created_at="{ value }">{{ formatDateTime(value) }}</template>
        <template #cell-updated_at="{ value }">{{ formatDateTime(value) }}</template>
      </AppDataTable>
    </div>

    <form id="users-user-form" v-else class="users-screen__form" novalidate @submit.prevent="saveUser">
      <CmCard>
        <CmTabs id="user-form-tabs" v-model="activeTab" :items="userFormTabs" :scroll-controls="false">
          <template #panel="{ activeValue }">
            <AppFormLayout v-if="activeValue === 'general'" mode="responsive" label-width="minmax(14rem, 25%)">
          <CmField class="users-screen__active-field" :label="t('ui.active')">
            <template #default="{ controlId }"><CmCheckbox :id="controlId" v-model="user.is_active" :disabled="saving || (editing && (!actions.edit_status))" /></template>
          </CmField>
          <CmField class="users-screen__activity-field" :label="t('ui.active_from')" :error="firstError('active_from')">
            <template #default="{ controlId, describedBy, invalid }"><AppInput :id="controlId" v-model="user.active_from" type="datetime-local" :max="activeFromMax" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || (editing && (!actions.edit_status || actions.superadministrator))" /></template>
          </CmField>
          <CmField class="users-screen__activity-field" :label="t('ui.active_until')" :error="firstError('active_until')">
            <template #default="{ controlId, describedBy, invalid }"><AppInput :id="controlId" v-model="user.active_until" type="datetime-local" :min="activeUntilMin" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || (editing && (!actions.edit_status || actions.superadministrator))" /></template>
          </CmField>
          <CmField :label="t('ui.username')" :error="firstError('username')" required>
            <template #default="{ controlId, describedBy, invalid }"><CmInput :id="controlId" v-model="user.username" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || (editing && (!actions.edit_identity))" required /></template>
          </CmField>
          <CmField :label="t('ui.email')" :error="firstError('email')" required>
            <template #default="{ controlId, describedBy, invalid }"><CmInput :id="controlId" v-model="user.email" type="email" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || (editing && (!actions.edit_identity))" required /></template>
          </CmField>
          <p v-if="user.temporary_password">{{ t('ui.password_setup_pending') }}</p>
          <p v-if="editing">{{ user.email_verified ? t('ui.email_confirmed') : t('ui.email_unconfirmed') }}</p>
            </AppFormLayout>
            <div v-else-if="activeValue === 'roles'" class="users-screen__roles">
              <CmAlert v-if="firstError('roles')" tone="danger" :title="t('ui.roles')">{{ firstError('roles') }}</CmAlert>
              <AppDataTable :columns="roleColumns" :rows="roles" row-key="id" striped column-dividers :empty-text="t('ui.no_roles_available')">
                <template #cell-selected="{ row: role }">
                  <CmCheckbox v-model="role.selected" :aria-label="t('ui.select_role_name', { name: role.name })" :disabled="saving || role.locked" />
                </template>
                <template #cell-id="{ value }">
                  <span class="users-screen__role-id">{{ value }}</span>
                </template>
                <template #cell-name="{ row: role }">
                  <div class="users-screen__role-name">
                    <a class="users-screen__role-link" :href="`/admin/roles/${role.id}/edit`">{{ role.name }}</a>
                    <span v-if="!role.is_active" class="users-screen__role-inactive">{{ t('ui.inactive') }}</span>
                  </div>
                </template>
                <template #cell-period="{ row: role }">
                  <div class="users-screen__role-period">
                    <CmField :error="firstError(`roles.${role.id}.active_from`)">
                      <template #default="{ controlId, describedBy, invalid }">
                        <AppInput :id="controlId" v-model="role.active_from" type="datetime-local" :max="membershipStartMax(role)" :aria-label="t('ui.membership_starts_at')" size="sm" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || role.locked || !role.selected" />
                      </template>
                    </CmField>
                    <span class="users-screen__role-period-separator" aria-hidden="true">—</span>
                    <CmField :error="firstError(`roles.${role.id}.active_until`)">
                      <template #default="{ controlId, describedBy, invalid }">
                        <AppInput :id="controlId" v-model="role.active_until" type="datetime-local" :min="membershipEndMin(role)" :aria-label="t('ui.membership_ends_at')" size="sm" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || role.locked || !role.selected" />
                      </template>
                    </CmField>
                  </div>
                </template>
              </AppDataTable>
            </div>
          </template>
        </CmTabs>
      </CmCard>
    </form>
  </div>
</template>

<style scoped>
.users-screen { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--cm-space-6); }
.users-screen__status { color: var(--cm-color-text-muted); }
.users-screen__status--active { color: var(--cm-color-status-success-subtle-foreground); }
.users-screen__user-link { color: var(--cm-color-text-link); text-decoration: none; }
.users-screen__user-link:hover { text-decoration: underline; }
.users-screen__roles { display: grid; gap: var(--cm-space-6); width: 100%; }
.users-screen__role-id { color: var(--cm-color-text-muted); font-variant-numeric: tabular-nums; }
.users-screen__role-name { display: grid; gap: 0.125rem; }
.users-screen__role-link { color: var(--cm-color-text-link); text-decoration: none; }
.users-screen__role-link:hover { text-decoration: underline; }
.users-screen__role-inactive { color: var(--cm-color-text-muted); font-size: 0.875rem; }
.users-screen__role-period { display: grid; gap: var(--cm-space-6); }
.users-screen__role-period :deep(.cm-field) { width: 100%; }
.users-screen__role-period-separator { display: none; color: var(--cm-color-text-muted); }

@media (min-width: 768px) {
  .users-screen__active-field :deep(.cm-field__label) { align-self: center; padding-block-start: 0; }
}

@media (min-width: 1200px) {
  .users-screen__role-period { grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr); align-items: center; }
  .users-screen__role-period-separator { display: block; }
}
</style>
