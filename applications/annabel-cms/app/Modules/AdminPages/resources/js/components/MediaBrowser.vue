<script setup>
import { computed, onMounted, ref } from 'vue';
import { CmAlert, CmButton, CmInput } from '@codemonster-ru/ui-vue';
import { formatInstant, formatNumber, t } from '../../../../../resources/js/i18n.js';
import AppField from '../../../../../resources/js/components/AppField.vue';
import { useLatestAdminRead } from '../../../../Admin/resources/js/support/adminApi.js';
import { firstError, focusFormError } from '../../../../Admin/resources/js/support/errors.js';

const props = defineProps({
  details: Boolean,
  disabled: Boolean,
  images: Boolean,
});
const emit = defineEmits(['csrf-token']);
const items = ref([]);
const search = ref('');
const query = ref('');
const page = ref(1);
const total = ref(0);
const perPage = ref(1);
const loading = ref(true);
const error = ref('');
const queryError = ref('');
const searchFields = ref(null);
const pages = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)));
const beginRead = useLatestAdminRead();
const image = (item) => item.mime.startsWith('image/');
const preview = (item) => item.previewUrl;

async function load(target = page.value) {
  const read = beginRead();
  loading.value = true;
  error.value = '';
  queryError.value = '';
  try {
    const parameters = new URLSearchParams({ q: query.value, page: String(target) });
    if (props.images) parameters.set('images', '1');
    const response = await read.request(`/admin/media/data?${parameters}`);
    if (!read.current()) return;
    if (!response.ok) {
      if (response.status === 422) {
        queryError.value = firstError(response.payload.errors, 'q');
        if (queryError.value) return;
      }
      throw new Error(response.payload.message || t('media.load_error'));
    }
    const data = response.payload;
    if (!Array.isArray(data.items) || !data.items.every((item) => item && /^[0-9a-f]{32}$/.test(item.id)
      && typeof item.mime === 'string' && item.previewUrl === `/admin/media/${item.id}/preview`)
      || !Number.isSafeInteger(data.total) || data.total < 0 || !Number.isSafeInteger(data.perPage) || data.perPage < 1
      || !Number.isSafeInteger(data.page) || data.page < 1 || data.page > Math.max(1, Math.ceil(data.total / data.perPage))) {
      throw new Error(t('ui.the_server_returned_an_invalid_response'));
    }
    items.value = data.items;
    total.value = data.total;
    perPage.value = data.perPage;
    page.value = data.page;
    if (typeof data.csrfToken === 'string') emit('csrf-token', data.csrfToken);
  } catch (exception) {
    if (read.current()) error.value = exception instanceof Error ? exception.message : t('media.load_error');
  } finally {
    if (read.current()) {
      loading.value = false;
      if (queryError.value) void focusFormError(searchFields.value);
    }
  }
}

function searchFiles() {
  query.value = search.value.trim();
  return load(1);
}

function resetSearch() {
  search.value = '';
  return searchFiles();
}

defineExpose({ load, resetSearch });
onMounted(() => load());
</script>

<template>
  <div class="media-browser">
    <div ref="searchFields" class="media-browser__search">
      <AppField :label="t('media.search')" :error="queryError">
        <template #default="{ controlId, describedBy, invalid }">
          <CmInput :id="controlId" v-model="search" type="search" maxlength="120" :disabled="disabled"
            :aria-describedby="describedBy" :invalid="invalid" @update:model-value="queryError = ''"
            @keydown.enter.prevent="!disabled && searchFiles()" />
        </template>
      </AppField>
      <CmButton type="button" variant="secondary" :disabled="disabled" @click="searchFiles">{{ t('media.search_submit') }}</CmButton>
    </div>

    <CmAlert v-if="error" tone="danger" :title="t('media.load_error')">
      {{ error }} <CmButton type="button" size="sm" variant="secondary" :disabled="disabled" @click="load()">{{ t('ui.try_again') }}</CmButton>
    </CmAlert>
    <div :aria-busy="loading || undefined">
      <p v-if="loading" role="status">{{ t('ui.loading_2') }}</p>
      <template v-else-if="!error && !queryError">
        <p v-if="items.length === 0" role="status">{{ t(query ? 'media.no_matches' : 'media.empty') }}</p>
        <ul v-else role="list" class="media-browser__files" :aria-label="t('media.library')">
          <li v-for="item in items" :key="item.id" class="media-browser__file">
            <img v-if="image(item)" :src="preview(item)" alt="" width="64" height="64" loading="lazy" class="media-browser__thumbnail" />
            <div class="media-browser__summary">
              <strong>{{ item.name }}</strong>
              <dl v-if="details" class="media-browser__details">
                <div><dt>{{ t('media.type') }}</dt><dd>{{ item.mime }}</dd></div>
                <div><dt>{{ t('media.size') }}</dt><dd>{{ t('media.bytes', { count: formatNumber(item.size) }) }}</dd></div>
                <div v-if="image(item) && item.width && item.height">
                  <dt>{{ t('media.dimensions') }}</dt><dd>{{ formatNumber(item.width) }} × {{ formatNumber(item.height) }}</dd>
                </div>
                <div v-if="image(item)"><dt>{{ t('media.alt') }}</dt><dd>{{ item.alt || '—' }}</dd></div>
                <div><dt>{{ t('media.uploaded_at') }}</dt><dd>{{ formatInstant(item.uploadedAt) }}</dd></div>
              </dl>
              <p v-else class="media-browser__muted">{{ item.mime }}</p>
            </div>
            <div class="media-browser__actions">
              <slot name="actions" :item="item" :image="image(item)" :preview-url="preview(item)" />
            </div>
          </li>
        </ul>
      </template>
    </div>
    <nav v-if="pages > 1 && !error && !queryError" class="media-browser__pagination" :aria-label="t('ui.table_pagination')">
      <span aria-live="polite">{{ t('table.page_summary', { page: formatNumber(page), total: formatNumber(pages) }) }}</span>
      <CmButton type="button" size="sm" variant="secondary" :disabled="disabled || loading || page <= 1" @click="load(page - 1)">{{ t('ui.previous') }}</CmButton>
      <CmButton type="button" size="sm" variant="secondary" :disabled="disabled || loading || page >= pages" @click="load(page + 1)">{{ t('ui.next') }}</CmButton>
    </nav>
  </div>
</template>

<style scoped>
.media-browser { display: grid; min-width: 0; gap: var(--cm-space-3); }
.media-browser__search, .media-browser__pagination, .media-browser__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: var(--cm-space-2);
}
.media-browser__search > :first-child { flex: 1 1 12rem; min-width: 0; }
.media-browser__files { display: grid; gap: var(--cm-space-2); padding: 0; margin: 0; list-style: none; }
.media-browser__file {
  display: flex;
  align-items: start;
  flex-wrap: wrap;
  gap: var(--cm-space-3);
  border-block-start: var(--cm-border-width) solid var(--cm-color-border-default);
  padding-block: var(--cm-space-3);
}
.media-browser__thumbnail { display: block; flex: none; object-fit: contain; }
.media-browser__summary { flex: 1 1 12rem; min-width: 0; overflow-wrap: anywhere; }
.media-browser__details { display: grid; gap: var(--cm-space-1); margin: var(--cm-space-1) 0 0; }
.media-browser__details div { display: flex; flex-wrap: wrap; column-gap: var(--cm-space-2); }
.media-browser__details dt, .media-browser__muted { color: var(--cm-color-text-muted); }
.media-browser__details dd, .media-browser__muted { margin: 0; }
.media-browser__pagination { align-items: center; justify-content: flex-end; }
</style>
