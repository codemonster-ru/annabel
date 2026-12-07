<script setup>
import { computed, nextTick, ref, useId } from 'vue';
import { CmButton, CmDialog } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/i18n.js';
import MediaBrowser from './MediaBrowser.vue';

const props = defineProps({
  label: { type: String, default: '' },
  error: { type: String, default: '' },
  disabled: Boolean,
  images: Boolean,
});
const value = defineModel({ type: String, required: true });
const open = ref(false);
const selected = ref(null);
const fieldId = `media-picker-${useId().replaceAll(':', '')}`;
const fieldLabel = computed(() => props.label || t('media.file'));
const chooseLabel = computed(() => t(props.images ? 'publication.choose_image' : 'media.choose_file'));
const changeLabel = computed(() => t(props.images ? 'publication.change_image' : 'media.change_file'));
const selectedName = computed(() => selected.value?.id === value.value ? selected.value.name : '');

function close() {
  open.value = false;
  void nextTick(() => document.getElementById(fieldId)?.focus());
}

function choose(item) {
  if (props.disabled) return;
  selected.value = item;
  value.value = item.id;
  close();
}
</script>

<template>
  <div class="media-picker">
    <span :id="`${fieldId}-label`">{{ fieldLabel }}</span>
    <span v-if="value" :id="`${fieldId}-selected`">{{ selectedName || t('media.selected') }}</span>
    <p v-if="error" :id="`${fieldId}-error`" role="alert">{{ error }}</p>
    <CmButton :id="fieldId" type="button" variant="secondary" :disabled="disabled"
      :aria-describedby="`${fieldId}-label ${error ? `${fieldId}-error` : value ? `${fieldId}-selected` : ''}`.trim()"
      :aria-invalid="error ? true : undefined" aria-haspopup="dialog" @click="open = true">
      {{ value ? changeLabel : chooseLabel }}
    </CmButton>
    <CmDialog :id="`${fieldId}-dialog`" :open="open" :title="chooseLabel" :close-label="t('ui.close')"
      @update:open="$event ? open = true : close()">
      <MediaBrowser v-if="open" :disabled="disabled" :images="images">
        <template #actions="{ item }">
          <span v-if="item.id === value">{{ t('media.selected') }}</span>
          <CmButton v-else type="button" size="sm" variant="secondary" :disabled="disabled"
            :aria-label="t('media.select_named', { name: item.name })" @click="choose(item)">
            {{ t('media.select') }}
          </CmButton>
        </template>
      </MediaBrowser>
      <template #footer><CmButton type="button" variant="secondary" @click="close">{{ t('ui.cancel') }}</CmButton></template>
    </CmDialog>
  </div>
</template>

<style scoped>
.media-picker { display: grid; justify-items: start; gap: var(--cm-space-2); overflow-wrap: anywhere; }
.media-picker p { margin: 0; color: var(--cm-color-status-danger-subtle-foreground); }
</style>
