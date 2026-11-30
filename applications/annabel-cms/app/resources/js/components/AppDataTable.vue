<script setup>
import { t, formatNumber } from '../i18n.js';
import { computed } from 'vue';
import { CmButton, CmTable } from '@codemonster-ru/ui-vue';

const props = defineProps({
  columns: { type: Array, required: true },
  rows: { type: Array, default: () => [] },
  rowKey: { type: String, default: 'id' },
  visibleColumnKeys: { type: Array, default: null },
  caption: { type: String, default: '' },
  density: { type: String, default: 'default' },
  striped: { type: Boolean, default: false },
  columnDividers: { type: Boolean, default: false },
  stickyHeader: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  failed: { type: Boolean, default: false },
  pagination: { type: Boolean, default: false },
  page: { type: Number, default: 1 },
  pageSize: { type: Number, default: 10 },
  totalRows: { type: Number, default: 0 },
  emptyText: { type: String, default: t('ui.no_data') },
  loadingText: { type: String, default: t('ui.loading') },
});

const emit = defineEmits(['update:page', 'update:pageSize']);
const pageSizes = [10, 25, 50];
const visibleColumns = computed(() => {
  if (!props.visibleColumnKeys) return props.columns;
  const visible = new Set(props.visibleColumnKeys);
  return props.columns.filter((column) => visible.has(column.key));
});
const pageCount = computed(() => Math.max(1, Math.ceil(props.totalRows / props.pageSize)));
const stateText = computed(() => {
  if (props.loading) return props.loadingText;
  if (props.failed) return t('error.unable_to_load_data');
  return props.rows.length === 0 ? props.emptyText : '';
});

function cellStyle(column) {
  return {
    inlineSize: column.width,
    minInlineSize: column.minWidth,
    maxInlineSize: column.maxWidth,
    textAlign: column.align === 'center' ? 'center' : column.align === 'end' ? 'end' : undefined,
    verticalAlign: column.verticalAlign,
    whiteSpace: column.nowrap ? 'nowrap' : undefined,
  };
}

function changePage(nextPage) {
  const next = Math.min(pageCount.value, Math.max(1, nextPage));
  if (next !== props.page) emit('update:page', next);
}

function changePageSize(event) {
  emit('update:pageSize', Number(event.target.value));
  if (props.page !== 1) emit('update:page', 1);
}
</script>

<template>
  <div class="app-data-table">
    <CmTable
      class="app-data-table__viewport"
      role="region"
      tabindex="0"
      :aria-label="caption || t('ui.table_results')"
      :caption="caption"
      :density="density"
      :striped="striped"
      :column-dividers="columnDividers"
      :sticky-header="stickyHeader"
      :aria-busy="loading || undefined"
    >
      <template #header>
        <tr>
          <th v-for="column in visibleColumns" :key="column.key" scope="col" :style="cellStyle(column)">
            <slot :name="`header-${column.key}`" :column="column">{{ column.header }}</slot>
          </th>
        </tr>
      </template>
      <tr v-if="stateText">
        <td class="app-data-table__state" :colspan="visibleColumns.length"><span role="status">{{ stateText }}</span></td>
      </tr>
      <tr v-for="(row, rowIndex) in stateText ? [] : rows" :key="String(row[rowKey])">
        <td v-for="column in visibleColumns" :key="column.key" :style="cellStyle(column)">
          <slot
            :name="`cell-${column.key}`"
            :row="row"
            :column="column"
            :value="row[column.key]"
            :row-index="rowIndex"
          >{{ row[column.key] ?? '' }}</slot>
        </td>
      </tr>
    </CmTable>

    <nav v-if="pagination" class="app-data-table__pagination" :aria-label="t('ui.table_pagination')">
      <label class="app-data-table__page-size">
        <span>{{ t('ui.rows_per_page') }}</span>
        <select :value="pageSize" :disabled="loading" @change="changePageSize">
          <option v-for="size in pageSizes" :key="size" :value="size">{{ formatNumber(size) }}</option>
        </select>
      </label>
      <span class="app-data-table__page-summary" aria-live="polite">
        {{ t('table.page_summary', { page: formatNumber(page), total: formatNumber(pageCount) }) }}
      </span>
      <div class="app-data-table__page-actions">
        <CmButton variant="secondary" size="sm" :disabled="loading || page <= 1" @click="changePage(page - 1)">{{ t('ui.previous') }}</CmButton>
        <CmButton variant="secondary" size="sm" :disabled="loading || page >= pageCount" @click="changePage(page + 1)">{{ t('ui.next') }}</CmButton>
      </div>
    </nav>
  </div>
</template>

<style scoped>
.app-data-table { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--cm-space-3); min-inline-size: 0; }
/* CmTable 2.0.2 passes attributes to its outer wrapper. Let that wrapper own scrolling. */
.app-data-table__viewport { overflow: auto; }
.app-data-table__viewport:focus-visible { outline-offset: -2px; }
.app-data-table__viewport :deep(.cm-table__scroll) { overflow: visible; }
.app-data-table__state { padding: var(--cm-space-6); color: var(--cm-color-text-muted); text-align: center; }
.app-data-table__pagination { display: flex; align-items: center; justify-content: flex-end; gap: var(--cm-space-3); flex-wrap: wrap; }
.app-data-table__page-size { display: flex; align-items: center; gap: var(--cm-space-2); color: var(--cm-color-text-muted); }
.app-data-table__page-size select { min-height: var(--cm-control-height-sm); padding-inline: var(--cm-space-2); color: var(--cm-color-text-primary); background: var(--cm-color-background-surface); border: var(--cm-border-width) solid var(--cm-color-border-default); border-radius: var(--cm-radius-control-tight); }
.app-data-table__page-summary { color: var(--cm-color-text-muted); }
.app-data-table__page-actions { display: flex; gap: var(--cm-space-2); }
</style>
