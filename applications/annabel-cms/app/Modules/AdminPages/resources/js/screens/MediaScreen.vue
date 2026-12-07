<script setup>
import { computed, nextTick, ref, shallowRef } from 'vue';
import { CmAlert, CmButton, CmCard, CmDialog, CmInput } from '@codemonster-ru/ui-vue';
import { boot } from '../../../../../resources/js/boot.js';
import { t } from '../../../../../resources/js/i18n.js';
import AppField from '../../../../../resources/js/components/AppField.vue';
import AppConfirmDialog from '../../../../Admin/resources/js/components/AppConfirmDialog.vue';
import { requestAdmin } from '../../../../Admin/resources/js/support/adminApi.js';
import { firstError, focusFormError } from '../../../../Admin/resources/js/support/errors.js';
import MediaBrowser from '../components/MediaBrowser.vue';

const props = defineProps({ user: { type: Object, default: null } });
const can = (permission) => props.user?.roles?.includes('admin') || props.user?.permissions?.includes(permission);
const browser = ref(null);
const screen = ref(null);
const uploadForm = ref(null);
const metadataForm = ref(null);
const file = shallowRef(null);
const uploadAlt = ref('');
const editAlt = ref('');
const editing = ref(null);
const deleting = ref(null);
const csrfToken = ref(boot.csrfToken || '');
const busy = ref(false);
const error = ref('');
const fieldErrors = ref({});
const notice = ref('');
let actionTrigger;
const fileIsImage = computed(() => /\.(?:png|jpe?g|webp)$/i.test(file.value?.name || ''));
const uploadFieldErrors = computed(() => editing.value || deleting.value ? {} : fieldErrors.value);
const errors = {
  media_in_use: 'media.in_use',
  media_invalid_alt: 'media.invalid_alt',
  media_invalid_image: 'media.invalid_image',
  media_invalid_name: 'media.invalid_name',
  media_invalid_size: 'media.invalid_size',
  media_invalid_upload: 'media.invalid_upload',
  media_unsupported_type: 'media.unsupported_type',
  revision_conflict: 'media.revision_conflict',
};

function clearErrors() {
  error.value = '';
  fieldErrors.value = {};
}

function clearAltError() {
  delete fieldErrors.value.alt;
}

function fileChanged(event) {
  file.value = event.target.files?.[0] ?? null;
  uploadAlt.value = '';
  clearErrors();
  notice.value = '';
}

function chooseEdit(item, event) {
  actionTrigger = event.currentTarget;
  editing.value = item;
  editAlt.value = item.alt;
  clearErrors();
  notice.value = '';
}

function chooseDelete(item, event) {
  actionTrigger = event.currentTarget;
  deleting.value = item;
  clearErrors();
  notice.value = '';
}

function closeDialog(kind, focus = true) {
  const target = kind === 'edit' ? editing : deleting;
  target.value = null;
  clearErrors();
  if (focus) restoreFocus();
}

function restoreFocus() {
  const id = actionTrigger?.id;
  void nextTick(() => (id && document.getElementById(id) || screen.value)?.focus());
}

async function submit(path, body, done, form = null) {
  if (busy.value) return;
  busy.value = true;
  clearErrors();
  notice.value = '';
  body.set('_token', csrfToken.value);
  const returnToFile = Boolean(editing.value || deleting.value);
  let saved = false;

  try {
    const response = await requestAdmin(path, { method: 'POST', body });
    if (!response.ok) {
      if (form && response.status === 422) {
        fieldErrors.value = response.payload.errors ?? {};
        if (firstError(fieldErrors, 'alt') || (form === uploadForm.value && firstError(fieldErrors, 'file'))) return;
      }
      if (form && form === uploadForm.value && response.status === 413) {
        fieldErrors.value = { file: [t('media.invalid_size')] };
        return;
      }
      if (response.code === 'revision_conflict' || response.status === 404) await browser.value.load();
      const key = errors[response.code];
      throw new Error(key ? t(key) : response.payload.message || t('media.action_failed'));
    }

    await done();
    saved = true;
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('media.action_failed');
  } finally {
    busy.value = false;
    if (!saved && form) void focusFormError(form);
    if (saved && returnToFile) restoreFocus();
  }
}

function upload(event) {
  if (!file.value || !can('media.upload')) return;
  const form = event.currentTarget;
  if (file.value.size > 2 * 1024 * 1024) {
    clearErrors();
    notice.value = '';
    fieldErrors.value = { file: [t('media.invalid_size')] };
    void focusFormError(form);
    return;
  }

  const body = new FormData();
  body.set('file', file.value);
  if (fileIsImage.value) body.set('alt', uploadAlt.value);
  return submit('/admin/media/upload', body, async () => {
    form.reset();
    file.value = null;
    uploadAlt.value = '';
    notice.value = t('media.uploaded');
    await browser.value.resetSearch();
  }, form);
}

function saveMetadata() {
  if (!editing.value || !can('media.update')) return;
  const { id, revision } = editing.value;
  const body = new FormData();
  body.set('alt', editAlt.value);
  body.set('revision', String(revision));
  return submit(`/admin/media/${id}/metadata`, body, async () => {
    closeDialog('edit', false);
    notice.value = t('media.saved');
    await browser.value.load();
  }, metadataForm.value);
}

function removeFile() {
  if (!deleting.value || !can('media.delete')) return;
  const { id, revision } = deleting.value;
  const body = new FormData();
  body.set('revision', String(revision));
  return submit(`/admin/media/${id}/delete`, body, async () => {
    deleting.value = null;
    notice.value = t('media.deleted');
    await browser.value.load();
  });
}
</script>

<template>
  <div ref="screen" class="media-screen" tabindex="-1">
    <CmAlert v-if="notice" tone="success" role="status">{{ notice }}</CmAlert>
    <CmCard v-if="can('media.upload')">
      <form ref="uploadForm" class="media-screen__form" @submit.prevent="upload">
        <h2>{{ t('media.upload') }}</h2>
        <AppField :label="t('media.file')" :description="t('media.allowed_files')"
          :error="firstError(uploadFieldErrors, 'file')" required>
          <template #default="{ controlId, describedBy, invalid }">
            <input :id="controlId" type="file" required :disabled="busy" :aria-describedby="describedBy" :aria-invalid="invalid"
              accept=".jpg,.jpeg,.png,.webp,.pdf,.txt" @change="fileChanged">
          </template>
        </AppField>
        <AppField v-if="fileIsImage" :label="t('media.alt')" :description="t('media.alt_hint')" :error="firstError(uploadFieldErrors, 'alt')">
          <template #default="{ controlId, describedBy, invalid }">
            <CmInput :id="controlId" v-model="uploadAlt" maxlength="255" :aria-describedby="describedBy" :invalid="invalid"
              :disabled="busy" @update:model-value="clearAltError" />
          </template>
        </AppField>
        <p v-if="error && !editing && !deleting" class="media-screen__error" role="alert" tabindex="-1">{{ error }}</p>
        <CmButton type="submit" :loading="busy && !editing && !deleting" :disabled="busy || !file">{{ t('media.upload_submit') }}</CmButton>
      </form>
    </CmCard>

    <CmCard>
      <MediaBrowser ref="browser" details :disabled="busy" @csrf-token="csrfToken = $event">
        <template #actions="{ item, image, previewUrl }">
          <a :href="previewUrl" :aria-label="t(image ? 'media.preview_named' : 'media.download_named', { name: item.name })"
            :target="image ? '_blank' : undefined" rel="noopener">{{ t(image ? 'media.preview' : 'media.download') }}</a>
          <CmButton v-if="image && can('media.update')" :id="`media-edit-${item.id}`" type="button" size="sm" variant="secondary" :disabled="busy"
            :aria-label="t('media.edit_alt_named', { name: item.name })" @click="chooseEdit(item, $event)">
            {{ t('media.edit_alt') }}
          </CmButton>
          <CmButton v-if="can('media.delete')" :id="`media-delete-${item.id}`" type="button" size="sm" variant="secondary" :disabled="busy"
            :aria-label="t('media.delete_named', { name: item.name })" @click="chooseDelete(item, $event)">
            {{ t('ui.delete') }}
          </CmButton>
        </template>
      </MediaBrowser>
    </CmCard>

    <CmDialog id="media-edit-alt-dialog" :open="Boolean(editing)" :title="t('media.edit_alt')" :description="editing?.name || ''"
      :close-label="t('ui.close')" :dismissible="!busy" @update:open="!$event && !busy && closeDialog('edit')">
      <form v-if="editing" ref="metadataForm" class="media-screen__form" @submit.prevent="saveMetadata">
        <AppField :label="t('media.alt')" :description="t('media.alt_hint')" :error="firstError(fieldErrors, 'alt')">
          <template #default="{ controlId, describedBy, invalid }">
            <CmInput :id="controlId" v-model="editAlt" maxlength="255" :aria-describedby="describedBy" :invalid="invalid"
              :disabled="busy" @update:model-value="clearAltError" />
          </template>
        </AppField>
        <p v-if="error" class="media-screen__error" role="alert" tabindex="-1">{{ error }}</p>
        <div class="media-screen__actions">
          <CmButton type="button" variant="secondary" :disabled="busy" @click="closeDialog('edit')">{{ t('ui.cancel') }}</CmButton>
          <CmButton type="submit" :loading="busy" :disabled="busy || editAlt === editing.alt">{{ t('media.save') }}</CmButton>
        </div>
      </form>
    </CmDialog>

    <AppConfirmDialog :open="Boolean(deleting)" :title="t('media.delete_title')"
      :description="deleting ? t('media.delete_body', { name: deleting.name }) : ''" :confirm-label="t('ui.delete')"
      :loading="busy && Boolean(deleting)" :close-on-confirm="false" :return-focus="() => actionTrigger" wrap-content
      @confirm="removeFile" @update:open="!$event && !busy && closeDialog('delete')">
      <p v-if="deleting && error" class="media-screen__error" role="alert">{{ error }}</p>
    </AppConfirmDialog>
  </div>
</template>

<style scoped>
.media-screen, .media-screen__form { display: grid; min-width: 0; gap: var(--cm-space-4); overflow-wrap: anywhere; }
.media-screen__form { justify-items: start; }
.media-screen__form :deep(.cm-field), .media-screen__form input { min-width: 0; max-width: 100%; }
.media-screen__form h2, .media-screen__error { margin: 0; }
.media-screen__error { color: var(--cm-color-status-danger-subtle-foreground); }
.media-screen__actions { display: flex; flex-wrap: wrap; gap: var(--cm-space-2); }
</style>
