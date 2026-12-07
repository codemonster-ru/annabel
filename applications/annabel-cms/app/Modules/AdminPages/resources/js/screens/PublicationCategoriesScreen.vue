<script setup>
import { computed, nextTick, ref, shallowRef } from 'vue';
import { CmAlert, CmButton, CmDialog, CmInput } from '@codemonster-ru/ui-vue';
import { boot } from '../../../../../resources/js/boot.js';
import { t } from '../../../../../resources/js/i18n.js';
import AppField from '../../../../../resources/js/components/AppField.vue';
import AppConfirmDialog from '../../../../Admin/resources/js/components/AppConfirmDialog.vue';
import { requestAdmin } from '../../../../Admin/resources/js/support/adminApi.js';
import { firstError, focusFormError } from '../../../../Admin/resources/js/support/errors.js';
import { useUnsavedChanges } from '../../../../Admin/resources/js/support/useUnsavedChanges.js';
import PublicationCategoryList from '../components/PublicationCategoryList.vue';

const props = defineProps({ user: { type: Object, default: null } });
const canManage = computed(() => Boolean(props.user?.roles?.includes('admin')
  || props.user?.permissions?.includes('publications.categories.manage')));
const route = '/admin/publication-categories';
const list = ref(null);
const csrfToken = ref(boot.csrfToken || '');
const editor = ref(null);
const form = ref(null);
const errors = ref({});
const formError = ref('');
const formConflict = ref(false);
const saving = ref(false);
const candidate = ref(null);
const deleteError = ref('');
const deleteConflict = ref(false);
const deleting = ref(false);
const trigger = shallowRef(null);
const success = ref('');
const draft = useUnsavedChanges(() => editor.value, () => Boolean(editor.value), () => t('ui.discard_unsaved_changes'));

function openEditor(category, event) {
  if (!canManage.value || saving.value) return;
  trigger.value = event.currentTarget;
  editor.value = category ? { id: category.id, revision: category.revision, name: category.name, slug: category.slug }
    : { id: null, name: '', slug: '' };
  errors.value = {};
  formError.value = '';
  formConflict.value = false;
  draft.markSaved();
}

function focusTrigger() {
  const element = trigger.value;
  if (element?.isConnected) element.focus();
  else list.value?.focusSearch();
}

async function closeEditor(refresh = formConflict.value) {
  if (saving.value || !draft.allowDiscard()) return;
  editor.value = null;
  if (refresh) await list.value?.load();
  await nextTick();
  focusTrigger();
}

async function save() {
  if (!canManage.value || !editor.value || saving.value || formConflict.value) return;
  saving.value = true;
  success.value = '';
  errors.value = {};
  formError.value = '';
  const { id, revision, name, slug } = editor.value;
  const body = new FormData();
  body.set('_token', csrfToken.value);
  body.set('name', name);
  body.set('slug', slug);
  if (id !== null) body.set('revision', String(revision));

  try {
    const response = await requestAdmin(route + (id === null ? '/create' : '/' + id + '/update'), {
      method: 'POST', body,
    });
    if (!response.ok) {
      if (response.status === 422) errors.value = response.payload.errors || {};
      formConflict.value = response.code === 'revision_conflict';
      throw new Error(formConflict.value ? t('publication.category_revision_conflict')
        : response.payload.message || t('publication.category_save_error'));
    }

    success.value = t('publication.category_saved');
    editor.value = null;
    await list.value?.load();
    await nextTick();
    focusTrigger();
  } catch (exception) {
    formError.value = exception instanceof Error ? exception.message : t('publication.category_save_error');
  } finally {
    saving.value = false;
    if (formError.value) void focusFormError(form.value);
  }
}

function confirmDelete(category, event) {
  if (!canManage.value || deleting.value) return;
  trigger.value = event.currentTarget;
  deleteError.value = '';
  deleteConflict.value = false;
  candidate.value = category;
}

async function closeDelete() {
  if (deleting.value) return;
  candidate.value = null;
  if (deleteConflict.value) {
    await list.value?.load();
    await nextTick();
    focusTrigger();
  }
}

async function deleteCategory() {
  if (!canManage.value || !candidate.value || deleting.value || deleteConflict.value) return;
  deleting.value = true;
  success.value = '';
  deleteError.value = '';
  const { id, revision } = candidate.value;
  const body = new FormData();
  body.set('_token', csrfToken.value);
  body.set('revision', String(revision));

  try {
    const response = await requestAdmin(route + '/' + id + '/delete', { method: 'POST', body });
    if (!response.ok) {
      deleteConflict.value = response.code === 'revision_conflict';
      const message = {
        category_in_use: t('publication.category_in_use'),
        revision_conflict: t('publication.category_revision_conflict'),
      }[response.code];
      throw new Error(message || response.payload.message || t('publication.category_delete_error'));
    }

    success.value = t('publication.category_deleted');
    candidate.value = null;
    await list.value?.load();
    await nextTick();
    focusTrigger();
  } catch (exception) {
    deleteError.value = exception instanceof Error ? exception.message : t('publication.category_delete_error');
  } finally {
    deleting.value = false;
  }
}
</script>

<template>
  <div class="publication-categories-screen">
    <Teleport v-if="canManage" to="#admin-page-actions">
      <CmButton type="button" @click="openEditor(null, $event)">{{ t('publication.new_category') }}</CmButton>
    </Teleport>
    <CmAlert v-if="success" tone="success" :title="success" />
    <PublicationCategoryList ref="list" :actions-label="canManage ? t('ui.actions') : ''" @csrf-token="csrfToken = $event">
      <template v-if="canManage" #actions="{ category }">
        <div class="publication-categories-screen__actions">
          <CmButton type="button" size="sm" variant="secondary" :aria-label="t('publication.edit_category_named', { name: category.name })"
            @click="openEditor(category, $event)">{{ t('ui.edit') }}</CmButton>
          <CmButton type="button" size="sm" variant="ghost" :aria-label="t('publication.delete_category_named', { name: category.name })"
            @click="confirmDelete(category, $event)">{{ t('ui.delete') }}</CmButton>
        </div>
      </template>
    </PublicationCategoryList>

    <CmDialog id="publication-category-editor" :open="Boolean(editor)"
      :title="t(editor?.id ? 'publication.edit_category' : 'publication.new_category')" :close-label="t('ui.close')"
      :dismissible="!saving" @update:open="!$event && closeEditor()">
      <form v-if="editor" id="publication-category-form" ref="form" class="publication-categories-screen__form"
        novalidate @submit.prevent="save">
        <p v-if="formError" role="alert" tabindex="-1" class="publication-categories-screen__error">{{ formError }}</p>
        <AppField :label="t('ui.name')" :error="firstError(errors, 'name')" required>
          <template #default="{ controlId, describedBy, invalid }">
            <CmInput :id="controlId" v-model="editor.name" :aria-describedby="describedBy" :invalid="invalid"
              :disabled="saving" required autofocus />
          </template>
        </AppField>
        <AppField :label="t('publication.category_slug')" :error="firstError(errors, 'slug')" required>
          <template #default="{ controlId, describedBy, invalid }">
            <CmInput :id="controlId" v-model="editor.slug" :aria-describedby="describedBy" :invalid="invalid"
              :disabled="saving" required />
          </template>
        </AppField>
      </form>
      <template #footer>
        <div class="publication-categories-screen__actions">
          <CmButton type="button" variant="secondary" :disabled="saving" @click="closeEditor()">
            {{ t(formConflict ? 'ui.reload_latest_version' : 'ui.cancel') }}
          </CmButton>
          <CmButton type="submit" form="publication-category-form" :loading="saving" :disabled="saving || formConflict">
            {{ t(saving ? 'ui.saving' : 'media.save') }}
          </CmButton>
        </div>
      </template>
    </CmDialog>

    <AppConfirmDialog :open="Boolean(candidate)" :return-focus="() => trigger" wrap-content
      :title="t('publication.delete_category')"
      :description="candidate ? t('publication.delete_category_body', { name: candidate.name }) : ''"
      :confirm-label="t('ui.delete')" :close-on-confirm="false" :loading="deleting" :disabled="deleting || deleteConflict"
      @update:open="!$event && closeDelete()" @confirm="deleteCategory">
      <p v-if="deleteError" role="alert" class="publication-categories-screen__error">{{ deleteError }}</p>
    </AppConfirmDialog>
  </div>
</template>

<style scoped>
.publication-categories-screen, .publication-categories-screen__form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-inline-size: 0;
  gap: var(--cm-space-3);
  overflow-wrap: anywhere;
}
.publication-categories-screen__actions { display: flex; flex-wrap: wrap; gap: var(--cm-space-2); }
.publication-categories-screen__actions :deep(.cm-button__label) { white-space: normal; overflow-wrap: anywhere; }
.publication-categories-screen__error { margin: 0; color: var(--cm-color-status-danger-subtle-foreground); overflow-wrap: anywhere; }
</style>
