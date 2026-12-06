<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { CmButton } from '@codemonster-ru/ui-vue';
import { requestAdmin, applyAdminPagination, useLatestAdminRead } from '../../../../Admin/resources/js/support/adminApi.js';
import { onMounted, ref, watch } from 'vue';
import { CmAlert } from '@codemonster-ru/ui-vue';
import { CmCard } from '@codemonster-ru/ui-vue';
import AppDataTable from '../../../../../resources/js/components/AppDataTable.vue';
import ExtensionOperationStatus from '../../../../Admin/resources/js/components/ExtensionOperationStatus.vue';
import DistributionInventory from '../../../../Admin/resources/js/components/DistributionInventory.vue';
import { t as distributionText } from '../../../../Admin/resources/js/support/distributionI18n.js';
import { CmTabs } from '@codemonster-ru/ui-vue';
import { formatDateTime } from '../../../../Admin/resources/js/support/dateTime';

defineProps({ user: { type: Object, default: null } });

const tabs = [
  { value: 'updates', label: t('ui.updates') },
  { value: 'components', label: t('ui.components') },
];
const channelLabels = {
  stable: t('ui.stable'),
  beta: t('ui.beta'),
  nightly: t('ui.nightly'),
};

const columns = [
  { key: 'name', header: t('ui.component'), verticalAlign: 'middle' },
  { key: 'installed_version', header: t('ui.installed_version'), verticalAlign: 'middle' },
  { key: 'available_version', header: t('ui.available_version'), verticalAlign: 'middle' },
];

const cmsVersion = ref('');
const latestVersion = ref('');
const channel = ref('');
const lastCheckedAt = ref('');
const lastSuccessfulUpdateAt = ref('');
const components = ref([]);
const currentOperation = ref(null);
const localUpdates = ref([]);
const activeTab = ref('updates');
const page = ref(1);
const pageSize = ref(10);
const totalComponents = ref(0);
const loading = ref(true);
const error = ref('');

function channelLabel(value) {
  return channelLabels[value] || value || (loading.value ? t('ui.loading_2') : t('ui.unavailable'));
}

function historyDate(value) {
  return value ? formatDateTime(value) : t('ui.never');
}

const beginListRead = useLatestAdminRead();
const listFailed = ref(false);

async function loadSystem() {
  const read = beginListRead();
  listFailed.value = false;
  loading.value = true;
  error.value = '';
  const query = new URLSearchParams({
    page: String(page.value),
    per_page: String(pageSize.value),
  });

  try {
    const response = await read.request(`/admin/settings/system/updates/data?${query}`);
    if (!read.current()) return;
    const payload = response.payload;

    if (!response.ok) {
      throw new Error(payload.message || t('error.unable_to_load_system_update_information'));
    }

    applyAdminPagination(payload, page, pageSize);
    cmsVersion.value = payload.cms_version || t('ui.unknown_2');
    latestVersion.value = payload.latest_version || '';
    channel.value = payload.channel || 'stable';
    lastCheckedAt.value = payload.last_checked_at || '';
    lastSuccessfulUpdateAt.value = payload.last_successful_update_at || '';
    components.value = Array.isArray(payload.components)
      ? payload.components
      : [];
    totalComponents.value = Number.isFinite(payload.total) ? payload.total : 0;
    currentOperation.value = payload.operation || null;
    localUpdates.value = Array.isArray(payload.local_updates) ? payload.local_updates : [];
  } catch (exception) {
    if (!read.current()) return;
    listFailed.value = true;
    error.value = exception instanceof Error
      ? exception.message
      : t('error.unable_to_load_system_update_information');
  } finally {
    if (read.current()) loading.value = false;
  }
}

onMounted(loadSystem);
watch([page, pageSize], loadSystem);
</script>

<template>
  <div class="system-update-screen">
    <ExtensionOperationStatus :operation="currentOperation" @refresh="loadSystem" />
    <CmCard v-if="localUpdates.length">
      <h2>{{ t('operation.local_updates') }}</h2>
      <ul>
        <li v-for="update in localUpdates" :key="update.name">{{ update.name }} · {{ update.installed }} → {{ update.version }}</li>
      </ul>
    </CmCard>
    <CmAlert v-if="error" tone="danger" :title="t('ui.system_updates')">{{ error }} <CmButton variant="secondary" @click="loadSystem">{{ t('ui.try_again') }}</CmButton></CmAlert>
    <CmTabs id="system-update-tabs" v-model="activeTab" :items="tabs" :scroll-controls="false">
      <template #panel="{ activeValue }">
        <div class="system-update-screen__panel">
          <CmCard v-if="activeValue === 'updates'">
            <table class="system-update-screen__details">
              <tbody>
                <tr>
                  <th scope="row">{{ t('ui.installed_version') }}</th>
                  <td><strong>{{ cmsVersion || (loading ? t('ui.loading_2') : t('ui.unavailable')) }}</strong></td>
                </tr>
                <tr>
                  <th scope="row">{{ t('ui.latest_version') }}</th>
                  <td><strong>{{ latestVersion || t('ui.not_checked') }}</strong></td>
                </tr>
                <tr>
                  <th scope="row">{{ t('ui.update_channel') }}</th>
                  <td><strong>{{ channelLabel(channel) }}</strong></td>
                </tr>
                <tr>
                  <th scope="row">{{ t('ui.last_checked') }}</th>
                  <td><strong>{{ historyDate(lastCheckedAt) }}</strong></td>
                </tr>
                <tr>
                  <th scope="row">{{ t('ui.last_successful_update') }}</th>
                  <td><strong>{{ historyDate(lastSuccessfulUpdateAt) }}</strong></td>
                </tr>
                <tr>
                  <th scope="row">{{ t('ui.status') }}</th>
                  <td><strong>{{ distributionText('distribution.cms_core_manual') }}</strong></td>
                </tr>
              </tbody>
            </table>
          </CmCard>

          <AppDataTable
            v-else-if="activeValue === 'components'"
            :columns="columns"
            :rows="components"
            row-key="name"
            striped
            column-dividers
            :loading="loading" :failed="listFailed"
            pagination
            :page="page"
            :page-size="pageSize"
            :total-rows="totalComponents"
            :empty-text="t('ui.no_system_components_found')"
            @update:page="page = $event"
            @update:page-size="pageSize = $event"
          >
            <template #cell-name="{ value }"><strong>{{ value }}</strong></template>
            <template #cell-installed_version="{ value }">{{ value || '—' }}</template>
            <template #cell-available_version="{ value }">{{ value || '—' }}</template>
          </AppDataTable>
          <DistributionInventory v-if="activeValue === 'updates'" scope="all" />
          <DistributionInventory v-else-if="activeValue === 'components'" scope="component" />
        </div>
      </template>
    </CmTabs>
  </div>
</template>

<style scoped>
.system-update-screen {
  display: grid;
  gap: var(--cm-space-6);
}

.system-update-screen__panel {
  display: grid;
  gap: var(--cm-space-4);
  padding-block-start: var(--cm-space-6);
}

.system-update-screen__details {
  width: 100%;
  border-collapse: collapse;
}

.system-update-screen__details th,
.system-update-screen__details td {
  padding: var(--cm-space-2) 0;
  text-align: start;
}

.system-update-screen__details th {
  width: 14rem;
  padding-inline-end: var(--cm-space-6);
  color: var(--cm-color-text-muted);
  font-weight: inherit;
}

</style>
