<script setup>
import { shallowRef } from 'vue';
import { t } from '../../../../../resources/js/i18n.js';
import { requestAdmin, applyAdminPagination, useLatestAdminRead } from '../../../../Admin/resources/js/support/adminApi.js';
import { computed, onMounted, ref, watch } from 'vue';
import { CmAlert, CmButton } from '@codemonster-ru/ui-vue';
import AppConfirmDialog from '../../../../Admin/resources/js/components/AppConfirmDialog.vue';
import ExtensionOperationPlan from '../../../../Admin/resources/js/components/ExtensionOperationPlan.vue';
import DistributionInventory from '../../../../Admin/resources/js/components/DistributionInventory.vue';
import ExtensionOperationStatus from '../../../../Admin/resources/js/components/ExtensionOperationStatus.vue';
import { useExtensionOperation } from '../../../../Admin/resources/js/support/useExtensionOperation.js';
import AppDataTable from '../../../../../resources/js/components/AppDataTable.vue';
import AppDropdown from '../../../../Admin/resources/js/components/AppDropdown.vue';
import AppIconButton from '../../../../Admin/resources/js/components/AppIconButton.vue';
import AppMenuItem from '../../../../Admin/resources/js/components/AppMenuItem.vue';
import { ban, bars, checkCircle, download, refresh, trash } from '@codemonster-ru/ui-icons';

const props = defineProps({ user: { type: Object, default: null } });
const canManage = computed(() => props.user?.permissions?.includes('modules.manage'));

const dataColumns = [
  { key: 'name', header: t('ui.name'), verticalAlign: 'middle' },
  { key: 'author', header: t('ui.developer'), verticalAlign: 'middle' },
  { key: 'version', header: t('ui.version'), verticalAlign: 'middle' },
  { key: 'is_installed', header: t('ui.installation'), verticalAlign: 'middle' },
  { key: 'admission', header: t('ui.admission'), verticalAlign: 'middle' },
  { key: 'is_enabled', header: t('ui.active'), verticalAlign: 'middle' },
  { key: 'dependencies', header: t('ui.dependencies'), verticalAlign: 'middle' },
];

const admissionLabels = {
  admitted: t('ui.admitted'),
  blocked: t('ui.blocked'),
  discovered: t('ui.awaiting_admission'),
  legacy: t('ui.legacy_confirmation_required'),
  recovery_required: t('ui.recovery_required'),
};

const diagnostics = {
  artifact_digest_mismatch: t('ui.the_admitted_files_have_changed'),
  artifact_unavailable: t('ui.the_admitted_files_are_unavailable'),
  missing_or_invalid_artifact_entry: t('ui.an_admitted_file_or_directory_is_missing_or'),
  invalid_candidate_metadata: t('ui.the_candidate_metadata_is_invalid_or_uses_the'),
  incompatible_cms: t('ui.the_module_is_incompatible_with_this_cms_version'),
  installed_schema_mismatch: t('ui.the_installed_migration_history_does_not_match_the'),
  installed_artifact_mismatch: t('ui.the_installed_version_and_admitted_files_do_not'),
  legacy_admission_required: t('ui.an_operator_must_verify_and_adopt_this_installation'),
  duplicate_module_id: t('ui.more_than_one_candidate_uses_this_module_id'),
  module_namespace_collision: t('ui.an_admitted_package_uses_a_conflicting_php_namespace'),
  module_route_collision: t('ui.an_admitted_package_uses_a_conflicting_route'),
  release_module_id_reserved: t('ui.this_id_belongs_to_the_cms_release'),
  unavailable_dependency: t('ui.a_required_module_is_missing_inactive_or_incompatible'),
  cyclic_dependency: t('ui.the_module_has_a_cyclic_dependency'),
};

const rows = ref([]);
const columns = computed(() => (
  canManage.value && rows.value.some((row) => row.can_enable || row.can_disable || row.can_install || row.can_uninstall || row.can_update)
    ? [
        { key: 'actions', header: '', width: '1%', align: 'center', verticalAlign: 'middle' },
        ...dataColumns,
      ]
    : dataColumns
));
const page = ref(1);
const pageSize = ref(10);
const totalRows = ref(0);
const loading = ref(true);
const changingModule = ref('');
const uninstallCandidate = ref(null);
const enableCandidate = ref(null);
const csrfToken = ref('');
const error = ref('');
const success = ref('');
const lifecycle = ref(false);
const lifecycleDialog = ref(null);
const lifecyclePlan = ref(null);
const exactDigest = ref('');
const manifestDigest = ref('');
const previewing = ref(false);
const lifecycleError = ref('');
const activationDialog = ref(false);
const lifecycleStatus = useExtensionOperation();
const { operation, unknown, id: operationId } = lifecycleStatus;

const beginListRead = useLatestAdminRead();
const listFailed = ref(false);

async function loadModules() {
  const read = beginListRead();
  listFailed.value = false;
  loading.value = true;
  error.value = '';
  const query = new URLSearchParams({
    page: String(page.value),
    per_page: String(pageSize.value),
  });

  try {
    const response = await read.request(`/admin/settings/modules/data?${query}`);
    if (!read.current()) return;
    const payload = response.payload;

    if (!response.ok) {
      throw new Error(payload.message || t('error.unable_to_load_modules'));
    }

    applyAdminPagination(payload, page, pageSize);
    rows.value = Array.isArray(payload.data) ? payload.data : [];
    totalRows.value = Number.isFinite(payload.total) ? payload.total : 0;
    csrfToken.value = payload.csrf_token || '';
    lifecycle.value = payload.lifecycle === true;
    if (lifecycle.value && canManage.value) lifecycleStatus.resume(payload.operation);
  } catch (exception) {
    if (!read.current()) return;
    listFailed.value = true;
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_modules');
  } finally {
    if (read.current()) loading.value = false;
  }
}

async function runAction(module, action) {
  const allowed = {
    enable: module?.can_enable,
    disable: module?.can_disable,
    install: module?.can_install,
    uninstall: module?.can_uninstall,
    update: module?.can_update,
  };

  if (!canManage.value || !allowed[action] || changingModule.value) return;
  changingModule.value = module.name;
  error.value = '';
  success.value = '';
  const body = new FormData();
  body.append('_token', csrfToken.value);
  if (action === 'enable') body.append('restore_permissions', '1');
  if ((action === 'install' || action === 'update') && module.admitted_digest) {
    body.append('artifact_digest', module.admitted_digest);
  }

  try {
    const response = await requestAdmin(`/admin/settings/modules/data/${module.name.split('/').map(encodeURIComponent).join('/')}/${action}`, {
      method: 'POST',
      body,
    });
    const payload = response.payload;

    if (!response.ok) {
      throw new Error(payload.message || t('error.unable_to_change_module_state'));
    }

    success.value = payload.message || t('ui.module_state_updated_successfully');
    if (action === 'uninstall') uninstallCandidate.value = null;
    if (action === 'enable') enableCandidate.value = null;
    await loadModules();
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_change_module_state');
  } finally {
    changingModule.value = '';
  }
}

function moduleEndpoint(name) {
  return '/admin/settings/modules/data/' + name.split('/').map(encodeURIComponent).join('/');
}

function chooseAction(module, action, trigger) {
  if (!lifecycle.value) {
    if (action === 'enable') {
      dialogTrigger.value = trigger;
      enableCandidate.value = module;
    } else if (action === 'uninstall') {
      dialogTrigger.value = trigger;
      uninstallCandidate.value = module;
    } else {
      runAction(module, action);
    }
    return;
  }
  dialogTrigger.value = trigger;
  lifecycleDialog.value = { module, action };
  lifecyclePlan.value = null;
  exactDigest.value = '';
  manifestDigest.value = '';
  lifecycleError.value = '';
}

function invalidatePlan() {
  lifecyclePlan.value = null;
  lifecycleError.value = '';
}

async function previewAction() {
  const selected = lifecycleDialog.value;
  if (!selected || previewing.value) return;
  invalidatePlan();
  const digest = exactDigest.value;
  const transition = manifestDigest.value;
  const current = () => lifecycleDialog.value === selected && exactDigest.value === digest && manifestDigest.value === transition;
  previewing.value = true;
  const params = new URLSearchParams({ action: selected.action });
  if (digest) params.set('artifact_digest', digest);
  if (transition) params.set('transition', transition);
  try {
    const response = await requestAdmin(moduleEndpoint(selected.module.name) + '/plan?' + params, {
      cache: 'no-store', signal: AbortSignal.timeout(6000),
    });
    if (!current()) return;
    if (response.ok) lifecyclePlan.value = response.payload;
    else lifecycleError.value = response.payload.message;
  } catch (failure) {
    if (current()) lifecycleError.value = failure.message;
  } finally {
    previewing.value = false;
  }
}

function previewDistribution(row, event) {
  if (!lifecycle.value || !canManage.value || !['install', 'update'].includes(row.action)) return;
  const digest = row.carrier?.digest ?? row.treeSha256;
  const version = row.carrier?.version ?? row.version;
  const module = { name: row.carrier?.id ?? row.id, targets: [{ digest, version }] };
  chooseAction(module, row.action, event?.currentTarget || document.activeElement);
  exactDigest.value = digest;
}

async function confirmAction() {
  const selected = lifecycleDialog.value;
  const confirmation = lifecyclePlan.value?.confirmation;
  if (!selected || !confirmation || changingModule.value) return;
  changingModule.value = selected.module.name;
  let response;
  try {
    const body = new FormData();
    body.set('_token', csrfToken.value);
    body.set('confirmation', confirmation.token);
    if (exactDigest.value) body.set('artifact_digest', exactDigest.value);
    if (selected.action === 'enable') body.set('restore_permissions', '1');
    response = await lifecycleStatus.submit(moduleEndpoint(selected.module.name) + '/' + selected.action, body, confirmation.operationId);
  } finally {
    changingModule.value = '';
  }
  if (response.ok || unknown.value) {
    lifecycleDialog.value = null;
    await loadModules();
  } else {
    lifecyclePlan.value = null;
    lifecycleError.value = response.message;
  }
}

async function activateTarget() {
  const value = operation.value;
  if (!value?.can_enable_target || changingModule.value) return;
  const body = new FormData();
  body.set('_token', csrfToken.value);
  body.set('operation_id', value.id);
  body.set('revision', String(value.revision));
  body.set('restore_permissions', '1');
  changingModule.value = value.extension;
  let result;
  try {
    result = await lifecycleStatus.submit(moduleEndpoint(value.extension) + '/transition-enable', body, value.id);
  } finally {
    changingModule.value = '';
  }
  activationDialog.value = false;
  if (!result.ok && !unknown.value) error.value = result.message;
  lifecycleStatus.refresh(value.id);
}

const schemaAction = computed(() => ['install', 'update'].includes(lifecycleDialog.value?.action));
const canPreview = computed(() => (!schemaAction.value || exactDigest.value)
  && (!manifestDigest.value || /^[a-f0-9]{64}$/.test(manifestDigest.value)));

onMounted(loadModules);
watch([page, pageSize], loadModules);
const dialogTrigger = shallowRef(null);
</script>

<template>
  <div class="modules-screen">
    <DistributionInventory scope="module" local-actions @preview="previewDistribution" />
    <ExtensionOperationStatus v-if="lifecycle && canManage" :operation="operation" :unknown="unknown" allow-enable
      :operation-id="operationId" @refresh="lifecycleStatus.refresh()" @enable="dialogTrigger = $event.currentTarget; activationDialog = true" />
    <AppConfirmDialog :open="activationDialog" :title="t('operation.enable_target')" wrap-content
      :description="t('ui.existing_role_permissions_for_this_installed_module_will')"
      :return-focus="() => dialogTrigger" :loading="Boolean(changingModule)" :close-on-confirm="false"
      @update:open="activationDialog = $event" @confirm="activateTarget" />
    <AppConfirmDialog :open="Boolean(lifecycleDialog)" :title="t('operation.prepare')" :return-focus="() => dialogTrigger" wrap-content
      :description="lifecycleDialog?.module.name || ''" :loading="Boolean(changingModule) || previewing"
      :disabled="!lifecyclePlan?.confirmation" :close-on-confirm="false"
      @update:open="!$event && (lifecycleDialog = null)" @confirm="confirmAction">
      <div v-if="lifecycleDialog" class="modules-screen__operation">
        <label v-if="schemaAction">
          {{ t('operation.target_version') }}
          <select v-model="exactDigest" :disabled="previewing || Boolean(changingModule)" @change="invalidatePlan">
            <option value="">{{ t('operation.choose_version') }}</option>
            <option v-for="target in lifecycleDialog.module.targets" :key="target.digest" :value="target.digest">
              {{ target.version }} · {{ target.digest.slice(0, 12) }}
            </option>
          </select>
        </label>
        <label v-if="schemaAction">
          {{ t('operation.manifest_digest') }}
          <input v-model.trim="manifestDigest" type="text" maxlength="64" autocomplete="off" spellcheck="false"
            :disabled="previewing || Boolean(changingModule)" @input="invalidatePlan">
        </label>
        <CmButton type="button" variant="secondary" :disabled="!canPreview || previewing" @click="previewAction">{{ t('operation.prepare') }}</CmButton>
        <CmAlert v-if="lifecycleError" tone="danger" role="alert">{{ lifecycleError }}</CmAlert>
        <ExtensionOperationPlan v-if="lifecyclePlan" :plan="lifecyclePlan.plan" />
      </div>
    </AppConfirmDialog>
    <AppConfirmDialog
      :open="Boolean(enableCandidate)" :return-focus="() => dialogTrigger"
      :title="t('ui.enable_module')"
      :description="t('ui.existing_role_permissions_for_this_installed_module_will')"
      :confirm-label="t('ui.enable')"
      confirm-variant="primary"
      :loading="Boolean(changingModule)"
      :close-on-confirm="false"
      @update:open="enableCandidate = $event ? enableCandidate : null"
      @confirm="runAction(enableCandidate, 'enable')"
    />
    <AppConfirmDialog
      :open="Boolean(uninstallCandidate)" :return-focus="() => dialogTrigger"
      :title="t('ui.uninstall_module')"
      :description="uninstallCandidate ? t('ui.the_module_name_will_be_uninstalled_its_data', { name: uninstallCandidate.name }) : ''"
      :confirm-label="t('ui.uninstall')"
      confirm-variant="danger"
      :loading="Boolean(changingModule)"
      :disabled="Boolean(changingModule)"
      :close-on-confirm="false"
      @update:open="uninstallCandidate = $event ? uninstallCandidate : null"
      @confirm="runAction(uninstallCandidate, 'uninstall')"
    />
    <CmAlert v-if="error" tone="danger" :title="t('ui.modules')">{{ error }}</CmAlert>
    <CmAlert v-if="success" tone="success" :title="t('ui.modules')">{{ success }}</CmAlert>
    <AppDataTable
      class="modules-screen__table"
      :columns="columns"
      :rows="rows"
      row-key="name"
      striped
      column-dividers
      :loading="loading" :failed="listFailed"
      pagination
      :page="page"
      :page-size="pageSize"
      :total-rows="totalRows"
      :empty-text="t('ui.no_modules_found')"
      @update:page="page = $event"
      @update:page-size="pageSize = $event"
    >
      <template #cell-actions="{ row }">
        <AppDropdown :label="t('ui.actions')" v-if="canManage && (row.can_enable || row.can_disable || row.can_install || row.can_uninstall || row.can_update)" placement="bottom-start">
          <template #trigger>
            <AppIconButton
              :icon="bars"
              variant="ghost"
              size="sm"
              :aria-label="t('ui.actions_for_name', { name: row.name })"
              :title="t('ui.actions_for_name', { name: row.name })"
              :disabled="Boolean(changingModule)"
            />
          </template>

            <AppMenuItem
              v-if="row.can_disable"
              :label="t('ui.deactivate')"
              :icon="ban"
              @select="chooseAction(row, 'disable', $event)"
            />
            <AppMenuItem
              v-if="row.can_enable"
              :label="t('ui.activate')"
              :icon="checkCircle"
              @select="chooseAction(row, 'enable', $event)"
            />
            <AppMenuItem
              v-if="row.can_install"
              :label="t('ui.install')"
              :icon="download"
              @select="chooseAction(row, 'install', $event)"
            />
            <AppMenuItem
              v-if="row.can_update"
              :label="t('ui.update')"
              :icon="refresh"
              @select="chooseAction(row, 'update', $event)"
            />
            <AppMenuItem
              v-if="row.can_uninstall"
              :label="t('ui.uninstall')"
              :icon="trash"
              tone="danger"
              @select="chooseAction(row, 'uninstall', $event)"
            />

        </AppDropdown>
      </template>
      <template #cell-name="{ value }"><strong>{{ value }}</strong></template>
      <template #cell-version="{ value, row }">
        <span>{{ value }}</span>
        <small v-if="row.admitted_digest" class="modules-screen__version">
          SHA-256 <code>{{ row.admitted_digest }}</code>
        </small>
        <small v-if="row.is_installed && row.installed_version !== value" class="modules-screen__version">
          {{ t('ui.installed_with_version', { version: row.installed_version || t('ui.unknown_2') }) }}
        </small>
      </template>
      <template #cell-author="{ value }">
        <a v-if="value?.url" :href="value.url" target="_blank" rel="noopener noreferrer">
          {{ value.name }}
        </a>
        <span v-else :class="{ 'modules-screen__empty': !value }">
          {{ value?.name || t('ui.unknown') }}
        </span>
      </template>
      <template #cell-admission="{ row }">
        <div>{{ admissionLabels[row.admission] || t('ui.unknown') }}</div>
        <small v-if="row.diagnostic">{{ diagnostics[row.diagnostic] || t('ui.the_artifact_could_not_be_verified') }}</small>
      </template>
      <template #cell-is_installed="{ value, row }">
        <span :class="['modules-screen__status', { 'modules-screen__status--installed': value }]">
          {{ value ? t('ui.installed') : t('ui.not_installed') }}
        </span>
        <small v-if="row.retained_data" class="modules-screen__version">{{ t('operation.retained_data') }}</small>
      </template>
      <template #cell-is_enabled="{ value, row }">
        <span v-if="row.is_installed" :class="['modules-screen__status', { 'modules-screen__status--installed': value }]">
          {{ value ? t('ui.enabled') : t('ui.disabled') }}
        </span>
        <span v-else class="modules-screen__empty">—</span>
      </template>
      <template #cell-dependencies="{ value }">
        <span :class="{ 'modules-screen__empty': value.length === 0 }">
          {{ value.length > 0 ? value.join(', ') : t('ui.none') }}
        </span>
      </template>
    </AppDataTable>
  </div>
</template>

<style scoped>
.modules-screen {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-inline-size: 0;
  gap: var(--cm-space-6);
}

.modules-screen__table {
  grid-template-columns: minmax(0, 1fr);
  min-inline-size: 0;
}

.modules-screen__operation {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--cm-space-3);
  overflow-wrap: anywhere;
}

.modules-screen__operation input,
.modules-screen__operation select {
  display: block;
  box-sizing: border-box;
  font: inherit;
  color: inherit;
  background: var(--cm-color-background-canvas);
  inline-size: 100%;
  min-inline-size: 0;
}

.modules-screen__empty {
  color: var(--cm-color-text-muted);
}

.modules-screen__status {
  color: var(--cm-color-text-muted);
}

.modules-screen__status--installed {
  color: var(--cm-color-status-success-subtle-foreground);
}

.modules-screen__version {
  display: block;
  color: var(--cm-color-text-muted);
}
</style>
