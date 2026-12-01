<script setup>
import { nextTick, onMounted, onScopeDispose, ref } from 'vue';
import { CmButton, CmCheckbox, CmInput, CmSelect, CmTextarea } from '@codemonster-ru/ui-vue';
import AppField from '../../../../../resources/js/components/AppField.vue';
import { boot } from '../../../../../resources/js/boot.js';
import { t } from '../../../../../resources/js/i18n.js';
import AppFormLayout from '../components/AppFormLayout.vue';
import { requestAdmin, useLatestAdminRead } from '../support/adminApi.js';
import { useUnsavedChanges } from '../support/useUnsavedChanges.js';

const descriptor = boot.moduleSettings;
const form = ref(null);
const values = ref({});
const revision = ref(null);
const errors = ref({});
const message = ref('');
const notice = ref('');
const loading = ref(false);
const saving = ref(false);
const conflict = ref(false);
const startRead = useLatestAdminRead();
const write = new AbortController();
onScopeDispose(() => write.abort());

const { markSaved, allowDiscard } = useUnsavedChanges(
  () => values.value,
  () => Boolean(descriptor?.write && revision.value),
  () => t('ui.discard_unsaved_changes'),
);

function apply(payload) {
  revision.value = payload.revision;
  values.value = { ...payload.values };
  markSaved();
}

async function load() {
  if (!descriptor || saving.value || !allowDiscard()) return;
  const read = startRead();
  loading.value = true;
  message.value = '';
  notice.value = '';
  try {
    const response = await read.request(descriptor.read, { moduleSettings: true });
    if (!read.current()) return;
    if (!response.ok) throw new Error(response.payload.message);
    apply(response.payload);
    errors.value = {};
    conflict.value = false;
  } catch (failure) {
    if (read.current()) message.value = failure?.message || t('ui.the_server_returned_an_invalid_response');
  } finally {
    if (read.current()) loading.value = false;
  }
}

function normalize() {
  const payload = { ...values.value };
  for (const field of descriptor.fields) {
    const value = payload[field.key];
    if (field.type === 'integer') {
      const integer = /^-?(?:0|[1-9][0-9]*)$/.test(String(value)) ? Number(value) : NaN;
      if (!Number.isSafeInteger(integer) || integer < field.min || integer > field.max) {
        errors.value[field.key] = [t('validation.invalid')];
        continue;
      }
      payload[field.key] = integer;
    }
    if (field.max_bytes && new TextEncoder().encode(value).length > field.max_bytes) {
      errors.value[field.key] = [t('validation.invalid')];
    }
  }
  return payload;
}

async function focusError() {
  await nextTick();
  const key = Object.keys(errors.value)[0];
  if (key) document.getElementById('module-setting-' + key)?.focus();
  else form.value?.querySelector('[role="alert"]')?.focus();
}

async function save() {
  if (!descriptor.write || loading.value || saving.value || conflict.value || revision.value === null) return;
  message.value = '';
  notice.value = '';
  errors.value = {};
  const payload = normalize();
  if (Object.keys(errors.value).length) {
    await focusError();
    return;
  }

  saving.value = true;
  try {
    const response = await requestAdmin(descriptor.write, {
      moduleSettings: true, method: 'POST', signal: write.signal,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ expected_revision: revision.value, values: payload }),
    });
    if (write.signal.aborted) return;
    if (!response.ok) {
      errors.value = response.payload.errors || {};
      conflict.value = response.status === 409;
      message.value = response.payload.message || t('ui.the_server_returned_an_invalid_response');
    } else {
      apply(response.payload);
      notice.value = t('ui.site_settings_updated_successfully');
    }
  } catch (failure) {
    if (!write.signal.aborted) message.value = failure?.message || t('ui.the_server_returned_an_invalid_response');
  } finally {
    if (!write.signal.aborted) saving.value = false;
  }
  if (!write.signal.aborted && message.value) await focusError();
}

onMounted(load);
</script>

<template>
  <form ref="form" novalidate @submit.prevent="save">
    <p v-if="loading" role="status">{{ t('ui.loading_2') }}</p>
    <p v-if="notice" role="status">{{ notice }}</p>
    <p v-if="message" role="alert" tabindex="-1">{{ message }}</p>
    <p v-if="!descriptor" role="alert">{{ t('ui.the_server_returned_an_invalid_response') }}</p>
    <AppFormLayout v-if="descriptor && revision !== null" mode="responsive">
      <AppField v-for="field in descriptor.fields" :key="field.key" :control-id="'module-setting-' + field.key"
        :label="field.label" :error="errors[field.key]?.[0]">
        <template #default="{ controlId, describedBy, invalid }">
          <CmCheckbox v-if="field.type === 'boolean'" :id="controlId" v-model="values[field.key]" :aria-describedby="describedBy"
            :aria-invalid="invalid || undefined" :disabled="loading || saving || !descriptor.write" />
          <CmTextarea v-else-if="field.type === 'multiline'" :id="controlId" v-model="values[field.key]" :rows="4"
            :aria-describedby="describedBy" :invalid="invalid" :disabled="loading || saving || !descriptor.write" />
          <CmSelect v-else-if="field.type === 'enum'" :id="controlId" v-model="values[field.key]" :options="field.options"
            :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :disabled="loading || saving || !descriptor.write" />
          <CmInput v-else :id="controlId" :model-value="String(values[field.key])" :type="field.type === 'integer' ? 'number' : 'text'"
            :min="field.min" :max="field.max" :aria-describedby="describedBy" :invalid="invalid"
            :disabled="loading || saving || !descriptor.write" @update:model-value="values[field.key] = $event" />
        </template>
      </AppField>
    </AppFormLayout>
    <CmButton v-if="descriptor?.write && revision !== null" class="module-settings-action"
      type="submit" :loading="saving" :disabled="loading || saving || conflict">
      {{ t('ui.save_settings') }}
    </CmButton>
    <CmButton v-if="descriptor && (conflict || (message && revision === null))" class="module-settings-action"
      variant="secondary" type="button" :disabled="loading || saving" @click="load">
      {{ t('ui.reload_latest_version') }}
    </CmButton>
  </form>
</template>

<style scoped>
.module-settings-action {
  min-inline-size: 0;
  max-inline-size: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
}
</style>
