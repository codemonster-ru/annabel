<script setup>
import { computed, nextTick, ref } from 'vue';
import { CmButton, CmDialog } from '@codemonster-ru/ui-vue';
import { requestAdmin, useLatestAdminRead } from '../../../../Admin/resources/js/support/adminApi.js';
import { formatNumber, t } from '../../../../../resources/js/i18n.js';

const props = defineProps({
  pageId: { type: [Number, String], required: true },
  revision: { type: [Number, String], required: true },
  csrfToken: { type: String, required: true },
  timezone: { type: String, default: '' },
  restoreAsDraft: Boolean,
  hasDraft: Boolean,
  draftScheduled: Boolean,
  dirty: Boolean,
  disabled: Boolean,
  conflict: Boolean,
});
const emit = defineEmits(['restored', 'conflict', 'reload']);
const states = { published: 'publication.published', unpublished: 'history.unpublished', draft: 'publication.draft' };
const kinds = { page: 'publication.page', article: 'publication.article', news: 'publication.news_item' };
const open = ref(false);
const loading = ref(false);
const restoring = ref(false);
const confirming = ref(false);
const error = ref('');
const readFailed = ref(false);
const entries = ref([]);
const detail = ref(null);
const detailId = ref(null);
const listPage = ref(1);
const totalPages = ref(1);
const beginRead = useLatestAdminRead();
const historyUrl = computed(() => `/admin/pages/${encodeURIComponent(props.pageId)}/history`);
const canRestore = computed(() => detail.value && props.revision && !props.disabled
  && !props.conflict && !loading.value && !restoring.value);

function focus(id) {
  void nextTick(() => document.getElementById(id)?.focus());
}

async function load(url, apply) {
  const read = beginRead();
  loading.value = true;
  error.value = '';
  readFailed.value = false;
  try {
    const response = await read.request(url);
    if (!read.current()) return;
    if (!response.ok) throw new Error(response.payload.message || t('history.load_failed'));
    apply(response.payload);
    return true;
  } catch (exception) {
    if (!read.current()) return;
    readFailed.value = true;
    error.value = exception instanceof Error ? exception.message : t('history.load_failed');
    focus('pages-history-error');
  } finally {
    if (read.current()) loading.value = false;
  }
}

async function loadList(page = 1, focusPage = false) {
  detailId.value = null;
  detail.value = null;
  entries.value = [];
  listPage.value = page;
  const loaded = await load(`${historyUrl.value}?page=${page}`, (payload) => {
    if (!Array.isArray(payload.data) || !payload.per_page) throw new Error(t('history.load_failed'));
    entries.value = payload.data;
    listPage.value = payload.current_page;
    totalPages.value = Math.max(1, Math.ceil(payload.total / payload.per_page));
  });
  if (loaded && focusPage) {
    const singlePage = totalPages.value === 1 && entries.value.length;
    focus(singlePage ? `pages-history-entry-${entries.value[0].id}` : 'pages-history-list-page');
  }
}

function loadDetail(id) {
  detailId.value = id;
  return load(`${historyUrl.value}/${encodeURIComponent(id)}`, (payload) => {
    if (!payload.item) throw new Error(t('history.load_failed'));
    detail.value = payload.item;
    focus('pages-history-detail');
  });
}

function retry() {
  if (detailId.value === null) void loadList(listPage.value, true);
  else void loadDetail(detailId.value);
}

function showHistory() {
  open.value = true;
  void loadList();
}

function close() {
  if (restoring.value) return;
  beginRead();
  open.value = false;
  confirming.value = false;
  focus('pages-history');
}

function returnToList() {
  const id = detailId.value;
  beginRead();
  detailId.value = null;
  detail.value = null;
  loading.value = false;
  confirming.value = false;
  error.value = '';
  readFailed.value = false;
  focus(`pages-history-entry-${id}`);
}

function cancelRestore() {
  confirming.value = false;
  error.value = '';
  focus(props.conflict ? 'pages-history-error' : 'pages-history-restore');
}

async function restore() {
  if (!confirming.value || !canRestore.value) return;
  restoring.value = true;
  error.value = '';
  const body = new FormData();
  body.append('_token', props.csrfToken);
  body.append('revision', String(props.revision));

  try {
    const response = await requestAdmin(`${historyUrl.value}/${encodeURIComponent(detailId.value)}/restore`, { method: 'POST', body });
    const { payload } = response;
    if (response.code === 'revision_conflict') {
      emit('conflict');
      focus('pages-history-error');
      return;
    }
    if (!response.ok || !payload.page) {
      throw new Error(Object.values(payload.errors || {}).flat()[0] || payload.message || t('history.restore_failed'));
    }

    restoring.value = false;
    close();
    emit('restored', payload);
  } catch (exception) {
    error.value = exception instanceof Error ? exception.message : t('history.restore_failed');
    focus('pages-history-error');
  } finally {
    restoring.value = false;
  }
}
</script>

<template>
  <CmButton id="pages-history" type="button" variant="secondary" :disabled="disabled"
    aria-haspopup="dialog" @click="showHistory">
    {{ t('history.title') }}
  </CmButton>
  <CmDialog id="pages-history-dialog" :open="open" :title="t('history.title')" :close-label="t('ui.close')"
    :description="timezone ? t('publication.schedule_timezone', { timezone }) : undefined"
    :dismissible="!restoring" @update:open="!$event && close()">
    <div v-if="open" class="page-history">
      <p v-if="loading" role="status">{{ t('ui.loading') }}</p>
      <p v-if="error || (conflict && detail)" id="pages-history-error" role="alert" tabindex="-1">
        {{ error || t('server.revision_conflict') }}
      </p>
      <div v-if="readFailed || (conflict && detail)" class="page-history__actions">
        <CmButton v-if="readFailed" type="button" variant="secondary" @click="retry">{{ t('ui.try_again') }}</CmButton>
        <CmButton v-else type="button" variant="secondary" :disabled="disabled" @click="close(); emit('reload')">
          {{ t('ui.reload_latest_version') }}
        </CmButton>
      </div>

      <template v-if="detailId === null && !loading && !readFailed">
        <p v-if="!entries.length" id="pages-history-list-page" tabindex="-1">{{ t('history.empty') }}</p>
        <ul v-else class="page-history__list">
          <li v-for="entry in entries" :key="entry.id">
            <div :id="`pages-history-summary-${entry.id}`">
              <strong>{{ entry.title }}</strong>
              <p>
                {{ t(states[entry.state]) }}
                <span v-if="entry.actor"> · {{ entry.actor.label }}</span>
                <time v-if="entry.saved_at" :datetime="entry.saved_at"> · {{ entry.saved_display || entry.saved_at }}</time>
              </p>
            </div>
            <CmButton :id="`pages-history-entry-${entry.id}`" type="button" size="sm" variant="secondary"
              :aria-describedby="`pages-history-summary-${entry.id}`" @click="loadDetail(entry.id)">
              {{ t('history.view_revision', { revision: formatNumber(entry.revision) }) }}
            </CmButton>
          </li>
        </ul>
        <nav v-if="entries.length && totalPages > 1" class="page-history__actions" :aria-label="t('history.title')">
          <CmButton type="button" size="sm" variant="secondary" :disabled="listPage <= 1" @click="loadList(listPage - 1, true)">
            {{ t('ui.previous') }}
          </CmButton>
          <span id="pages-history-list-page" tabindex="-1">
            {{ t('table.page_summary', { page: formatNumber(listPage), total: formatNumber(totalPages) }) }}
          </span>
          <CmButton type="button" size="sm" variant="secondary" :disabled="listPage >= totalPages" @click="loadList(listPage + 1, true)">
            {{ t('ui.next') }}
          </CmButton>
        </nav>
      </template>

      <template v-if="detail && !confirming">
        <h3 id="pages-history-detail" tabindex="-1">{{ detail.title }}</h3>
        <p>
          {{ t('history.revision', { revision: formatNumber(detail.revision) }) }} · {{ t(states[detail.state]) }}
          <span v-if="detail.actor"> · {{ detail.actor.label }}</span>
          <time v-if="detail.saved_at" :datetime="detail.saved_at"> · {{ detail.saved_display || detail.saved_at }}</time>
        </p>
        <dl class="page-history__fields">
          <dt>{{ t('ui.slug') }}</dt><dd>{{ detail.slug }}</dd>
          <dt>{{ t('ui.sort_order') }}</dt><dd>{{ formatNumber(detail.sort_order) }}</dd>
          <template v-if="detail.meta_title"><dt>{{ t('ui.meta_title') }}</dt><dd>{{ detail.meta_title }}</dd></template>
          <template v-if="detail.meta_description"><dt>{{ t('ui.meta_description') }}</dt><dd>{{ detail.meta_description }}</dd></template>
          <template v-if="detail.publication">
            <dt>{{ t('publication.type') }}</dt><dd>{{ t(kinds[detail.publication.kind]) }}</dd>
            <template v-if="detail.publication.author"><dt>{{ t('publication.author') }}</dt><dd>{{ detail.publication.author }}</dd></template>
            <template v-if="detail.publication.excerpt"><dt>{{ t('publication.excerpt') }}</dt><dd>{{ detail.publication.excerpt }}</dd></template>
            <template v-if="detail.publication.cover_media_id">
              <dt>{{ t('publication.cover') }}</dt><dd>{{ detail.publication.cover_media_id }}</dd>
            </template>
            <template v-if="detail.publication.category_ids.length">
              <dt>{{ t('history.category_ids') }}</dt><dd>{{ detail.publication.category_ids.join(', ') }}</dd>
            </template>
          </template>
          <template v-if="detail.content">
            <dt>{{ t(detail.content_mode === 'components-v1' ? 'history.block_text' : 'ui.content') }}</dt>
            <dd class="page-history__content">{{ detail.content }}</dd>
          </template>
        </dl>
      </template>

      <template v-if="confirming">
        <h3 id="pages-history-confirm" tabindex="-1">{{ t('history.restore_named', { title: detail.title }) }}</h3>
        <p>{{ t(restoreAsDraft ? 'history.confirm_draft' : 'history.confirm') }}</p>
        <p v-if="hasDraft">{{ t(draftScheduled ? 'history.replace_scheduled_draft' : 'history.replace_draft') }}</p>
        <p v-if="dirty">{{ t('history.replace_unsaved') }}</p>
      </template>
    </div>
    <template #footer>
      <template v-if="confirming">
        <CmButton type="button" variant="secondary" :disabled="restoring" @click="cancelRestore">
          {{ t('ui.cancel') }}
        </CmButton>
        <CmButton type="button" :disabled="!canRestore" :loading="restoring" @click="restore">{{ t('history.restore') }}</CmButton>
      </template>
      <template v-else-if="detailId !== null">
        <CmButton type="button" variant="secondary" @click="returnToList">{{ t('history.back_to_list') }}</CmButton>
        <CmButton v-if="detail" id="pages-history-restore" type="button" :disabled="!canRestore"
          @click="confirming = true; focus('pages-history-confirm')">{{ t('history.restore') }}</CmButton>
      </template>
      <CmButton v-else type="button" variant="secondary" @click="close">{{ t('ui.close') }}</CmButton>
    </template>
  </CmDialog>
</template>

<style scoped>
.page-history { display: grid; min-inline-size: 0; gap: var(--cm-space-3); overflow-wrap: anywhere; }
.page-history :is(p, h3, ul, dl, dd) { margin: 0; }
.page-history__list { display: grid; gap: var(--cm-space-3); padding: 0; list-style: none; }
.page-history__list li, .page-history__actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--cm-space-2);
}
.page-history__list li { justify-content: space-between; }
.page-history__list li:not(:last-child) {
  border-block-end: 1px solid var(--cm-color-border-default);
  padding-block-end: var(--cm-space-3);
}
.page-history__fields { display: grid; gap: var(--cm-space-1); }
.page-history__fields dt { font-weight: 600; }
.page-history__fields dd { margin-block-end: var(--cm-space-2); }
.page-history__content { white-space: pre-wrap; }
</style>
