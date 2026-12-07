<script setup>
import { computed, nextTick, ref, useId } from 'vue';
import { CmButton, CmCheckbox, CmDialog } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/i18n.js';
import AppField from '../../../../../resources/js/components/AppField.vue';
import PublicationCategoryList from './PublicationCategoryList.vue';

const props = defineProps({
  disabled: Boolean,
  error: { type: String, default: '' },
});
const categories = defineModel({ type: Array, required: true });
const pickerId = 'publication-categories-' + useId().replaceAll(':', '');
const open = ref(false);
const selected = computed(() => new Set(categories.value.map((category) => category.id)));
const full = computed(() => selected.value.size >= 32);

function focusPicker() {
  void nextTick(() => document.getElementById(pickerId)?.focus());
}

function change(category, checked) {
  if (props.disabled || selected.value.has(category.id) === checked || (checked && full.value)) return;
  categories.value = checked
    ? [...categories.value, { id: category.id, name: category.name, slug: category.slug }]
    : categories.value.filter((item) => item.id !== category.id);
}

function remove(category) {
  change(category, false);
  focusPicker();
}

function close() {
  open.value = false;
  focusPicker();
}
</script>

<template>
  <AppField :control-id="pickerId" :label="t('publication.categories')" :error="error">
    <template #default="{ controlId, describedBy, invalid }">
      <div class="publication-category-picker">
        <ul v-if="categories.length" class="publication-category-picker__selected">
          <li v-for="category in categories" :key="category.id">
            <span>{{ category.name }}</span>
            <CmButton v-if="!disabled" type="button" size="sm" variant="ghost"
              :aria-label="t('publication.remove_category', { name: category.name })" @click="remove(category)">
              {{ t('publication.remove') }}
            </CmButton>
          </li>
        </ul>
        <CmButton :id="controlId" type="button" variant="secondary" :aria-describedby="describedBy"
          :aria-label="t('publication.choose_categories')" :aria-invalid="invalid || undefined"
          aria-haspopup="dialog" :disabled="disabled" @click="open = true">
          {{ t('publication.choose_categories') }}
        </CmButton>
      </div>
    </template>
  </AppField>
  <CmDialog :id="pickerId + '-dialog'" :open="open" :title="t('publication.choose_categories')" :close-label="t('ui.close')"
    @update:open="$event ? open = true : close()">
    <div v-if="open" role="group" :aria-label="t('publication.categories')">
      <p v-if="full" role="status">{{ t('publication.category_limit') }}</p>
      <PublicationCategoryList :actions-label="t('media.select')">
        <template #actions="{ category }">
          <CmCheckbox :model-value="selected.has(category.id)" :disabled="disabled || (!selected.has(category.id) && full)"
            :aria-label="t('media.select_named', { name: category.name })" @update:model-value="change(category, $event)" />
        </template>
      </PublicationCategoryList>
    </div>
    <template #footer><CmButton type="button" variant="secondary" @click="close">{{ t('ui.close') }}</CmButton></template>
  </CmDialog>
</template>

<style scoped>
.publication-category-picker { display: grid; justify-items: start; gap: var(--cm-space-2); min-inline-size: 0; }
.publication-category-picker__selected { margin: 0; padding-inline-start: var(--cm-space-5); overflow-wrap: anywhere; }
.publication-category-picker__selected li + li { margin-block-start: var(--cm-space-1); }
.publication-category-picker__selected :deep(button) { margin-inline-start: var(--cm-space-1); }
</style>
