<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { useUnsavedChanges } from '../../../../Admin/resources/js/support/useUnsavedChanges.js';
import { focusFormError } from '../../../../Admin/resources/js/support/errors.js';
import { requestAdmin } from '../../../../Admin/resources/js/support/adminApi.js';
import { onMounted, ref } from 'vue';
import { CmAlert } from '@codemonster-ru/ui-vue';
import { CmButton } from '@codemonster-ru/ui-vue';
import { CmCard } from '@codemonster-ru/ui-vue';
import CmField from '../../../../../resources/js/components/AppField.vue';
import AppFormLayout from '../../../../Admin/resources/js/components/AppFormLayout.vue';
import { CmInput, CmSelect } from '@codemonster-ru/ui-vue';

const props = defineProps({ user: { type: Object, default: null } });
const canUpdate = () => props.user?.roles?.includes('admin') || props.user?.permissions?.includes('settings.update');

const settings = ref({
  site_name: '',
  locale: '',
  timezone: '',
  date_format: '',
  time_format: '',
  revision: null,
});
const calendarOptions = ref({ timezones: [], date_formats: [], time_formats: [] });
const formatFields = [
  {
    field: 'date_format',
    options: 'date_formats',
    label: t('ui.site_date_format'),
    samples: { 'Y-m-d': '2026-12-31', 'd.m.Y': '31.12.2026', 'd/m/Y': '31/12/2026', 'm/d/Y': '12/31/2026' },
  },
  {
    field: 'time_format',
    options: 'time_formats',
    label: t('ui.site_time_format'),
    samples: { 'H:i': '17:30', 'g:i A': '5:30 PM' },
  },
];
const csrfToken = ref('');
const conflict = ref(false);
const loading = ref(true);
const saving = ref(false);
const error = ref('');
const success = ref('');
const errors = ref({});

const draft = useUnsavedChanges(() => settings.value, canUpdate, () => t('ui.discard_unsaved_changes'));

function firstError(field) {
  const messages = errors.value[field];

  return Array.isArray(messages) && messages.length > 0 ? messages[0] : '';
}

async function loadSettings() {
  loading.value = true;
  error.value = '';

  try {
    const response = await requestAdmin('/admin/settings/general/data');
    const payload = response.payload;

    if (!response.ok) {
      throw new Error(payload.message || t('error.unable_to_load_site_settings'));
    }

    settings.value = { ...settings.value, ...payload.settings };
    calendarOptions.value = payload.calendar_options;
    csrfToken.value = payload.csrf_token || '';
    draft.markSaved();
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_site_settings');
  } finally {
    loading.value = false;
  }
}

async function saveSettings() {
  if (loading.value || saving.value || !settings.value.revision || !canUpdate()) {
    return;
  }

  saving.value = true;
  error.value = '';
  success.value = '';
  conflict.value = false;
  errors.value = {};

  const body = new FormData();
  body.append('_token', csrfToken.value);

  for (const field of ['site_name', 'locale', 'timezone', 'date_format', 'time_format', 'revision']) {
    body.append(field, String(settings.value[field]));
  }

  try {
    const response = await requestAdmin('/admin/settings/general/data', {
      method: 'POST', body,
    });
    const payload = response.payload;

    if (!response.ok) {
      conflict.value = response.code === 'revision_conflict';
      if (response.status === 422) {
        errors.value = payload.errors || {};
        void focusFormError(document.getElementById('site-settings-form'));
      }

      throw new Error(payload.message || t('error.unable_to_save_site_settings'));
    }

    settings.value = { ...settings.value, ...payload.settings };
    draft.markSaved();
    success.value = payload.message || t('ui.site_settings_updated_successfully');
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_save_site_settings');
  } finally {
    saving.value = false;
  }
}

function reloadSettings() {
  if (!draft.allowDiscard()) return;
  conflict.value = false;
  void loadSettings();
}

onMounted(loadSettings);
</script>

<template>
  <Teleport v-if="canUpdate()" to="#admin-page-actions">
    <CmButton
      type="submit"
      form="site-settings-form"
      :loading="saving"
      :disabled="loading || !settings.revision"
    >
      {{ saving ? t('ui.saving') : t('ui.save_settings') }}
    </CmButton>
  </Teleport>

  <form id="site-settings-form" class="site-settings-form" novalidate @submit.prevent="saveSettings">
    <CmCard>
      <AppFormLayout mode="responsive" label-width="minmax(14rem, 25%)">
        <CmAlert v-if="error" tone="danger" :title="t('ui.site_settings')">
          {{ error }}
          <CmButton v-if="conflict || !settings.revision" variant="secondary" @click="reloadSettings">{{ t('ui.reload_latest_version') }}</CmButton>
        </CmAlert>
        <CmAlert v-if="success" tone="success" :title="t('ui.site_settings')">
          {{ success }}
        </CmAlert>

        <CmField :label="t('ui.site_name')" :error="firstError('site_name')" required>
          <template #default="{ controlId, describedBy, invalid }">
            <CmInput
              :id="controlId"
              v-model="settings.site_name"
              :aria-describedby="describedBy"
              :invalid="invalid"
              :disabled="loading || !settings.revision || !canUpdate()"
              required
            />
          </template>
        </CmField>

        <CmField :label="t('ui.locale')" :description="t('ui.a_language_tag_such_as_en_or_en')" :error="firstError('locale')" required>
          <template #default="{ controlId, describedBy, invalid }">
            <CmInput
              :id="controlId"
              v-model="settings.locale"
              :aria-describedby="describedBy"
              :invalid="invalid"
              :disabled="loading || !settings.revision || !canUpdate()"
              required
            />
          </template>
        </CmField>

        <CmField :label="t('ui.site_timezone')" :error="firstError('timezone')" required>
          <template #default="{ controlId, describedBy, invalid }">
            <CmInput
              :id="controlId"
              v-model="settings.timezone"
              :list="`${controlId}-timezones`"
              :aria-describedby="describedBy"
              :invalid="invalid"
              :disabled="loading || !settings.revision || !canUpdate()"
              required
            />
            <datalist :id="`${controlId}-timezones`">
              <option v-for="timezone in calendarOptions.timezones" :key="timezone" :value="timezone" />
            </datalist>
          </template>
        </CmField>

        <CmField v-for="item in formatFields" :key="item.field" :label="item.label" :error="firstError(item.field)" required>
          <template #default="{ controlId, describedBy, invalid }">
            <CmSelect
              v-if="calendarOptions[item.options].length"
              :id="controlId"
              v-model="settings[item.field]"
              :options="calendarOptions[item.options].map((value) => ({ value, label: item.samples[value] || value }))"
              :aria-describedby="describedBy"
              :invalid="invalid"
              :disabled="loading || !settings.revision || !canUpdate()"
              required
            />
          </template>
        </CmField>
      </AppFormLayout>
    </CmCard>
  </form>
</template>
