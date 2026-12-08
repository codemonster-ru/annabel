<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import { CmAlert, CmButton, CmCard } from '@codemonster-ru/ui-vue';
import { t } from '../support/distributionI18n.js';
import { useLatestAdminRead } from '../support/adminApi.js';
import { formatDateTime } from '../support/dateTime.js';

const props = defineProps({
  scope: { type: String, required: true },
  localActions: { type: Boolean, default: false },
});
const emit = defineEmits(['preview']);
const begin = useLatestAdminRead();
const data = ref(null);
const loading = ref(true);
const error = ref('');
const selectedKey = ref('');
const pageHeading = ref(null);
let lastRequest = { page: 1, focus: null };
const licenseView = computed(() => props.scope === 'licenses');
const rows = computed(() => data.value?.rows ?? []);
const projection = computed(() => data.value?.projection);
const rowKey = (row) => row.targetRef || (licenseView.value ? row.productId : row.kind + '/' + row.id);
const selected = computed(() => rows.value.find((row) => rowKey(row) === selectedKey.value));
const knownHash = (value) => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
const productId = (value) => typeof value === 'string' && /^[a-z0-9][a-z0-9-]*\/[a-z0-9][a-z0-9-]*$/.test(value);
const status = (value) => t('distribution.state.' + (value || 'unknown'));
const utc = (value) => Number.isSafeInteger(value) ? new Date(value * 1000).toISOString() : value;
const labelDate = (value) => value ? formatDateTime(utc(value)) : status('unknown');
const rights = ['download', 'install', 'activate', 'continueUse', 'updates', 'support'];
const operation = computed(() => data.value?.operationPhase);
const pages = computed(() => Math.max(1, Math.ceil((data.value?.total ?? 0) / (data.value?.pageSize ?? 12))));

async function load(page = 1, focus = null) {
  const read = begin();
  lastRequest = { page, focus };
  loading.value = true;
  error.value = '';
  const query = new URLSearchParams({ scope: props.scope, page: String(page) });
  if (knownHash(focus)) query.set('target', focus);
  try {
    const response = await read.request('/admin/settings/system/distribution/data?' + query, { cache: 'no-store' });
    if (!read.current()) return;
    if (!response.ok || !response.payload.projection || !Array.isArray(response.payload.rows)) {
      throw new Error(response.payload.message || t('distribution.load_failed'));
    }
    data.value = response.payload;
    if (knownHash(focus) && rows.value.some((row) => row.targetRef === focus)) selectedKey.value = focus;
    if (!rows.value.some((row) => rowKey(row) === selectedKey.value)) selectedKey.value = '';
  } catch (failure) {
    if (!read.current()) return;
    data.value = null;
    selectedKey.value = '';
    error.value = failure.message || t('distribution.load_failed');
  } finally {
    if (read.current()) loading.value = false;
  }
}

function readAgain() {
  if (data.value) return load(data.value.page || 1, selected.value?.targetRef);
  return load(lastRequest.page, lastRequest.focus);
}

onMounted(() => {
  const focus = props.localActions ? new URLSearchParams(window.location.search).get('target') : null;
  load(1, focus);
});

async function changePage(page) {
  await load(page);
  await nextTick();
  pageHeading.value?.focus();
}

const command = computed(() => {
  const row = selected.value;
  if (!row || !knownHash(row.targetRef) || !productId(row.productId)) return [];
  const target = row.productId + ' ' + row.targetRef;
  const paid = row.access === 'entitlement';
  if (row.operator === 'candidate_missing') {
    return paid
      ? ['php bin/distribution download-paid OPERATOR_PROFILE ' + target,
        'php bin/distribution handoff-paid OPERATOR_PROFILE ' + target,
        'php bin/distribution import-paid OPERATOR_PROFILE BUNDLE ' + target]
      : ['php bin/distribution download FETCHER_PROFILE ' + target,
        'php bin/distribution handoff OPERATOR_PROFILE ' + target,
        'php bin/distribution import-free OPERATOR_PROFILE BUNDLE ' + target];
  }
  return [];
});

const isMetadataAction = computed(() => ['metadata_unknown', 'metadata_stale', 'participation_stale',
  'participation_release_mismatch', 'participation_unavailable', 'clock_discrepancy', 'trust_failure'].includes(projection.value?.state));

function destination(row) {
  if (row.kind === 'theme') return '/admin/settings/themes?target=' + row.targetRef;
  return '/admin/settings/modules?target=' + row.targetRef;
}
</script>

<template>
  <section class="distribution-inventory" :aria-label="t(licenseView ? 'distribution.licenses' : 'distribution.releases')">
    <CmCard>
      <div class="distribution-inventory__heading">
        <h2>{{ t(licenseView ? 'distribution.licenses' : 'distribution.releases') }}</h2>
        <CmButton variant="secondary" :aria-disabled="loading" @click="!loading && readAgain()">
          {{ t('distribution.read_again') }}
        </CmButton>
      </div>
      <p v-if="loading" role="status">{{ t('ui.loading_2') }}</p>
      <CmAlert v-else-if="error" tone="danger" :title="t('distribution.load_failed')">{{ error }}</CmAlert>
      <template v-else-if="projection">
        <dl class="distribution-inventory__facts" aria-live="polite">
          <div><dt>{{ t('distribution.trust') }}</dt><dd>{{ status(projection.state) }}</dd></div>
          <div><dt>{{ t('distribution.publisher') }}</dt><dd>{{ projection.publisherId || status('publisher_unknown') }}</dd></div>
          <div><dt>{{ t('distribution.repository') }}</dt><dd>{{ projection.repositoryId || status('unknown') }}</dd></div>
          <div><dt>{{ t('distribution.generation') }}</dt><dd>{{ projection.generation ?? '—' }}</dd></div>
          <div><dt>{{ t('distribution.last_verified') }}</dt><dd><time :datetime="projection.lastVerifiedAt || undefined">{{ labelDate(projection.lastVerifiedAt) }}</time></dd></div>
          <div><dt>{{ t('distribution.deadline') }}</dt><dd><time :datetime="projection.deadline || undefined">{{ labelDate(projection.deadline) }}</time></dd></div>
        </dl>
        <p>{{ t('distribution.peer_unchecked') }}</p>
        <details v-if="isMetadataAction">
          <summary>{{ t('distribution.metadata_instructions') }}</summary>
          <p>{{ t('distribution.refresh_instructions') }}</p>
          <ol class="distribution-inventory__commands">
            <li><code>php bin/distribution refresh FETCHER_PROFILE</code></li>
            <li><code>php bin/distribution accept-bundle OPERATOR_PROFILE BUNDLE</code></li>
            <li><code>php bin/distribution participation-publish OPERATOR_PROFILE EXPECTED_GENERATION</code></li>
          </ol>
          <p v-if="projection.state.startsWith('participation_')">{{ t('distribution.participation_instructions') }}
            <code>php bin/distribution participation-reconcile OPERATOR_PROFILE</code>
          </p>
        </details>
        <CmAlert v-if="operation" tone="warning" :title="t('distribution.lifecycle')">
          {{ status(operation === 'recovery_required' ? 'recovery_required' : 'operation_in_progress') }}
        </CmAlert>
      </template>
    </CmCard>

    <CmCard v-if="!loading && !error && data">
      <h3 ref="pageHeading" tabindex="-1">{{ t(licenseView ? 'distribution.choose_product' : 'distribution.choose_target') }}</h3>
      <p v-if="rows.length === 0" role="status">{{ t(licenseView ? 'distribution.no_licenses' : 'distribution.no_releases') }}</p>
      <ul v-else class="distribution-inventory__rows">
        <li v-for="row in rows" :key="rowKey(row)">
          <button type="button" class="distribution-inventory__choice" :aria-pressed="selectedKey === rowKey(row)" @click="selectedKey = rowKey(row)">
            <strong>{{ licenseView ? row.productId : row.id }}</strong>
            <span v-if="!licenseView">
              {{ row.version || status('unknown') }} · {{ status(row.kind) }} · {{ status(row.withdrawnAt ? 'withdrawn' : row.access || row.origin) }}
              <code v-if="row.targetRef">{{ row.targetRef.slice(0, 12) }}</code>
            </span>
            <span v-else>{{ status(row.state) }}</span>
          </button>
        </li>
      </ul>
      <div v-if="pages > 1" class="distribution-inventory__heading">
        <CmButton variant="secondary" :disabled="data.page <= 1" @click="changePage(data.page - 1)">{{ t('distribution.previous') }}</CmButton>
        <span>{{ t('distribution.page', { page: data.page, pages }) }}</span>
        <CmButton variant="secondary" :disabled="data.page >= pages" @click="changePage(data.page + 1)">{{ t('distribution.next') }}</CmButton>
      </div>
    </CmCard>

    <CmCard v-if="!loading && selected">
      <h3>{{ licenseView ? selected.productId : selected.id + ' ' + (selected.version || '') }}</h3>
      <template v-if="licenseView">
        <dl class="distribution-inventory__facts">
          <div><dt>{{ t('ui.status') }}</dt><dd>{{ status(selected.state) }}</dd></div>
          <div><dt>{{ t('distribution.binding') }}</dt><dd>{{ status(selected.binding) }}</dd></div>
          <div><dt>{{ t('distribution.model') }}</dt><dd>{{ status(selected.model) }}</dd></div>
          <div><dt>{{ t('distribution.activation_generation') }}</dt><dd>{{ selected.generation ?? '—' }}</dd></div>
          <div><dt>{{ t('distribution.grant_validity') }}</dt><dd>{{ labelDate(selected.grantNotBefore) }} → {{ labelDate(selected.grantExpiresAt) }}</dd></div>
          <div><dt>{{ t('distribution.status_validity') }}</dt><dd>{{ labelDate(selected.statusNotBefore) }} → {{ labelDate(selected.statusExpiresAt) }}</dd></div>
          <div v-if="selected.updateWindow"><dt>{{ t('distribution.update_window') }}</dt><dd>{{ labelDate(selected.updateWindow.start) }} → {{ labelDate(selected.updateWindow.end) }}</dd></div>
          <div v-if="selected.supportWindow"><dt>{{ t('distribution.support_window') }}</dt><dd>{{ labelDate(selected.supportWindow.start) }} → {{ labelDate(selected.supportWindow.end) }}</dd></div>
          <div><dt>{{ t('distribution.last_verified') }}</dt><dd>{{ labelDate(selected.lastVerifiedAt) }}</dd></div>
          <div><dt>{{ t('distribution.deadline') }}</dt><dd>{{ labelDate(selected.effectiveDeadline) }}</dd></div>
          <div v-if="selected.baseTargetRef"><dt>{{ t('distribution.base_target') }}</dt><dd><code>{{ selected.baseTargetRef }}</code></dd></div>
        </dl>
        <h4 v-if="selected.rights">{{ t('distribution.rights') }}</h4>
        <ul v-if="selected.rights">
          <li v-for="right in rights" :key="right">{{ t('distribution.right.' + right) }} — {{ status(selected.rights[right] ? 'allowed' : 'disallowed') }}</li>
        </ul>
        <details v-if="productId(selected.productId)">
          <summary>{{ t('distribution.license_instructions') }}</summary>
          <p>{{ t('distribution.credentials_instructions') }}</p>
          <ol class="distribution-inventory__commands">
            <li><code>php bin/distribution license-request OPERATOR_PROFILE {{ selected.productId }} LICENSE_ID activate</code></li>
            <li><code>php bin/distribution license-online OPERATOR_PROFILE REQUEST_DIGEST</code></li>
            <li><code>php bin/distribution license-import OPERATOR_PROFILE REQUEST_DIGEST ACTIVATION_FRAME</code></li>
            <li><code>php bin/distribution license-request OPERATOR_PROFILE {{ selected.productId }} LICENSE_ID renew ACTIVATION_ID GENERATION</code></li>
            <li><code>php bin/distribution license-request OPERATOR_PROFILE {{ selected.productId }} LICENSE_ID transfer ACTIVATION_ID GENERATION</code></li>
            <li><code>php bin/distribution license-status-online OPERATOR_PROFILE {{ selected.productId }} LICENSE_ID ACTIVATION_ID GENERATION</code></li>
            <li><code>php bin/distribution license-status-import OPERATOR_PROFILE {{ selected.productId }} LICENSE_ID SIGNED_STATUS</code></li>
            <li><code>php bin/distribution license-deactivate-online OPERATOR_PROFILE {{ selected.productId }} LICENSE_ID ACTIVATION_ID GENERATION EXPECTED_SERIAL</code></li>
          </ol>
        </details>
      </template>
      <template v-else>
        <dl class="distribution-inventory__facts">
          <div><dt>{{ t('distribution.origin') }}</dt><dd>{{ status(selected.origin) }}</dd></div>
          <div v-if="selected.productId"><dt>{{ t('distribution.product') }}</dt><dd>{{ selected.productId }}</dd></div>
          <div v-if="selected.access"><dt>{{ t('distribution.access') }}</dt><dd>{{ status(selected.access) }}</dd></div>
          <div v-if="selected.targetRef"><dt>{{ t('distribution.exact_target') }}</dt><dd><code>{{ selected.targetRef }}</code></dd></div>
          <div v-if="selected.archiveSha256"><dt>{{ t('distribution.archive') }}</dt><dd><code>{{ selected.archiveSha256 }}</code></dd></div>
          <div v-if="selected.treeSha256"><dt>{{ t('distribution.tree') }}</dt><dd><code>{{ selected.treeSha256 }}</code></dd></div>
          <div><dt>{{ t('ui.installed_version') }}</dt><dd>{{ selected.installed?.version || status('unknown') }}
            <span v-if="selected.installed?.version"> · {{ status(selected.installed.active ? 'active' : 'inactive') }}</span>
            <code v-if="selected.installed?.digest">{{ selected.installed.digest }}</code>
          </dd></div>
          <div v-if="selected.carrier"><dt>{{ t('distribution.carrier') }}</dt>
            <dd>{{ selected.carrier.id }} · {{ selected.carrier.version }} <code>{{ selected.carrier.digest }}</code>
              <span v-if="selected.carrier.installed">{{ t('ui.installed_version') }} {{ selected.carrier.installed.version }} · {{ status(selected.carrier.installed.active ? 'active' : 'inactive') }}</span>
            </dd>
          </div>
          <template v-if="selected.targetRef">
            <div><dt>{{ t('distribution.compatibility') }}</dt><dd>{{ status(selected.compatibility) }}</dd></div>
            <div><dt>{{ t('distribution.eligibility') }}</dt><dd>{{ status(selected.eligibility) }}</dd></div>
            <div><dt>{{ t('distribution.candidate') }}</dt><dd>{{ status(selected.candidate) }} <time v-if="selected.handoffAt" :datetime="selected.handoffAt">{{ labelDate(selected.handoffAt) }}</time></dd></div>
            <div><dt>{{ t('distribution.deadline') }}</dt><dd>{{ labelDate(selected.deadline) }}</dd></div>
            <div v-if="selected.withdrawnAt"><dt>{{ status('withdrawn') }}</dt><dd>{{ labelDate(selected.withdrawnAt) }}</dd></div>
          </template>
        </dl>
        <p v-if="selected.updateWindowExpired">{{ t('distribution.update_expired_explanation') }}</p>
        <p v-if="selected.withdrawnAt">{{ t('distribution.withdrawal_explanation') }}</p>
        <p v-if="selected.operator !== selected.candidate">{{ t('distribution.operator_action') }} · {{ status(selected.operator) }}</p>
        <template v-if="selected.action && !operation">
          <CmButton v-if="localActions" @click="emit('preview', selected, $event)">
            {{ t('distribution.exact_preview') }}
          </CmButton>
          <a v-else :href="destination(selected)">{{ t('distribution.open_exact_target') }}</a>
        </template>
        <details v-if="command.length">
          <summary>{{ t('distribution.intake_instructions') }}</summary>
          <ul class="distribution-inventory__commands"><li v-for="line in command" :key="line"><code>{{ line }}</code></li></ul>
        </details>
        <details v-if="selected.operator === 'verified_candidate'">
          <summary>{{ t('distribution.admission_instructions') }}</summary>
          <p>{{ t('distribution.handoff_reports_handle') }}</p>
          <code>php bin/{{ selected.kind === 'theme' ? 'themes' : 'modules' }} admit HANDLE {{ selected.treeSha256 }}</code>
        </details>
      </template>
    </CmCard>
  </section>
</template>

<style scoped>
.distribution-inventory, .distribution-inventory__rows {
  display: grid;
  gap: var(--cm-space-3);
  min-inline-size: 0;
}
.distribution-inventory {
  grid-template-columns: minmax(0, 1fr);
  overflow-wrap: anywhere;
}
.distribution-inventory > * {
  min-inline-size: 0;
}
.distribution-inventory :deep(.cm-button__label) {
  white-space: normal;
  overflow-wrap: anywhere;
}
.distribution-inventory :is(h2,h3,h4) {
  margin-block: 0 var(--cm-space-2);
}
.distribution-inventory__heading {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: var(--cm-space-2);
}
.distribution-inventory__facts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
  gap: var(--cm-space-3);
}
.distribution-inventory__facts dd {
  margin: 0;
}
.distribution-inventory__facts dt {
  color: var(--cm-color-text-muted);
}
.distribution-inventory code {
  overflow-wrap: anywhere;
}
.distribution-inventory__facts code {
  display: block;
}
.distribution-inventory__rows {
  list-style: none;
  padding: 0;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr));
}
.distribution-inventory__choice {
  display: grid;
  width: 100%;
  min-block-size: 2.75rem;
  gap: var(--cm-space-1);
  padding: var(--cm-space-2);
  border: 1px solid var(--cm-color-border);
  border-radius: var(--cm-radius-md);
  text-align: start;
  background: transparent;
  color: inherit;
  font: inherit;
  overflow-wrap: anywhere;
}
.distribution-inventory__choice[aria-pressed='true'] {
  border-color: currentColor;
  box-shadow: inset 0 0 0 1px currentColor;
}
.distribution-inventory__choice:focus-visible {
  outline: 2px solid currentColor;
  outline-offset: 3px;
}
.distribution-inventory__commands {
  padding-inline-start: var(--cm-space-5);
}
</style>
