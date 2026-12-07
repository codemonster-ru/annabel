<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import { CmButton, CmDialog, CmInput } from '@codemonster-ru/ui-vue';
import AppField from '../../../../../resources/js/components/AppField.vue';
import { formatNumber, t } from '../../../../../resources/js/i18n.js';
import { useLatestAdminRead } from '../../../../Admin/resources/js/support/adminApi.js';

const emit = defineEmits(['choose', 'close']);
const searchId = 'theme-published-page-search';
const pageSize = 20;
const searchLimit = 120;
const search = ref('');
const query = ref('');
const items = ref([]);
const page = ref(1);
const total = ref(0);
const loading = ref(true);
const error = ref('');
const searchError = ref('');
const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize)));
const beginRead = useLatestAdminRead();

async function load(target = page.value, focusResults = false) {
  const read = beginRead();
  page.value = target;
  loading.value = true;
  error.value = '';
  searchError.value = '';
  const parameters = new URLSearchParams({ q: query.value, page: String(target) });

  try {
    const response = await read.request('/admin/settings/themes/published-pages?' + parameters);
    if (!read.current()) return;
    const { data, total: count, current_page: currentPage, per_page: perPage, message } = response.payload;

    if (!response.ok) throw new Error(message || t('theme.published_pages_load_failed'));
    if (!Array.isArray(data) || !Number.isSafeInteger(count) || count < 0 || perPage !== pageSize
      || !Number.isSafeInteger(currentPage) || currentPage < 1) {
      throw new Error(t('ui.the_server_returned_an_invalid_response'));
    }
    const lastPage = Math.max(1, Math.ceil(count / pageSize));
    if (target > lastPage) {
      void load(lastPage, focusResults);
      return;
    }

    items.value = data;
    page.value = currentPage;
    total.value = count;
  } catch (failure) {
    if (read.current()) error.value = failure instanceof Error ? failure.message : t('theme.published_pages_load_failed');
  } finally {
    if (read.current()) {
      loading.value = false;
      if (focusResults) {
        void nextTick(() => document.getElementById('theme-published-page-result-status')?.focus());
      }
    }
  }
}

function applySearch() {
  const value = search.value.trim();
  if ([...value].length > searchLimit) {
    searchError.value = t('theme.published_page_search_limit', { count: formatNumber(searchLimit) });
    document.getElementById(searchId)?.focus();
    return;
  }
  query.value = value;
  void load(1);
}

onMounted(() => load());
</script>

<template>
  <CmDialog id="theme-published-page-picker" open :title="t('theme.choose_published_page')"
    :close-label="t('ui.close')" @update:open="!$event && emit('close')">
    <div class="published-page-picker">
      <form class="published-page-picker__search" @submit.prevent="applySearch">
        <AppField :control-id="searchId" :label="t('theme.search_published_pages')" :error="searchError">
          <template #default="{ controlId, describedBy, invalid }">
            <CmInput :id="controlId" v-model="search" type="search" :aria-describedby="describedBy"
              :invalid="invalid" autofocus @update:model-value="searchError = ''" />
          </template>
        </AppField>
        <CmButton type="submit" variant="secondary">{{ t('media.search_submit') }}</CmButton>
      </form>

      <p v-if="loading" role="status">{{ t('ui.loading') }}</p>
      <div v-else-if="error">
        <p id="theme-published-page-result-status" role="alert" tabindex="-1">{{ error }}</p>
        <CmButton type="button" variant="secondary" size="sm" @click="load(page, true)">{{ t('ui.try_again') }}</CmButton>
      </div>
      <template v-else-if="!searchError">
        <ul v-if="items.length" class="published-page-picker__results" :aria-label="t('theme.published_pages')">
          <li v-for="(item, index) in items" :key="item.path">
            <div>
              <strong>{{ item.title }}</strong>
              <p :id="`theme-published-page-path-${index}`">{{ item.path }}</p>
            </div>
            <CmButton :id="pages === 1 && index === 0 ? 'theme-published-page-result-status' : undefined"
              type="button" size="sm" variant="secondary" :aria-label="t('media.select_named', { name: item.title })"
              :aria-describedby="`theme-published-page-path-${index}`" @click="emit('choose', item.path)">
              {{ t('media.select') }}
            </CmButton>
          </li>
        </ul>
        <p v-else id="theme-published-page-result-status" role="status" tabindex="-1">
          {{ t(query ? 'theme.published_pages_no_matches' : 'theme.published_pages_empty') }}
        </p>
        <nav v-if="items.length && pages > 1" class="published-page-picker__pagination" :aria-label="t('theme.published_pages')">
          <CmButton type="button" size="sm" variant="secondary" :disabled="page <= 1" @click="load(page - 1, true)">
            {{ t('ui.previous') }}
          </CmButton>
          <span id="theme-published-page-result-status" tabindex="-1">
            {{ t('table.page_summary', { page: formatNumber(page), total: formatNumber(pages) }) }}
          </span>
          <CmButton type="button" size="sm" variant="secondary" :disabled="page >= pages" @click="load(page + 1, true)">
            {{ t('ui.next') }}
          </CmButton>
        </nav>
      </template>
    </div>
    <template #footer>
      <CmButton type="button" variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</CmButton>
    </template>
  </CmDialog>
</template>

<style scoped>
.published-page-picker { display: grid; min-inline-size: 0; gap: var(--cm-space-3); overflow-wrap: anywhere; }
.published-page-picker :is(p, ul) { margin: 0; }
.published-page-picker__search, .published-page-picker__pagination, .published-page-picker__results li {
  display: flex;
  flex-wrap: wrap;
  gap: var(--cm-space-2);
}
.published-page-picker__search { align-items: end; }
.published-page-picker__search > :first-child { flex: 1 1 12rem; min-inline-size: 0; }
.published-page-picker__results { display: grid; gap: var(--cm-space-3); padding: 0; list-style: none; }
.published-page-picker__results li { align-items: center; justify-content: space-between; }
.published-page-picker__results li:not(:last-child) { padding-block-end: var(--cm-space-3); border-block-end: 1px solid var(--cm-color-border-default); }
.published-page-picker__pagination { align-items: center; }
</style>
