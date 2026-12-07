<script setup>
import { computed, nextTick, onMounted, ref, shallowRef } from 'vue';
import { boot } from '../../../../../resources/js/boot.js';
import ComponentEditor from '../components/ComponentEditor.vue';
import PublicationFields from '../components/PublicationFields.vue';
import { t } from '../../../../../resources/js/componentI18n.js';
import { useUnsavedChanges } from '../../../../Admin/resources/js/support/useUnsavedChanges.js';
import { focusFormError } from '../../../../Admin/resources/js/support/errors.js';
import { requestAdmin, applyAdminPagination, useLatestAdminRead } from '../../../../Admin/resources/js/support/adminApi.js';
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
import AppIconButton from '../../../../Admin/resources/js/components/AppIconButton.vue';
import { CmInput } from '@codemonster-ru/ui-vue';
import AppMenuItem from '../../../../Admin/resources/js/components/AppMenuItem.vue';
import { CmTextarea } from '@codemonster-ru/ui-vue';
import { CmTabs } from '@codemonster-ru/ui-vue';
import { bars, externalLink, pencil, trash } from '@codemonster-ru/ui-icons';
import { scheduleValue } from '../../../../Admin/resources/js/support/siteCalendar.js';

const props = defineProps({ user: { type: Object, default: null } });

const columns = [
  { key: 'actions', header: t('ui.actions'), width: '1%', align: 'center', verticalAlign: 'middle' },
  { key: 'id', header: 'ID', width: '1%', align: 'center', verticalAlign: 'middle' },
  { key: 'title', header: t('ui.title'), verticalAlign: 'middle' },
  { key: 'slug', header: t('ui.slug'), verticalAlign: 'middle' },
  { key: 'is_active', header: t('ui.published'), verticalAlign: 'middle' },
  { key: 'sort_order', header: t('ui.sort_order'), verticalAlign: 'middle' },
  { key: 'created_at', header: t('ui.created'), verticalAlign: 'middle' },
  { key: 'updated_at', header: t('ui.updated'), verticalAlign: 'middle' },
];
const formTabs = [
  { value: 'general', label: t('ui.general') },
  { value: 'seo', label: 'SEO' },
];

const publicationKinds = ['article', 'news'];
const listKinds = [
  { value: '', label: t('publication.all_types') },
  { value: 'page', label: t('ui.pages') },
  { value: 'publications', label: t('publication.publications') },
  { value: 'article', label: t('publication.articles') },
  { value: 'news', label: t('publication.news') },
];
const formKinds = [
  { value: 'page', label: t('publication.page') },
  { value: 'article', label: t('publication.article') },
  { value: 'news', label: t('publication.news_item') },
];
const isPublication = (kind) => publicationKinds.includes(kind);
const emptyPublication = (kind = 'page') => ({ kind, excerpt: '', author: '', cover_media_id: '', categories: [] });
const emptyPage = (kind = 'page') => ({
  id: null,
  created_by: null,
  owner_id: null,
  updated_by: null,
  slug: '',
  title: '',
  meta_title: '',
  meta_description: '',
  content: '',
  is_active: false,
  sort_order: 1,
  active_from: '',
  active_until: '',
  publication: emptyPublication(kind),
  ...(isPublication(kind) ? { content_document: { version: 1, blocks: [] } } : {}),
});

const pages = ref([]);
const scheduleTimezone = ref('');
const scheduleDescription = computed(() => (scheduleTimezone.value
  ? t('publication.schedule_timezone', { timezone: scheduleTimezone.value })
  : t('publication.schedule_timezone_unavailable')));
const ownerOptions = ref([]);
const currentPath = typeof window !== 'undefined' ? window.location.pathname : '/admin/pages';
const requestedKind = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('kind') : '';
const listKind = ref(listKinds.some(({ value }) => value === requestedKind) ? requestedKind : '');
const page = ref(emptyPage(currentPath === '/admin/pages/create' && isPublication(requestedKind) ? requestedKind : 'page'));
const formMode = computed(() => currentPath === '/admin/pages/create' || /^\/admin\/pages\/\d+\/edit$/.test(currentPath));
const editId = computed(() => currentPath.match(/^\/admin\/pages\/(\d+)\/edit$/)?.[1] || null);
const csrfToken = ref(boot.csrfToken || '');
const definitions = ref([]);
const componentOptionsError = ref('');
const originalContent = ref('');
const originallyStructured = ref(false);
const originallyLive = ref(false);
const originalPublication = ref(null);
const previewAvailable = ref(false);
const previewOpen = ref(false);
const converting = computed(() => Boolean(editId.value && page.value.content_document && !originallyStructured.value));
const conflict = ref(false);
const visibleColumns = ref(columns.map((column) => column.key));
const preferencesSaving = ref(false);
const tablePage = ref(1);
const pageSize = ref(10);
const totalRows = ref(0);
const loading = ref(true);
const saving = ref(false);
const deleting = ref(false);
const deleteCandidate = ref(null);
const error = ref('');
const success = ref('');
const errors = ref({});
const activeTab = ref('general');
const editing = computed(() => editId.value !== null);
const can = (permission) => props.user?.roles?.includes('admin') || props.user?.permissions?.includes(permission);
const ownsPage = (value) => value?.owner_id != null && String(value.owner_id) === String(props.user?.id);
const canUpdatePage = (value) => can('pages.update') || (can('pages.update.own') && ownsPage(value));
const canDeletePage = (value) => can('pages.delete') || (can('pages.delete.own') && ownsPage(value));
const canPublishPage = (value) => can('pages.publish') || (can('pages.publish.own') && (value?.id ? ownsPage(value) : true));
const canAssignOwner = computed(() => editing.value && can('pages.assign_owner') && ownerOptions.value.length > 0);
const classificationLocked = computed(() => page.value.is_active && !canPublishPage(page.value));

function firstError(field) {
  const messages = errors.value[field];

  return Array.isArray(messages) && messages.length > 0 ? messages[0] : '';
}

function pageFromPayload(value) {
  return {
    ...emptyPage(),
    ...value,
    publication: {
      ...emptyPublication(),
      ...value?.publication,
      cover_media_id: value?.publication?.cover_media_id || '',
    },
    ...scheduleFields(value),
  };
}

function scheduleFields(value) {
  return {
    schedule_wall: value?.schedule_wall,
    stored_active_from: value?.active_from,
    stored_active_until: value?.active_until,
    active_from: value?.schedule_wall?.active_from ?? '',
    active_until: value?.schedule_wall?.active_until ?? '',
  };
}

function publicationForSave(value) {
  if (!isPublication(value.kind)) return null;
  return {
    kind: value.kind, author: value.author, excerpt: value.excerpt, cover_media_id: value.cover_media_id || null,
    category_ids: value.categories.map(({ id }) => id).sort((first, second) => first - second),
  };
}

function publicationStatus(value) {
  if (!value.is_active) return 'draft';
  const now = Date.now();
  if (Date.parse(value.stored_active_from ?? value.active_from) > now) return 'scheduled';
  if (Date.parse(value.stored_active_until ?? value.active_until) < now) return 'ended';
  return 'published';
}

const draft = useUnsavedChanges(() => page.value, () => formMode.value, () => t('ui.discard_unsaved_changes'));

const beginListRead = useLatestAdminRead();
const listFailed = ref(false);

async function loadPages() {
  const read = beginListRead();
  listFailed.value = false;
  loading.value = true;
  error.value = '';
  const query = new URLSearchParams({
    page: String(tablePage.value),
    per_page: String(pageSize.value),
  });
  if (listKind.value) query.set('kind', listKind.value);

  try {
    const response = await read.request(`/admin/pages/data?${query}`);
    if (!read.current()) return;
    const payload = response.payload;

    if (!response.ok) {
      throw new Error(payload.message || t('error.unable_to_load_pages'));
    }

    applyAdminPagination(payload, tablePage, pageSize);
    pages.value = Array.isArray(payload.data) ? payload.data : [];
    totalRows.value = Number.isFinite(payload.total) ? payload.total : 0;
    csrfToken.value = payload.csrf_token || boot.csrfToken || '';
    if (Array.isArray(payload.visible_columns) && payload.visible_columns.includes('actions')) {
      visibleColumns.value = payload.visible_columns;
    }
  } catch (exception) {
    if (!read.current()) return;
    listFailed.value = true;
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_pages');
  } finally {
    if (read.current()) loading.value = false;
  }
}

function changeListKind(kind) {
  listKind.value = kind;
  tablePage.value = 1;
  window.history.replaceState(window.history.state, '', pagesLocation());
  void loadPages();
}

function changePage(target) {
  if (tablePage.value === target) return;
  tablePage.value = target;
  void loadPages();
}

function changePageSize(target) {
  if (pageSize.value === target) return;
  pageSize.value = target;
  tablePage.value = 1;
  void loadPages();
}

async function saveColumnPreferences(next) {
  const previous = visibleColumns.value;
  visibleColumns.value = columns
    .map((column) => column.key)
    .filter((key) => next.includes(key));
  preferencesSaving.value = true;

  const body = new FormData();
  body.append('_token', csrfToken.value);
  body.append('visible_columns', JSON.stringify(visibleColumns.value));

  try {
    const response = await requestAdmin('/admin/pages/preferences', {
      method: 'POST', body,
    });
    const payload = response.payload;

    if (!response.ok) throw new Error(payload.message || t('error.unable_to_save_column_preferences'));
  } catch (exception) {
    visibleColumns.value = previous;
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_save_column_preferences');
  } finally {
    preferencesSaving.value = false;
  }
}

async function loadPage() {
  loading.value = true;
  error.value = '';

  try {
    const response = await requestAdmin(`/admin/pages/data/${editId.value}`);
    const payload = response.payload;

    if (!response.ok) throw new Error(payload.message || t('error.unable_to_load_page'));

    scheduleTimezone.value = payload.calendar?.timezone ?? '';
    page.value = pageFromPayload(payload.page);
    originalPublication.value = publicationForSave(page.value.publication);
    originalContent.value = page.value.content;
    originallyStructured.value = page.value.content_mode === 'components-v1';
    originallyLive.value = publicationStatus(page.value) === 'published';
    previewOpen.value = false;
    ownerOptions.value = Array.isArray(payload.owner_options) ? payload.owner_options : [];
    csrfToken.value = payload.csrf_token || boot.csrfToken || '';
    errors.value = {};
    draft.markSaved();
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_load_page');
  } finally {
    loading.value = false;
  }
}

async function loadComponentOptions() {
  try {
    const response = await requestAdmin('/admin/pages/components');
    if (!editing.value && response.payload.calendar?.timezone) {
      scheduleTimezone.value = response.payload.calendar.timezone;
    }
    if (!response.ok) throw new Error(response.payload.message);
    definitions.value = response.payload.definitions;
    previewAvailable.value = response.payload.preview === true;
  } catch {
    componentOptionsError.value = t('component.unavailable');
  }
}

async function reloadSchedule() {
  if (loading.value || saving.value) return;
  loading.value = true;
  try {
    const response = await requestAdmin(editing.value ? `/admin/pages/data/${editId.value}` : '/admin/pages/components');
    const { calendar, page: storedPage } = response.payload;
    if (!calendar?.timezone || (editing.value && (!response.ok || !storedPage?.schedule_wall))) {
      error.value = t('publication.schedule_timezone_unavailable');
      return;
    }
    if (editing.value && storedPage.revision !== page.value.revision) {
      conflict.value = true;
      delete errors.value.schedule_timezone;
      error.value = t('server.revision_conflict');
      return;
    }

    scheduleTimezone.value = calendar.timezone;
    Object.assign(page.value, scheduleFields(storedPage), { display_times: storedPage?.display_times });
    errors.value = {};
    error.value = '';
  } catch {
    error.value = t('publication.schedule_timezone_unavailable');
  } finally {
    loading.value = false;
  }
}

function startStructured() {
  if (editing.value) {
    if (page.value.content !== originalContent.value || new TextEncoder().encode(originalContent.value).length > 98304
        || /[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/.test(originalContent.value)) {
      componentOptionsError.value = t('component.conversion_exact');
      return;
    }
    page.value.content_document = { version: 1, blocks: [{
      id: window.crypto.randomUUID(),
      type: 'annabel/plain-text',
      schemaVersion: 1,
      data: { text: originalContent.value },
      settings: {},
    }] };
  } else {
    page.value.content_document = { version: 1, blocks: [] };
  }
  componentOptionsError.value = '';
}

function changeFormKind(kind) {
  if (classificationLocked.value) return;
  page.value.publication.kind = kind;
  if (!editing.value && isPublication(kind) && !page.value.content_document && !page.value.content) startStructured();
}

async function previewContent() {
  if (!previewAvailable.value || !page.value.content_document || !page.value.title || saving.value) return;
  previewOpen.value = true;
  await nextTick();
  const form = document.createElement('form');
  form.method = 'POST';
  form.enctype = 'multipart/form-data';
  form.action = editing.value ? '/admin/pages/content-preview/' + page.value.id : '/admin/pages/content-preview';
  form.target = 'annabel-content-preview';
  form.hidden = true;
  const fields = {
    _token: csrfToken.value, title: page.value.title, content_document: JSON.stringify(page.value.content_document),
    ...(editing.value ? { revision: String(page.value.revision) } : {}),
  };
  for (const [name, value] of Object.entries(fields)) {
    const field = document.createElement('input');
    field.type = 'hidden';
    field.name = name;
    field.value = value;
    form.append(field);
  }
  document.body.append(form);
  try {
    form.submit();
  } finally {
    form.remove();
  }
}

function editPage(value) {
  if (!canUpdatePage(value)) return;
  window.location.assign(pagesLocation('/admin/pages/' + value.id + '/edit'));
}

function publicPageUrl(value) {
  return value.slug === 'home' ? '/' : `/pages/${value.slug}`;
}

function canViewPublicPage(value) {
  return value.publication ? publicationStatus(value) === 'published' : value.is_active;
}

function pagesLocation(path = '/admin/pages', kind = listKind.value) {
  return kind ? path + '?' + new URLSearchParams({ kind }) : path;
}

function newPage(kind = '') {
  window.location.assign(pagesLocation('/admin/pages/create', kind));
}

function backToPages() {
  window.location.assign(pagesLocation());
}

async function savePage() {
  if (loading.value || saving.value || page.value.component_error || (editing.value && !page.value.id)) return;

  saving.value = true;
  error.value = '';
  success.value = '';
  conflict.value = false;
  errors.value = {};

  const body = new FormData();
  body.append('_token', csrfToken.value);
  if (editing.value) body.append('revision', String(page.value.revision));
  body.append('slug', page.value.slug);
  body.append('title', page.value.title);
  body.append('meta_title', page.value.meta_title);
  body.append('meta_description', page.value.meta_description);
  if (page.value.content_document) {
    body.append('content_document', JSON.stringify(page.value.content_document));
    if (converting.value) body.append('convert_legacy', '1');
  } else {
    body.append('content', page.value.content);
  }
  body.append('is_active', page.value.is_active ? '1' : '0');
  body.append('sort_order', String(page.value.sort_order ?? 1));
  body.append('active_from', scheduleValue(page.value.active_from, page.value.stored_active_from, page.value.schedule_wall?.active_from));
  body.append('active_until', scheduleValue(page.value.active_until, page.value.stored_active_until, page.value.schedule_wall?.active_until));
  if (scheduleTimezone.value) body.append('schedule_timezone', scheduleTimezone.value);
  if (canAssignOwner.value) body.append('owner_id', String(page.value.owner_id ?? ''));

  const structured = Boolean(page.value.content_document);
  const publication = publicationForSave(page.value.publication);
  const publicationChanged = JSON.stringify(publication) !== JSON.stringify(originalPublication.value);
  if (!structured && publicationChanged) body.append('publication', JSON.stringify(publication));
  const json = structured ? { ...Object.fromEntries(body), ...(publicationChanged ? { publication } : {}) } : null;
  const collection = structured ? '/admin/pages/structured' : '/admin/pages/data';
  const endpoint = editing.value ? collection + '/' + page.value.id : collection;

  try {
    const response = await requestAdmin(endpoint, {
      method: 'POST',
      ...(structured
        ? { body: JSON.stringify(json), headers: { 'Content-Type': 'application/json' } }
        : { body }),
    });
    const payload = response.payload;

    if (!response.ok) {
      conflict.value = response.code === 'revision_conflict';
      if (response.status === 422) {
        errors.value = Object.fromEntries(Object.entries(payload.errors || {}).map(([field, messages]) => [
          field, field.startsWith('content_document') ? [t('component.value_error')] : messages,
        ]));
        activeTab.value = Object.keys(errors.value).some((field) => field.startsWith('meta_')) ? 'seo' : 'general';
        void nextTick(() => focusFormError(document.getElementById('pages-page-form')));
      }
      throw new Error(payload.message || t('error.unable_to_save_page'));
    }

    scheduleTimezone.value = payload.calendar?.timezone ?? '';
    const saved = pageFromPayload(payload.page);
    const index = pages.value.findIndex((item) => item.id === saved.id);

    if (index === -1) pages.value.unshift(saved);
    else pages.value[index] = saved;

    page.value = saved;
    originalPublication.value = publicationForSave(saved.publication);
    originallyStructured.value = saved.content_mode === 'components-v1';
    originallyLive.value = publicationStatus(saved) === 'published';
    draft.markSaved();
    success.value = payload.message || t('ui.page_saved_successfully');

    if (!editing.value) {
      window.location.assign(pagesLocation('/admin/pages', publication?.kind || (listKind.value === 'page' ? 'page' : '')));
    }
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_save_page');
  } finally {
    saving.value = false;
  }
}

async function deletePage(value = page.value) {
  if (!value?.id || !canDeletePage(value) || deleting.value) return;

  deleting.value = true;
  error.value = '';

  const body = new FormData();
  body.append('_token', csrfToken.value);
  body.append('revision', String(value.revision));

  try {
    const response = await requestAdmin(`/admin/pages/data/${value.id}/delete`, {
      method: 'POST', body,
    });
    const payload = response.payload;

    if (!response.ok) {
      conflict.value = response.code === 'revision_conflict';
      deleteCandidate.value = null;
      throw new Error(payload.message || t('error.unable_to_delete_page'));
    }

    window.location.assign(pagesLocation());
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('error.unable_to_delete_page');
  } finally {
    deleting.value = false;
  }
}

function reloadPage() {
  if (!draft.allowDiscard()) return;
  conflict.value = false;
  if (editing.value) void loadPage();
  else void loadPages();
}

onMounted(() => {
  if (!formMode.value) {
    void loadPages();
    return;
  }
  void loadComponentOptions();
  if (editId.value) void loadPage();
  else loading.value = false;
});
const dialogTrigger = shallowRef(null);
</script>

<template>
  <div class="pages-screen">
    <AppConfirmDialog
      :open="Boolean(deleteCandidate)" :return-focus="() => dialogTrigger"
      :title="t('ui.delete_page')"
      :description="deleteCandidate ? t('ui.the_page_title_will_be_deleted', { title: deleteCandidate.title }) : ''"
      :confirm-label="t('ui.delete')"
      confirm-variant="danger"
      :loading="deleting"
      :disabled="deleting"
      :close-on-confirm="false"
      @update:open="deleteCandidate = $event ? deleteCandidate : null"
      @confirm="deletePage(deleteCandidate)"
    />
    <Teleport v-if="formMode" to="#admin-page-actions">
      <CmButton type="submit" form="pages-page-form" :loading="saving" :disabled="loading || deleting || Boolean(page.component_error) || (editing && !page.id)">
        {{ t(saving ? 'ui.saving' : isPublication(page.publication.kind) ? 'publication.save' : 'ui.save_page') }}
      </CmButton>
      <CmButton variant="secondary" :disabled="saving || deleting" @click="backToPages">
        {{ t('ui.back') }}
      </CmButton>
    </Teleport>
    <Teleport v-else-if="can('pages.create')" to="#admin-page-actions">
      <CmButton type="button" variant="secondary" :disabled="loading" @click="newPage()">{{ t('ui.new_page') }}</CmButton>
      <CmButton type="button" :disabled="loading" @click="newPage(listKind === 'news' ? 'news' : 'article')">
        {{ t('publication.new') }}
      </CmButton>
    </Teleport>

    <CmAlert v-if="error" tone="danger" :title="t('ui.pages')">
      {{ error }}
      <template v-if="errors.schedule_timezone">
        <p>{{ firstError('schedule_timezone') }}</p>
        <CmButton variant="secondary" :disabled="loading || saving" @click="reloadSchedule">{{ t('publication.reload_schedule') }}</CmButton>
      </template>
      <CmButton v-if="conflict || listFailed || (editing && !page.id)" variant="secondary" @click="reloadPage">{{ t('ui.reload_latest_version') }}</CmButton>
    </CmAlert>
    <CmAlert v-if="success" tone="success" :title="t('ui.pages')">
      {{ success }}
    </CmAlert>

    <div v-if="!formMode" class="pages-screen__list">
      <CmField class="pages-screen__kind-filter" :label="t('publication.filter')">
        <template #default="{ controlId }">
          <select :id="controlId" :value="listKind" class="pages-screen__select" @change="changeListKind($event.target.value)">
            <option v-for="kind in listKinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
          </select>
        </template>
      </CmField>
      <AppDataTable
        :columns="columns"
        :visible-column-keys="visibleColumns"
        :rows="pages"
        row-key="id"
        striped
        column-dividers
        :loading="loading" :failed="listFailed"
        pagination
        :page="tablePage"
        :page-size="pageSize"
        :total-rows="totalRows"
        :empty-text="t(listKind && listKind !== 'page' ? 'publication.none' : 'ui.no_pages_found')"
        @update:page="changePage"
        @update:page-size="changePageSize"
      >
        <template #header-actions>
          <AppDataTableColumnChooser
            :columns="columns"
            :model-value="visibleColumns"
            :required-column-keys="['actions']"
            :disabled="preferencesSaving"
            @update:model-value="saveColumnPreferences"
          />
        </template>
        <template #cell-actions="{ row }">
          <AppDropdown :label="t('ui.actions')" v-if="canUpdatePage(row) || canDeletePage(row) || canViewPublicPage(row)" placement="bottom-start">
            <template #trigger>
              <AppIconButton
                :icon="bars"
                variant="ghost"
                size="sm"
                :aria-label="t('ui.actions_for_title', { title: row.title })"
                :title="t('ui.actions_for_title', { title: row.title })"
              />
            </template>

              <AppMenuItem v-if="canUpdatePage(row)" :label="t('ui.edit')" :icon="pencil" @select="editPage(row)" />
              <AppMenuItem
                v-if="canViewPublicPage(row)"
                :label="t('ui.view_page')"
                :icon="externalLink"
                :href="publicPageUrl(row)"
                target="_blank"
                rel="noopener noreferrer"
              />
              <AppMenuItem v-if="canDeletePage(row)" :label="t('ui.delete')" :icon="trash" tone="danger" @select="dialogTrigger = $event; deleteCandidate = row" />

          </AppDropdown>
        </template>
        <template #cell-title="{ row }">
          <a v-if="canUpdatePage(row)" class="pages-screen__title-link" :href="pagesLocation('/admin/pages/' + row.id + '/edit')">
            {{ row.title }}
          </a>
          <span v-else>{{ row.title }}</span>
          <span v-if="row.publication" class="pages-screen__publication-detail">
            {{ t(row.publication.kind === 'news' ? 'publication.news_item' : 'publication.article') }}
          </span>
        </template>
        <template #cell-slug="{ value }">
          /pages/{{ value }}
        </template>
        <template #cell-is_active="{ row, value }">
          <template v-if="row.publication">
            <span :class="['pages-screen__status', { 'pages-screen__status--active': canViewPublicPage(row) }]">
              {{ t('publication.' + publicationStatus(row)) }}
            </span>
            <span v-if="value" class="pages-screen__publication-detail">{{ row.display_times?.publication_date ?? '—' }}</span>
          </template>
          <span v-else :class="['pages-screen__status', { 'pages-screen__status--active': value }]">
            {{ value ? t('ui.yes') : t('ui.no') }}
          </span>
        </template>
        <template #cell-sort_order="{ value }">{{ value }}</template>
      <template #cell-updated_at="{ row }">
        {{ row.display_times?.updated_at ?? '—' }}
      </template>
      <template #cell-created_at="{ row }">
        {{ row.display_times?.created_at ?? '—' }}
      </template>
    </AppDataTable>
    </div>

    <form id="pages-page-form" v-else class="pages-screen__form" novalidate @submit.prevent="savePage">
      <CmCard>
          <p v-if="originallyLive" role="status">{{ t('component.live_warning') }}</p>
          <p v-if="page.component_error" role="alert">{{ t('component.unavailable') }} {{ page.component_error.reference }}</p>
          <CmTabs id="page-form-tabs" v-model="activeTab" :items="formTabs" :scroll-controls="false">
            <template #panel="{ activeValue }">
              <AppFormLayout v-if="activeValue === 'general'" mode="responsive" label-width="minmax(14rem, 25%)">
                <CmField :label="t('publication.type')" :error="firstError('publication.kind') || firstError('publication')">
                  <template #default="{ controlId, describedBy, invalid }">
                    <select :id="controlId" :value="page.publication.kind" class="pages-screen__select"
                      :aria-describedby="describedBy" :aria-invalid="invalid || undefined"
                      :disabled="loading || saving || classificationLocked" @change="changeFormKind($event.target.value)">
                      <option v-for="kind in formKinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
                    </select>
                  </template>
                </CmField>

                <CmField class="pages-screen__active-field"
                  :label="t(isPublication(page.publication.kind) ? 'publication.enable' : 'ui.published')">
                  <template #default="{ controlId }">
                    <CmCheckbox :id="controlId" v-model="page.is_active" :disabled="saving || !canPublishPage(page)" />
                  </template>
                </CmField>

                <CmField class="pages-screen__activity-field" :label="t('ui.publish_from')" :description="scheduleDescription" :error="firstError('active_from')">
                  <template #default="{ controlId, describedBy, invalid }">
                    <AppInput
                      :id="controlId"
                      v-model="page.active_from"
                      type="datetime-local"
                      :aria-describedby="describedBy"
                      :invalid="invalid"
                      :disabled="loading || saving || !scheduleTimezone || !canPublishPage(page)"
                    />
                  </template>
                </CmField>

                <CmField class="pages-screen__activity-field" :label="t('ui.publish_until')" :description="scheduleDescription" :error="firstError('active_until')">
                  <template #default="{ controlId, describedBy, invalid }">
                    <AppInput
                      :id="controlId"
                      v-model="page.active_until"
                      type="datetime-local"
                      :aria-describedby="describedBy"
                      :invalid="invalid"
                      :disabled="loading || saving || !scheduleTimezone || !canPublishPage(page)"
                    />
                  </template>
                </CmField>

                <p v-if="editing && page.is_active && isPublication(page.publication.kind)" class="pages-screen__publication-detail">
                  {{ t('publication.date', { date: page.display_times?.publication_date ?? '—' }) }}
                </p>

                <CmField v-if="canAssignOwner" :label="t('ui.owner')" :error="firstError('owner_id')">
                  <template #default="{ controlId, describedBy, invalid }">
                    <select
                      :id="controlId"
                      v-model="page.owner_id"
                      class="pages-screen__select"
                      :aria-describedby="describedBy"
                      :aria-invalid="invalid"
                      :disabled="saving"
                    >
                      <option v-for="option in ownerOptions" :key="option.id" :value="option.id">
                        {{ option.label }}
                      </option>
                    </select>
                  </template>
                </CmField>

                <CmField :label="t('ui.title')" :error="firstError('title')" required>
                  <template #default="{ controlId, describedBy, invalid }">
                    <CmInput :id="controlId" v-model="page.title" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving" required />
                  </template>
                </CmField>

                <CmField :label="t('ui.slug')" :error="firstError('slug')" required>
                  <template #default="{ controlId, describedBy, invalid }">
                    <CmInput :id="controlId" v-model="page.slug" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving" required />
                  </template>
                </CmField>

                <CmField :label="t('ui.sort_order')" :error="firstError('sort_order')">
                  <template #default="{ controlId, describedBy, invalid }">
                    <AppInput :id="controlId" v-model="page.sort_order" type="number" min="1" max="1000000" :aria-describedby="describedBy" :invalid="invalid" :disabled="saving" />
                  </template>
                </CmField>

                <PublicationFields v-if="isPublication(page.publication.kind)" v-model="page.publication" :errors="errors"
                  :disabled="saving" :classification-locked="classificationLocked" :can-view-media="Boolean(can('media.view'))" />

                <CmField v-if="!page.content_document && !page.component_error" :label="t('ui.content')" :error="firstError('content')" required>
                  <template #default="{ controlId, describedBy, invalid }">
                    <CmTextarea
                      :id="controlId"
                      v-model="page.content"
                      :aria-describedby="describedBy"
                      :invalid="invalid"
                      :disabled="saving"
                      rows="10"
                      required
                    />
                  </template>
                </CmField>

              </AppFormLayout>

              <AppFormLayout v-else-if="activeValue === 'seo'" mode="responsive" label-width="minmax(14rem, 25%)">
                <CmField :label="t('ui.meta_title')" :error="firstError('meta_title')">
                  <template #default="{ controlId, describedBy, invalid }">
                    <CmInput
                      :id="controlId"
                      v-model="page.meta_title"
                      :aria-describedby="describedBy"
                      :invalid="invalid"
                      :disabled="saving"
                    />
                  </template>
                </CmField>

                <CmField :label="t('ui.meta_description')" :error="firstError('meta_description')">
                  <template #default="{ controlId, describedBy, invalid }">
                    <CmTextarea
                      :id="controlId"
                      v-model="page.meta_description"
                      :aria-describedby="describedBy"
                      :invalid="invalid"
                      :disabled="saving"
                      rows="5"
                    />
                  </template>
                </CmField>
              </AppFormLayout>
            </template>
          </CmTabs>
      </CmCard>
      <CmCard v-if="activeTab === 'general' && !page.component_error && !loading">
        <p v-if="componentOptionsError" role="status">{{ componentOptionsError }}</p>
        <template v-if="page.content_document">
          <h2>{{ t('component.structured') }}</h2>
          <p v-if="converting">{{ t('component.conversion_save') }}</p>
          <ComponentEditor v-else v-model="page.content_document" :definitions="definitions" :errors="errors"
            :disabled="saving" :can-choose-media="Boolean(can('media.view'))" />
          <CmButton v-if="previewAvailable" type="button" variant="secondary" :disabled="saving || !page.title" @click="previewContent">
            {{ t('component.preview') }}
          </CmButton>
          <iframe v-if="previewOpen" name="annabel-content-preview" sandbox referrerpolicy="no-referrer"
            class="pages-screen__preview" :title="t('component.preview')" />
        </template>
        <CmButton v-else-if="definitions.length" type="button" variant="secondary" :disabled="saving" @click="startStructured">
          {{ t(editing ? 'component.convert' : 'component.structured') }}
        </CmButton>
      </CmCard>
    </form>
  </div>
</template>

<style scoped>
.pages-screen {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--cm-space-6);
  min-width: 0;
}

.pages-screen__form {
  min-width: 0;
  overflow-wrap: anywhere;
}

.pages-screen__form :deep(button),
.pages-screen__form :deep(.cm-button__label) {
  min-inline-size: 0;
  max-inline-size: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
}

.pages-screen__form :deep(select),
.pages-screen__form :deep(input),
.pages-screen__form :deep(textarea) {
  min-inline-size: 0;
  max-inline-size: 100%;
}

.pages-screen__preview {
  display: block;
  width: 100%;
  min-height: 24rem;
  margin-block-start: 1rem;
}

.pages-screen__list { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--cm-space-3); min-inline-size: 0; }
.pages-screen__kind-filter { inline-size: min(100%, 16rem); }

.pages-screen__select {
  width: 100%;
  min-height: var(--cm-control-height-md);
  padding-inline: var(--cm-space-3);
  color: var(--cm-color-text-primary);
  background: var(--cm-color-background-surface);
  border: var(--cm-border-width) solid var(--cm-color-border-default);
  border-radius: var(--cm-radius-control-tight);
}

@media (min-width: 768px) {
  .pages-screen__active-field :deep(.cm-field__label) {
    align-self: center;
    justify-self: end;
    padding-block-start: 0;
  }
}
.pages-screen__status {
  color: var(--cm-color-text-muted);
}

.pages-screen__publication-detail { display: block; color: var(--cm-color-text-muted); }

.pages-screen__status--active {
  color: var(--cm-color-status-success-subtle-foreground);
}

.pages-screen__empty {
  color: var(--cm-color-text-muted);
}

.pages-screen__title-link {
  color: var(--cm-color-text-link);
  text-decoration: none;
}

.pages-screen__title-link:hover {
  text-decoration: underline;
}

</style>
