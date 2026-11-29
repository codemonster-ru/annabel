<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { CmAlert } from '@codemonster-ru/ui-vue';
import AppConfirmDialog from '../../../../Admin/resources/js/components/AppConfirmDialog.vue';
import AppDataTable from '../../../../../resources/js/components/AppDataTable.vue';
import AppDropdown from '../../../../Admin/resources/js/components/AppDropdown.vue';
import AppIconButton from '../../../../Admin/resources/js/components/AppIconButton.vue';
import AppMenuItem from '../../../../Admin/resources/js/components/AppMenuItem.vue';
import AppMenu from '../../../../Admin/resources/js/components/AppMenu.vue';
import { ban, bars, checkCircle, download, refresh, trash } from '@codemonster-ru/ui-icons';

const props = defineProps({ user: { type: Object, default: null } });
const canManage = computed(() => props.user?.permissions?.includes('modules.manage'));

const dataColumns = [
  { key: 'name', header: 'Name', verticalAlign: 'middle' },
  { key: 'author', header: 'Developer', verticalAlign: 'middle' },
  { key: 'version', header: 'Version', verticalAlign: 'middle' },
  { key: 'is_installed', header: 'Installation', verticalAlign: 'middle' },
  { key: 'admission', header: 'Admission', verticalAlign: 'middle' },
  { key: 'is_enabled', header: 'Active', verticalAlign: 'middle' },
  { key: 'dependencies', header: 'Dependencies', verticalAlign: 'middle' },
];

const admissionLabels = {
  admitted: 'Admitted',
  blocked: 'Blocked',
  discovered: 'Awaiting admission',
  legacy: 'Legacy confirmation required',
  recovery_required: 'Recovery required',
};

const diagnostics = {
  artifact_digest_mismatch: 'The admitted files have changed.',
  artifact_unavailable: 'The admitted files are unavailable.',
  missing_or_invalid_artifact_entry: 'An admitted file or directory is missing or invalid.',
  invalid_candidate_metadata: 'The candidate metadata is invalid or uses the legacy format.',
  incompatible_cms: 'The module is incompatible with this CMS version.',
  installed_schema_mismatch: 'The installed migration history does not match the admitted artifact.',
  installed_artifact_mismatch: 'The installed version and admitted files do not match.',
  legacy_admission_required: 'An operator must verify and adopt this installation.',
  duplicate_module_id: 'More than one candidate uses this module ID.',
  module_namespace_collision: 'An admitted package uses a conflicting PHP namespace.',
  module_route_collision: 'An admitted package uses a conflicting route.',
  release_module_id_reserved: 'This ID belongs to the CMS release.',
  unavailable_dependency: 'A required module is missing, inactive or incompatible.',
  cyclic_dependency: 'The module has a cyclic dependency.',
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

async function loadModules() {
  loading.value = true;
  error.value = '';
  const query = new URLSearchParams({
    page: String(page.value),
    per_page: String(pageSize.value),
  });

  try {
    const response = await fetch(`/admin/settings/modules/data?${query}`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });
    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
      throw new Error(payload.message || 'Unable to load modules.');
    }

    rows.value = Array.isArray(payload.data) ? payload.data : [];
    totalRows.value = Number.isFinite(payload.total) ? payload.total : 0;
    csrfToken.value = payload.csrf_token || '';
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : 'Unable to load modules.';
  } finally {
    loading.value = false;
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

  try {
    const response = await fetch(`/admin/settings/modules/data/${module.name.split('/').map(encodeURIComponent).join('/')}/${action}`, {
      method: 'POST',
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      body,
    });
    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
      throw new Error(payload.message || 'Unable to change module state.');
    }

    success.value = payload.message || 'Module state updated successfully.';
    if (action === 'uninstall') uninstallCandidate.value = null;
    if (action === 'enable') enableCandidate.value = null;
    await loadModules();
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : 'Unable to change module state.';
  } finally {
    changingModule.value = '';
  }
}

onMounted(loadModules);
watch([page, pageSize], loadModules);
</script>

<template>
  <div class="modules-screen">
    <AppConfirmDialog
      :open="Boolean(enableCandidate)"
      title="Enable module?"
      description="Existing role permissions for this installed module will become effective again."
      confirm-label="Enable"
      confirm-variant="primary"
      :loading="Boolean(changingModule)"
      :close-on-confirm="false"
      @update:open="enableCandidate = $event ? enableCandidate : null"
      @confirm="runAction(enableCandidate, 'enable')"
    />
    <AppConfirmDialog
      :open="Boolean(uninstallCandidate)"
      title="Uninstall module?"
      :description="uninstallCandidate ? `The module “${uninstallCandidate.name}” will be uninstalled. Its data will be preserved and its role permissions will be removed.` : ''"
      confirm-label="Uninstall"
      confirm-variant="danger"
      :loading="Boolean(changingModule)"
      :disabled="Boolean(changingModule)"
      :close-on-confirm="false"
      @update:open="uninstallCandidate = $event ? uninstallCandidate : null"
      @confirm="runAction(uninstallCandidate, 'uninstall')"
    />
    <CmAlert v-if="error" tone="danger" title="Modules">{{ error }}</CmAlert>
    <CmAlert v-if="success" tone="success" title="Modules">{{ success }}</CmAlert>
    <AppDataTable
      class="modules-screen__table"
      :columns="columns"
      :rows="rows"
      row-key="name"
      striped
      column-dividers
      :loading="loading"
      pagination
      :page="page"
      :page-size="pageSize"
      :total-rows="totalRows"
      empty-text="No modules found"
      @update:page="page = $event"
      @update:page-size="pageSize = $event"
    >
      <template #cell-actions="{ row }">
        <AppDropdown v-if="canManage && (row.can_enable || row.can_disable || row.can_install || row.can_uninstall || row.can_update)" placement="bottom-start">
          <template #trigger>
            <AppIconButton
              :icon="bars"
              variant="ghost"
              size="sm"
              :aria-label="`Actions for ${row.name}`"
              :title="`Actions for ${row.name}`"
              :disabled="Boolean(changingModule)"
            />
          </template>
          <AppMenu>
            <AppMenuItem
              v-if="row.can_disable"
              label="Deactivate"
              :icon="ban"
              @select="runAction(row, 'disable')"
            />
            <AppMenuItem
              v-if="row.can_enable"
              label="Activate"
              :icon="checkCircle"
              @select="enableCandidate = row"
            />
            <AppMenuItem
              v-if="row.can_install"
              label="Install"
              :icon="download"
              @select="runAction(row, 'install')"
            />
            <AppMenuItem
              v-if="row.can_update"
              label="Update"
              :icon="refresh"
              @select="runAction(row, 'update')"
            />
            <AppMenuItem
              v-if="row.can_uninstall"
              label="Uninstall"
              :icon="trash"
              tone="danger"
              @select="uninstallCandidate = row"
            />
          </AppMenu>
        </AppDropdown>
      </template>
      <template #cell-name="{ value }"><strong>{{ value }}</strong></template>
      <template #cell-version="{ value, row }">
        <span>{{ value }}</span>
        <small v-if="row.is_installed && row.installed_version !== value" class="modules-screen__version">
          Installed: {{ row.installed_version || 'unknown' }}
        </small>
      </template>
      <template #cell-author="{ value }">
        <a v-if="value?.url" :href="value.url" target="_blank" rel="noopener noreferrer">
          {{ value.name }}
        </a>
        <span v-else :class="{ 'modules-screen__empty': !value }">
          {{ value?.name || 'Unknown' }}
        </span>
      </template>
      <template #cell-admission="{ row }">
        <div>{{ admissionLabels[row.admission] || 'Unknown' }}</div>
        <small v-if="row.diagnostic">{{ diagnostics[row.diagnostic] || 'The artifact could not be verified.' }}</small>
      </template>
      <template #cell-is_installed="{ value }">
        <span :class="['modules-screen__status', { 'modules-screen__status--installed': value }]">
          {{ value ? 'Installed' : 'Not installed' }}
        </span>
      </template>
      <template #cell-is_enabled="{ value, row }">
        <span v-if="row.is_installed" :class="['modules-screen__status', { 'modules-screen__status--installed': value }]">
          {{ value ? 'Enabled' : 'Disabled' }}
        </span>
        <span v-else class="modules-screen__empty">—</span>
      </template>
      <template #cell-dependencies="{ value }">
        <span :class="{ 'modules-screen__empty': value.length === 0 }">
          {{ value.length > 0 ? value.join(', ') : 'None' }}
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
