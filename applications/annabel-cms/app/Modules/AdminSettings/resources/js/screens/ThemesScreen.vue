<script setup>
import { computed, nextTick, onMounted, ref, shallowRef } from 'vue';
import { CmAlert, CmButton, CmCard, CmInput, CmSelect, CmSwitch } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/componentI18n.js';
import { translateLabel } from '../../../../../resources/js/i18n.js';
import AppField from '../../../../../resources/js/components/AppField.vue';
import PublishedPagePicker from '../components/PublishedPagePicker.vue';
import AppConfirmDialog from '../../../../Admin/resources/js/components/AppConfirmDialog.vue';
import ExtensionOperationPlan from '../../../../Admin/resources/js/components/ExtensionOperationPlan.vue';
import ExtensionOperationStatus from '../../../../Admin/resources/js/components/ExtensionOperationStatus.vue';
import DistributionInventory from '../../../../Admin/resources/js/components/DistributionInventory.vue';
import { useExtensionOperation } from '../../../../Admin/resources/js/support/useExtensionOperation.js';
import { requestAdmin } from '../../../../Admin/resources/js/support/adminApi.js';

const props = defineProps({ user: { type: Object, default: null } });
const endpoint = '/admin/settings/themes';
const themes = ref([]);
const selectedId = ref('');
const model = ref({});
const status = ref(null);
const pending = ref(false);
const loading = ref(true);
const notice = ref('');
const error = ref('');
const conflict = ref(false);
const action = ref('');
const passwordOpen = ref(false);
const password = ref('');
const passwordError = ref('');
const restoreRevision = ref('');
const trigger = ref(null);
const pagePicker = shallowRef(null);
const activationPlan = ref(null);
const lifecycleStatus = useExtensionOperation();
const { operation: lifecycleOperation, unknown: lifecycleUnknown, id: operationId } = lifecycleStatus;
const selected = computed(() => themes.value.find((theme) => theme.id === selectedId.value));
const privileged = computed(() => props.user?.roles?.includes('admin') ?? false);
const canEdit = computed(() => privileged.value || !!props.user?.permissions?.includes('themes.settings.update'));
const available = computed(() => selected.value?.status === 'available');
const system = computed(() => themes.value.find((theme) => theme.system));
const signedActivation = computed(() => status.value?.activationPlan && ['activate', 'system'].includes(action.value));

function select(theme) {
  pagePicker.value = null;
  if (!theme) return;
  selectedId.value = theme.id;
  model.value = { ...theme.settings };
  restoreRevision.value = '';
}

async function load() {
  pagePicker.value = null;
  loading.value = true;
  error.value = '';
  conflict.value = false;
  try {
    const response = await requestAdmin(endpoint + '/data');
    if (!response.ok) throw new Error(response.payload.message);
    status.value = response.payload;
    if (status.value.activationPlan) lifecycleStatus.resume();
    themes.value = response.payload.themes;
    select(selected.value ?? themes.value.find((theme) => theme.active) ?? themes.value[0]);
  } catch (failure) {
    error.value = failure.message || t('theme.unavailable');
  } finally {
    loading.value = false;
  }
}

function payload(theme) {
  const body = new FormData();
  body.set('id', theme.id);
  body.set('version', theme.version);
  body.set('digest', theme.digest);
  body.set('generation', status.value.generation);
  body.set('revision', String(status.value.revision));
  body.set('settings_revision', String(theme.settingsRevision));
  body.set('_token', status.value.csrfToken);
  return body;
}

function ask(operation, event) {
  trigger.value = event?.currentTarget || document.activeElement;
  activationPlan.value = null;
  action.value = operation;
}

async function previewActivation() {
  const theme = action.value === 'system' ? system.value : selected.value;
  if (!theme || pending.value) return;
  const plannedAction = action.value;
  const generation = status.value.generation;
  const current = () => action.value === plannedAction && status.value?.generation === generation
    && (plannedAction === 'system' ? system.value : selected.value) === theme;
  const params = new URLSearchParams({ id: theme.id, version: theme.version, digest: theme.digest, generation: status.value.generation });
  pending.value = true;
  error.value = '';
  try {
    const response = await requestAdmin(endpoint + '/activation-plan?' + params, { cache: 'no-store', signal: AbortSignal.timeout(6000) });
    if (!current()) return;
    if (response.code === 'recent_confirmation_required') {
      passwordOpen.value = true;
    } else if (response.ok) {
      activationPlan.value = response.payload;
    } else {
      error.value = response.payload.message;
    }
  } catch (failure) {
    if (current()) error.value = failure.message || t('theme.unavailable');
  } finally {
    pending.value = false;
  }
}

function previewDistribution(row, event) {
  if (!status.value?.activationPlan || row.action !== 'activate') return;
  const theme = themes.value.find((value) => value.id === row.id && value.version === row.version && value.digest === row.treeSha256);
  if (!theme || theme.status !== 'available') return;
  select(theme);
  ask('activate', event);
}

async function write(operation) {
  const theme = operation === 'system' ? system.value : selected.value;
  if (!theme || pending.value) return;
  pending.value = true;
  error.value = '';
  notice.value = '';
  conflict.value = false;
  try {
    const body = payload(theme);
    if (operation === 'save') body.set('settings', JSON.stringify(model.value));
    if (operation === 'restore') body.set('restore_revision', String(restoreRevision.value));
    if (signedActivation.value) {
      const confirmation = activationPlan.value?.confirmation;
      if (!confirmation) return;
      body.set('confirmation', confirmation.token);
      const result = await lifecycleStatus.submit(endpoint + '/activate', body, confirmation.operationId);
      activationPlan.value = null;
      if (!result.ok && !lifecycleUnknown.value) {
        error.value = result.message;
        conflict.value = Boolean(result.stale);
        return;
      }
      action.value = '';
      await load();
      if (operation === 'system') select(system.value);
      return;
    }
    const response = await requestAdmin(endpoint + '/' + (operation === 'system' ? 'activate' : operation), {
      method: 'POST', body,
    });
    if (!response.ok) {
      if (response.code === 'recent_confirmation_required') {
        passwordOpen.value = true;
        return;
      }
      conflict.value = response.status === 409;
      throw new Error(response.code === 'theme_settings_invalid' ? t('theme.invalid_settings') : response.payload.message);
    }
    action.value = '';
    notice.value = t('theme.saved');
    await load();
    if (operation === 'system') select(system.value);
  } catch (failure) {
    error.value = failure.message || t('theme.unavailable');
    action.value = '';
  } finally {
    pending.value = false;
  }
}

async function confirmPassword() {
  const body = new FormData();
  body.set('password', password.value);
  password.value = '';
  pending.value = true;
  passwordError.value = '';
  try {
    const response = await requestAdmin('/admin/confirm-password', { method: 'POST', body });
    if (!response.ok) throw new Error(response.payload.message);
    passwordOpen.value = false;
    notice.value = t('ui.password_confirmed');
  } catch (failure) {
    passwordError.value = failure.message;
  } finally {
    pending.value = false;
  }
}

function change(field, value) {
  model.value[field.key] = field.type === 'integer' ? (value === '' ? null : Number(value)) : value;
}

function closePagePicker() {
  const button = pagePicker.value?.trigger;
  pagePicker.value = null;
  void nextTick(() => button?.focus());
}

function choosePublishedPage(path) {
  if (!pagePicker.value || !canEdit.value || pending.value || loading.value) return;
  change(pagePicker.value.field, path);
  closePagePicker();
}

function formTrigger() {
  return trigger.value;
}

onMounted(load);
</script>

<template>
  <section class="theme-screen" :aria-busy="loading || pending">
    <DistributionInventory scope="theme" local-actions @preview="previewDistribution" />
    <ExtensionOperationStatus v-if="status?.activationPlan && (!lifecycleOperation || lifecycleOperation.kind === 'theme')"
      :operation="lifecycleOperation" :unknown="lifecycleUnknown" :operation-id="operationId" @refresh="lifecycleStatus.refresh()" />
    <p v-if="loading" role="status">{{ t('theme.loading') }}</p>
    <CmAlert v-if="error" tone="danger" role="alert">
      {{ error }}
      <CmButton v-if="conflict || !status" type="button" variant="secondary" @click="load">
        {{ t('ui.reload_latest_version') }}
      </CmButton>
    </CmAlert>
    <p v-if="notice" role="status">{{ notice }}</p>
    <p v-if="!loading && !error && themes.length === 0">{{ t('theme.empty') }}</p>

    <CmCard v-if="themes.length">
      <div class="theme-picker">
        <label for="annabel-theme-picker">{{ t('theme.themes') }}</label>
        <select id="annabel-theme-picker" :value="selectedId" :disabled="pending" @change="select(themes.find((theme) => theme.id === $event.target.value))">
          <option v-for="theme in themes" :key="theme.id" :value="theme.id">
            {{ theme.metadata.name }} · {{ theme.version }} · {{ t('theme.' + theme.status) }}{{ theme.active ? ' · ' + t('theme.active') : '' }}
          </option>
        </select>
      </div>
      <div v-if="selected" class="theme-details">
        <img v-if="selected.image" :src="selected.image" alt="" loading="lazy">
        <h2>{{ selected.metadata.name }}</h2>
        <p>{{ selected.id }} · {{ selected.version }}</p>
        <p v-if="selected.metadata.description">{{ selected.metadata.description }}</p>
        <p v-if="selected.metadata.author || selected.metadata.license">{{ [selected.metadata.author, selected.metadata.license].filter(Boolean).join(' · ') }}</p>
        <p>{{ t('theme.' + selected.status) }} <strong v-if="selected.active">{{ t('theme.active') }}</strong></p>
        <p v-if="selected.structuredContent === false" role="status">{{ t('component.theme_plain') }}</p>
        <div v-if="privileged" class="theme-actions">
          <CmButton v-if="!selected.active" type="button" :disabled="!available || pending" @click="ask('activate', $event)">{{ t('theme.activate') }}</CmButton>
          <CmButton v-if="system && !system.active" type="button" variant="secondary" :disabled="system.status !== 'available' || pending" @click="ask('system', $event)">
            {{ t('theme.system') }}
          </CmButton>
          <CmButton type="button" variant="secondary" @click="ask('password', $event); passwordOpen = true">{{ t('ui.confirm_your_password') }}</CmButton>
        </div>
      </div>
    </CmCard>

    <CmCard v-if="available && selected?.schema.length">
      <form class="theme-form" @submit.prevent="write('save')">
        <h2>{{ t('theme.settings') }}</h2>
        <AppField v-for="field in selected.schema" :key="field.key" :label="field.label">
          <template #default="{ controlId, describedBy }">
            <CmSwitch v-if="field.type === 'boolean'" :id="controlId" :model-value="model[field.key]"
              :aria-describedby="describedBy" :disabled="pending || !canEdit" @update:model-value="change(field, $event)" />
            <CmSelect v-else-if="field.type === 'enum'" :id="controlId" :model-value="model[field.key]"
              :options="field.values.map((value) => ({ value, label: translateLabel(value) }))"
              :aria-describedby="describedBy" :disabled="pending || !canEdit" @update:model-value="change(field, $event)" />
            <textarea v-else-if="field.multiline" :id="controlId" :value="model[field.key]" :maxlength="field.maxLength"
              :aria-describedby="describedBy" :disabled="pending || !canEdit" @input="change(field, $event.target.value)" />
            <CmInput v-else :id="controlId" :model-value="String(model[field.key] ?? '')"
              :type="field.type === 'integer' ? 'number' : 'text'" :maxlength="field.maxLength || undefined" :min="field.min" :max="field.max"
              :aria-describedby="describedBy" :disabled="pending || !canEdit" @update:model-value="change(field, $event)" />
            <CmButton v-if="canEdit && field.type === 'url' && field.allowed === 'same-origin'" class="theme-page-link-picker"
              type="button" size="sm" variant="secondary" :disabled="loading || pending" aria-haspopup="dialog"
              :aria-label="t('theme.choose_published_page_for_field', { field: field.label })"
              @click="pagePicker = { field, trigger: $event.currentTarget }">
              {{ t('theme.choose_published_page') }}
            </CmButton>
          </template>
        </AppField>
        <div v-if="canEdit" class="theme-actions">
          <CmButton type="submit" :loading="pending">{{ t('ui.save_settings') }}</CmButton>
          <CmButton type="button" variant="secondary" :disabled="pending" @click="ask('reset', $event)">{{ t('theme.reset') }}</CmButton>
        </div>
      </form>
      <div v-if="canEdit && selected.settingsRevision > 1" class="theme-form">
        <AppField :label="t('theme.restore_revision')">
          <template #default="{ controlId }">
            <CmInput :id="controlId" v-model="restoreRevision" type="number" min="1" :max="selected.settingsRevision - 1" />
          </template>
        </AppField>
        <CmButton type="button" variant="secondary" :disabled="pending || !Number.isSafeInteger(Number(restoreRevision)) || Number(restoreRevision) < 1 || Number(restoreRevision) >= selected.settingsRevision" @click="ask('restore', $event)">
          {{ t('theme.restore') }}
        </CmButton>
      </div>
    </CmCard>

    <CmCard v-if="privileged && status">
      <h2>{{ t('theme.preview') }}</h2>
      <p v-if="!status.previewEnabled">{{ t('theme.preview_disabled') }}</p>
      <form v-else-if="available && selected" :action="endpoint + '/preview'" method="post" target="_blank" rel="noopener">
        <input type="hidden" name="_token" :value="status.csrfToken">
        <input type="hidden" name="id" :value="selected.id">
        <input type="hidden" name="version" :value="selected.version">
        <input type="hidden" name="digest" :value="selected.digest">
        <input type="hidden" name="generation" :value="status.generation">
        <input type="hidden" name="settings_revision" :value="selected.settingsRevision">
        <input type="hidden" name="settings" :value="JSON.stringify(model)">
        <CmButton type="submit" variant="secondary" :disabled="pending">{{ t('theme.preview_open') }}</CmButton>
      </form>
    </CmCard>

    <PublishedPagePicker v-if="pagePicker && canEdit" @choose="choosePublishedPage" @close="closePagePicker" />
    <AppConfirmDialog :open="!!action && !passwordOpen && action !== 'password'" :title="t('theme.' + action)"
      :return-focus="formTrigger" :disabled="pending || (signedActivation && !activationPlan?.confirmation)" :loading="pending" :close-on-confirm="false"
      :wrap-content="signedActivation"
      @update:open="!$event && (action = '')" @confirm="write(action)">
      <template v-if="signedActivation">
        <CmButton type="button" variant="secondary" :disabled="pending" @click="previewActivation">{{ t('operation.prepare') }}</CmButton>
        <ExtensionOperationPlan v-if="activationPlan" :plan="activationPlan.plan" />
        <CmAlert v-if="error" tone="danger" role="alert">{{ error }}</CmAlert>
      </template>
    </AppConfirmDialog>
    <AppConfirmDialog :open="passwordOpen" :title="t('ui.confirm_your_password')" :return-focus="formTrigger"
      :disabled="!password || pending" :loading="pending" :close-on-confirm="false" confirm-variant="primary"
      @update:open="!$event && (passwordOpen = false)" @confirm="confirmPassword">
      <label for="theme-confirm-password">{{ t('ui.current_password') }}</label>
      <CmInput id="theme-confirm-password" v-model="password" type="password" autocomplete="current-password" />
      <p v-if="passwordError" role="alert">{{ passwordError }}</p>
    </AppConfirmDialog>
  </section>
</template>

<style scoped>
.theme-screen, .theme-form, .theme-picker {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--cm-space-4);
  min-width: 0;
}

.theme-screen {
  overflow-wrap: anywhere;
}

.theme-picker select, .theme-form textarea {
  font: inherit;
  color: inherit;
  background: var(--cm-color-background-canvas);
  box-sizing: border-box;
  min-width: 0;
  width: 100%;
}

.theme-screen :deep(button) {
  max-inline-size: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
}

.theme-details img {
  display: block;
  max-width: 100%;
  height: auto;
  margin-block: var(--cm-space-3);
}

.theme-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--cm-space-2);
}

.theme-page-link-picker { margin-block-start: var(--cm-space-2); }
</style>
