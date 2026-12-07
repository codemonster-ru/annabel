<script setup>
import { computed, onMounted, ref } from 'vue';
import { CmAlert, CmButton, CmInput } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/i18n.js';
import AppDataTable from '../../../../../resources/js/components/AppDataTable.vue';
import AppField from '../../../../../resources/js/components/AppField.vue';
import { useLatestAdminRead } from '../../../../Admin/resources/js/support/adminApi.js';
import { firstError, focusFormError } from '../../../../Admin/resources/js/support/errors.js';

const props = defineProps({
  actionsLabel: { type: String, required: true },
});
const emit = defineEmits(['csrf-token']);
const columns = computed(() => [
  { key: 'name', header: t('ui.name'), verticalAlign: 'middle' },
  { key: 'slug', header: t('publication.category_slug'), verticalAlign: 'middle' },
  ...(props.actionsLabel ? [{ key: 'actions', header: props.actionsLabel, width: '1%', verticalAlign: 'middle' }] : []),
]);
const allowedSizes = [10, 25, 50];
const items = ref([]);
const search = ref('');
const searchFields = ref(null);
const query = ref('');
const page = ref(1);
const size = ref(10);
const total = ref(0);
const loading = ref(true);
const error = ref('');
const queryError = ref('');
const beginRead = useLatestAdminRead();

async function load(target = page.value, pageSize = size.value) {
  const read = beginRead();
  loading.value = true;
  error.value = '';
  queryError.value = '';
  const parameters = new URLSearchParams({ q: query.value, page: String(target), per_page: String(pageSize) });

  try {
    const response = await read.request('/admin/publication-categories/data?' + parameters);
    if (!read.current()) return;
    const data = response.payload;

    if (!response.ok) {
      if (response.status === 422) {
        queryError.value = firstError(data.errors, 'q');
        if (queryError.value) return;
      }
      throw new Error(data.message || t('publication.categories_load_error'));
    }

    if (!Array.isArray(data.items) || !Number.isSafeInteger(data.total) || data.total < 0
      || !allowedSizes.includes(data.perPage) || !Number.isSafeInteger(data.page)
      || data.page < 1 || data.page > Math.max(1, Math.ceil(data.total / data.perPage))) {
      throw new Error(t('ui.the_server_returned_an_invalid_response'));
    }

    items.value = data.items;
    total.value = data.total;
    page.value = data.page;
    size.value = data.perPage;
    if (typeof data.csrfToken === 'string') emit('csrf-token', data.csrfToken);
  } catch (exception) {
    if (read.current()) error.value = exception instanceof Error ? exception.message : t('publication.categories_load_error');
  } finally {
    if (read.current()) {
      loading.value = false;
      if (queryError.value) void focusFormError(searchFields.value);
    }
  }
}

function applySearch() {
  query.value = search.value.trim();
  void load(1);
}

function changePage(target) {
  if (!loading.value && target !== page.value) void load(target);
}

function changeSize(target) {
  if (!loading.value && target !== size.value) void load(1, target);
}

function focusSearch() {
  searchFields.value?.querySelector('input')?.focus();
}

defineExpose({ load, focusSearch });
onMounted(() => load());
</script>

<template>
  <div class="publication-category-list">
    <div ref="searchFields" class="publication-category-list__search">
      <AppField :label="t('publication.search_categories')" :error="queryError">
        <template #default="{ controlId, describedBy, invalid }">
          <CmInput :id="controlId" v-model="search" type="search" :aria-describedby="describedBy" :invalid="invalid"
            @update:model-value="queryError = ''" @keydown.enter.prevent="applySearch" />
        </template>
      </AppField>
      <CmButton type="button" variant="secondary" @click="applySearch">{{ t('media.search_submit') }}</CmButton>
    </div>
    <CmAlert v-if="error" tone="danger" :title="t('publication.categories_load_error')">
      {{ error }}
      <CmButton type="button" variant="secondary" size="sm" @click="load()">{{ t('ui.try_again') }}</CmButton>
    </CmAlert>
    <AppDataTable :columns="columns" :rows="items" :caption="t('publication.categories')" :loading="loading"
      :failed="Boolean(error || queryError)" :empty-text="t(query ? 'publication.categories_no_matches' : 'publication.categories_empty')"
      pagination :page="page" :page-size="size" :total-rows="total" @update:page="changePage" @update:page-size="changeSize">
      <template #cell-actions="{ row }"><slot name="actions" :category="row" /></template>
    </AppDataTable>
  </div>
</template>

<style scoped>
.publication-category-list { display: grid; min-inline-size: 0; gap: var(--cm-space-3); overflow-wrap: anywhere; }
.publication-category-list__search { display: flex; flex-wrap: wrap; align-items: end; gap: var(--cm-space-2); }
.publication-category-list__search > :first-child { flex: 1 1 12rem; min-inline-size: 0; }
</style>
