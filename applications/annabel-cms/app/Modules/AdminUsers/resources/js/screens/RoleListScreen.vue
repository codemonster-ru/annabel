<script setup>
import { shallowRef } from 'vue';
import { t, translateLabel } from '../../../../../resources/js/i18n.js';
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
import AppGroupBox from '../../../../Admin/resources/js/components/AppGroupBox.vue';
import AppIconButton from '../../../../Admin/resources/js/components/AppIconButton.vue';
import { CmInput } from '@codemonster-ru/ui-vue';
import AppMenuItem from '../../../../Admin/resources/js/components/AppMenuItem.vue';
import { CmTabs } from '@codemonster-ru/ui-vue';
import { CmTextarea } from '@codemonster-ru/ui-vue';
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
  { key: 'name', header: t('ui.name'), verticalAlign: 'middle' },
  { key: 'code', header: t('ui.code'), verticalAlign: 'middle' },
  { key: 'is_active', header: t('ui.active'), verticalAlign: 'middle' },
  { key: 'sort_order', header: t('ui.sort_order'), verticalAlign: 'middle' },
  { key: 'created_at', header: t('ui.created'), verticalAlign: 'middle' },
  { key: 'updated_at', header: t('ui.updated'), verticalAlign: 'middle' },
];
const roleFormTabs = [{ value: 'general', label: t('ui.general') }, { value: 'permissions', label: t('ui.permissions') }];
const emptyRole = () => ({ id: null, name: '', code: '', description: '', is_active: true, active_from: '', active_until: '', sort_order: 1 });
const currentPath = typeof window !== 'undefined' ? window.location.pathname : '/admin/roles';
const formMode = computed(() => currentPath === '/admin/roles/create' || /^\/admin\/roles\/\d+\/edit$/.test(currentPath));
const editId = computed(() => currentPath.match(/^\/admin\/roles\/(\d+)\/edit$/)?.[1] || null);
const editing = computed(() => editId.value !== null);
const rows = ref([]); const role = ref(emptyRole()); const permissions = ref([]); const visibleColumns = ref(columns.map((column) => column.key));
const page = ref(1); const pageSize = ref(10); const totalRows = ref(0); const csrfToken = ref('');
const loading = ref(true); const saving = ref(false); const deleting = ref(false); const preferencesSaving = ref(false);
const deleteCandidate = ref(null);
const error = ref('');
const mutationStatus = ref(0); const conflict = ref(false); const success = ref(''); const errors = ref({});
const activeTab = ref('general');
const activeFromMax = computed(() => shiftLocalDateTime(role.value.active_until, -1));
const activeUntilMin = computed(() => shiftLocalDateTime(role.value.active_from, 1));
const can = (permission) => props.user?.permissions?.includes(permission);
const canSave = computed(() => !editing.value || (Boolean(role.value.id) && !role.value.system
  && (role.value.edit_metadata || role.value.edit_permissions)));
const canEdit = computed(() => can('roles.update') || can('roles.permissions.manage'));
const permissionGroups = computed(() => {
  const groups = new Map();
  permissions.value.forEach((permission) => {
    const category = permission.category || t('ui.other');
    if (!groups.has(category)) groups.set(category, []);
    groups.get(category).push(permission);
  });
  return Array.from(groups, ([category, items]) => ({ category, items }));
});

function firstError(field) { const messages = errors.value[field]; return Array.isArray(messages) && messages.length ? messages[0] : ''; }
function shiftLocalDateTime(value, minutes) {
  if (!value) return undefined;

  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return undefined;

  date.setMinutes(date.getMinutes() + minutes);

  return toLocalDateTimeValue(date);
}
function roleFromPayload(value) {
  return {
    ...emptyRole(),
    ...value,
    stored_active_from: value?.active_from,
    stored_active_until: value?.active_until,
    active_from: toLocalDateTimeValue(value?.active_from),
    active_until: toLocalDateTimeValue(value?.active_until),
  };
}
const draft = useUnsavedChanges(() => [role.value, permissions.value], () => formMode.value, () => t('ui.discard_unsaved_changes'));

const beginListRead = useLatestAdminRead();
const listFailed = ref(false);

async function loadRoles() {
  const read = beginListRead();
  listFailed.value = false;
  loading.value = true; error.value = '';
  try {
    const query = new URLSearchParams({ page: String(page.value), per_page: String(pageSize.value) });
    const response = await read.request(`/admin/roles/data?${query}`);
    if (!read.current()) return;
    const payload = response.payload;
    if (!response.ok) throw new Error(payload.message || t('error.unable_to_load_roles'));
    applyAdminPagination(payload, page, pageSize);
    rows.value = Array.isArray(payload.data) ? payload.data : []; totalRows.value = Number(payload.total) || 0; csrfToken.value = payload.csrf_token || '';
    if (Array.isArray(payload.visible_columns) && payload.visible_columns.includes('actions')) visibleColumns.value = payload.visible_columns;
  } catch (exception) {
    if (!read.current()) return;
    listFailed.value = true;
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_roles'); } finally { if (read.current()) loading.value = false; }
}
async function loadRole() {
  loading.value = true; error.value = '';
  try {
    const response = await requestAdmin(`/admin/roles/data/${editId.value}`);
    const payload = response.payload; if (!response.ok) throw new Error(payload.message || t('error.unable_to_load_role'));
    role.value = roleFromPayload(payload.role || {}); permissions.value = Array.isArray(payload.permissions) ? payload.permissions : []; csrfToken.value = payload.csrf_token || '';
    draft.markSaved();
  } catch (exception) { error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_role'); } finally { loading.value = false; }
}
async function loadPermissionOptions() {
  loading.value = true; error.value = '';
  try {
    const response = await requestAdmin('/admin/roles/permission-options');
    const payload = response.payload; if (!response.ok) throw new Error(payload.message || t('error.unable_to_load_permissions'));
    permissions.value = Array.isArray(payload.permissions) ? payload.permissions : []; csrfToken.value = payload.csrf_token || '';
    draft.markSaved();
  } catch (exception) { error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_permissions'); } finally { loading.value = false; }
}
async function saveColumnPreferences(next) {
  const previous = visibleColumns.value; visibleColumns.value = columns.map((column) => column.key).filter((key) => next.includes(key)); preferencesSaving.value = true;
  const body = new FormData(); body.append('_token', csrfToken.value); body.append('visible_columns', JSON.stringify(visibleColumns.value));
  try { const response = await requestAdmin('/admin/roles/preferences', { method: 'POST', body }); if (!response.ok) throw new Error(t('error.unable_to_save_column_preferences')); }
  catch (exception) { visibleColumns.value = previous; error.value = exception instanceof Error ? exception.message : t('error.unable_to_save_column_preferences'); } finally { preferencesSaving.value = false; }
}
function editRole(value) { window.location.assign(`/admin/roles/${value.id}/edit`); }
function newRole() { window.location.assign('/admin/roles/create'); }
function backToRoles() { window.location.assign('/admin/roles'); }
async function saveRole() {
  if (loading.value || saving.value || !canSave.value) return; saving.value = true; mutationStatus.value = 0; conflict.value = false; error.value = ''; success.value = ''; errors.value = {};
  const body = new FormData(); body.append('_token', csrfToken.value); body.append('name', role.value.name); body.append('code', role.value.code); body.append('description', role.value.description || ''); body.append('is_active', role.value.is_active ? '1' : '0'); body.append('active_from', localDateTimeValueToIso(role.value.active_from, role.value.stored_active_from) ?? role.value.active_from); body.append('active_until', localDateTimeValueToIso(role.value.active_until, role.value.stored_active_until) ?? role.value.active_until); body.append('sort_order', String(role.value.sort_order ?? 1)); body.append('access_revision', role.value.access_revision || 0);
  if (editing.value && permissions.value.some((permission) => !permission.locked)) {
    body.append('permissions', JSON.stringify(permissions.value.filter((permission) => permission.selected).map((permission) => permission.code)));
  }
  const endpoint = editing.value ? `/admin/roles/data/${role.value.id}` : '/admin/roles/data';
  try {
    const response = await requestAdmin(endpoint, { method: 'POST', body }); const payload = response.payload;
    if (!response.ok) {
      mutationStatus.value = response.status;
      conflict.value = response.code === 'revision_conflict';
      if (response.status === 422) {
        errors.value = payload.errors || {};
        activeTab.value = errors.value.permissions ? 'permissions' : 'general';
        void focusFormError(document.getElementById('roles-role-form'));
      }
      throw new Error(payload.message || t('error.unable_to_save_role'));
    }
    role.value = roleFromPayload(payload.role || {}); permissions.value = Array.isArray(payload.permissions) ? payload.permissions : permissions.value; draft.markSaved(); success.value = payload.message || t('ui.role_saved_successfully'); if (!editing.value) window.location.assign('/admin/roles');
  } catch (exception) { error.value = exception instanceof Error ? exception.message : t('error.unable_to_save_role'); } finally { saving.value = false; }
}
async function deleteRole(value) {
  if (!value?.id || deleting.value) return; deleting.value = true;
  const body = new FormData(); body.append('_token', csrfToken.value); body.append('access_revision', value.access_revision);
  try { const response = await requestAdmin(`/admin/roles/data/${value.id}/delete`, { method: 'POST', body }); const payload = response.payload; if (!response.ok) { mutationStatus.value = response.status; conflict.value = response.code === 'revision_conflict'; deleteCandidate.value = null; throw new Error(payload.message || t('error.unable_to_delete_role')); } window.location.assign('/admin/roles'); }
  catch (exception) { error.value = exception instanceof Error ? exception.message : t('error.unable_to_delete_role'); } finally { deleting.value = false; }
}
function reloadCurrentPage() {
  if (!draft.allowDiscard()) return;
  if (formMode.value) void loadRole();
  else void loadRoles();
  conflict.value = false;
}

watch([page, pageSize], loadRoles); onMounted(() => (formMode.value ? (editId.value ? loadRole() : loadPermissionOptions()) : loadRoles()));
const dialogTrigger = shallowRef(null);
</script>

<template>
  <div class="roles-screen">
    <AppConfirmDialog :open="Boolean(deleteCandidate)" :return-focus="() => dialogTrigger" :title="t('ui.delete_role')" :description="deleteCandidate ? t('ui.the_role_name_will_be_deleted', { name: deleteCandidate.name }) : ''" :confirm-label="t('ui.delete')" confirm-variant="danger" :loading="deleting" :disabled="deleting" :close-on-confirm="false" @update:open="deleteCandidate = $event ? deleteCandidate : null" @confirm="deleteRole(deleteCandidate)" />
    <Teleport v-if="formMode" to="#admin-page-actions"><CmButton type="submit" form="roles-role-form" :loading="saving" :disabled="loading || deleting || !canSave">{{ saving ? t('ui.saving') : t('ui.save_role') }}</CmButton><CmButton variant="secondary" :disabled="saving || deleting" @click="backToRoles">{{ t('ui.back') }}</CmButton></Teleport>
    <Teleport v-else-if="can('roles.create')" to="#admin-page-actions"><CmButton variant="primary" :disabled="loading || saving" @click="newRole">{{ t('ui.new_role') }}</CmButton></Teleport>
    <CmAlert v-if="error" tone="danger" :title="t('ui.roles')">
      {{ error }}
      <a v-if="mutationStatus === 401" href="/admin/login">{{ t('ui.sign_in_again') }}</a>
      <CmButton v-if="conflict" variant="secondary" @click="reloadCurrentPage">{{ t('ui.reload_role') }}</CmButton>
    </CmAlert><CmAlert v-if="success" tone="success" :title="t('ui.roles')">{{ success }}</CmAlert>
    <div v-if="!formMode" class="roles-screen__list">
      <AppDataTable :columns="columns" :visible-column-keys="visibleColumns" :rows="rows" row-key="id" striped column-dividers :loading="loading" :failed="listFailed" pagination :page="page" :page-size="pageSize" :total-rows="totalRows" :empty-text="t('ui.no_roles_found')" @update:page="page = $event" @update:page-size="pageSize = $event">
        <template #header-actions><AppDataTableColumnChooser :columns="columns" :model-value="visibleColumns" :required-column-keys="['actions']" :disabled="preferencesSaving" @update:model-value="saveColumnPreferences" /></template>
        <template #cell-actions="{ row }"><AppDropdown :label="t('ui.actions')" v-if="canEdit || (!row.system && can('roles.delete'))" placement="bottom-start"><template #trigger><AppIconButton :icon="bars" variant="ghost" size="sm" :aria-label="t('ui.actions')" :title="t('ui.actions')" :disabled="deleting" /></template><AppMenuItem v-if="canEdit" :label="t('ui.edit')" :icon="pencil" @select="editRole(row)" /><AppMenuItem v-if="!row.system && can('roles.delete')" :label="t('ui.delete')" :icon="trash" tone="danger" @select="dialogTrigger = $event; deleteCandidate = row" /></AppDropdown></template>
        <template #cell-name="{ value, row }"><a v-if="canEdit" class="roles-screen__role-link" :href="`/admin/roles/${row.id}/edit`">{{ value }}</a><span v-else>{{ value }}</span></template>
        <template #cell-code="{ value }">{{ value }}</template>
        <template #cell-is_active="{ value }"><span :class="['roles-screen__status', { 'roles-screen__status--active': value }]">{{ value ? t('ui.yes') : t('ui.no') }}</span></template>
        <template #cell-sort_order="{ value }">{{ value }}</template>
        <template #cell-created_at="{ value }">{{ formatDateTime(value) }}</template><template #cell-updated_at="{ value }">{{ formatDateTime(value) }}</template>
      </AppDataTable>
    </div>
    <form id="roles-role-form" v-else class="roles-screen__form" novalidate @submit.prevent="saveRole"><CmCard><CmTabs v-model="activeTab" :items="roleFormTabs" :scroll-controls="false"><template #panel="{ activeValue }"><AppFormLayout v-if="activeValue === 'general'" mode="responsive" label-width="minmax(14rem, 25%)"><CmField class="roles-screen__active-field" :label="t('ui.active')"><template #default="{ controlId }"><CmCheckbox :id="controlId" v-model="role.is_active" :disabled="saving || role.system || (editing && !role.edit_activity)" /></template></CmField><CmField class="roles-screen__activity-field" :label="t('ui.active_from')" :error="firstError('active_from')"><template #default="{ controlId, describedBy, invalid }"><AppInput :id="controlId" v-model="role.active_from" type="datetime-local" :max="activeFromMax" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || role.system || (editing && !role.edit_activity)" /></template></CmField><CmField class="roles-screen__activity-field" :label="t('ui.active_until')" :error="firstError('active_until')"><template #default="{ controlId, describedBy, invalid }"><AppInput :id="controlId" v-model="role.active_until" type="datetime-local" :min="activeUntilMin" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || role.system || (editing && !role.edit_activity)" /></template></CmField><CmField :label="t('ui.name')" :error="firstError('name')" required><template #default="{ controlId, describedBy, invalid }"><CmInput :id="controlId" v-model="role.name" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || role.system || (editing && !role.edit_metadata)" required /></template></CmField><CmField :label="t('ui.code')" :error="firstError('code')" required><template #default="{ controlId, describedBy, invalid }"><CmInput :id="controlId" v-model="role.code" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || role.system || (editing && !role.edit_metadata)" required /></template></CmField><CmField :label="t('ui.description')" :error="firstError('description')"><template #default="{ controlId, describedBy, invalid }"><CmTextarea :id="controlId" v-model="role.description" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || role.system || (editing && !role.edit_metadata)" maxlength="255" /></template></CmField><CmField :label="t('ui.sort_order')" :error="firstError('sort_order')"><template #default="{ controlId, describedBy, invalid }"><AppInput :id="controlId" v-model="role.sort_order" type="number" min="0" max="1000000" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving || role.system || (editing && !role.edit_metadata)" /></template></CmField></AppFormLayout><div v-else-if="activeValue === 'permissions'" class="roles-screen__permissions"><CmAlert v-if="role.system" tone="info" :title="t('ui.system_administrator')">{{ t('ui.the_admin_role_always_has_every_permission') }}</CmAlert><p v-if="firstError('permissions')" class="roles-screen__permissions-error">{{ firstError('permissions') }}</p><div class="roles-screen__permission-grid"><AppGroupBox v-for="permissionGroup in permissionGroups" :key="permissionGroup.category" class="roles-screen__permission-group" :title="translateLabel(permissionGroup.category)"><div class="roles-screen__permission-list"><CmCheckbox v-for="permission in permissionGroup.items" :key="permission.code" v-model="permission.selected" :label="translateLabel(permission.name)" :disabled="saving || !editing || permission.locked" /></div></AppGroupBox></div></div></template></CmTabs></CmCard></form>
  </div>
</template>

<style scoped>
.roles-screen { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--cm-space-6); }
.roles-screen__role-link { color: var(--cm-color-text-link); text-decoration: none; }
.roles-screen__role-link:hover { text-decoration: underline; }
.roles-screen__permissions { display: grid; gap: var(--cm-space-6); width: 100%; }
.roles-screen__permission-grid { display: grid; gap: var(--cm-space-6); }
.roles-screen__permission-list { display: grid; grid-template-columns: minmax(0, 1fr); gap: 0.75rem var(--cm-space-6); }
.roles-screen__permission-list :deep(.cm-checkbox) { min-width: 0; }
.roles-screen__permissions-error { margin: 0; color: var(--cm-color-status-danger-subtle-foreground); }
.roles-screen__status { color: var(--cm-color-text-muted); }
.roles-screen__status--active { color: var(--cm-color-status-success-subtle-foreground); }
@media (min-width: 900px) { .roles-screen__permission-grid { display: block; columns: 2; column-gap: var(--cm-space-6); } .roles-screen__permission-group { width: 100%; margin-block-end: var(--cm-space-6); break-inside: avoid; } }
@media (min-width: 768px) { .roles-screen__active-field :deep(.cm-field__label) { align-self: center; padding-block-start: 0; } }
</style>
