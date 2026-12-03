<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { useId, watch } from 'vue';
import { CmButton, CmDialog } from '@codemonster-ru/ui-vue';

const props = defineProps({
  open: Boolean,
  title: {
    type: String,
    required: true,
  },
  description: {
    type: String,
    default: '',
  },
  confirmLabel: {
    type: String,
    default: t('ui.confirm'),
  },
  cancelLabel: {
    type: String,
    default: t('ui.cancel'),
  },
  confirmVariant: {
    type: String,
    default: 'danger',
  },
  loading: Boolean,
  disabled: Boolean,
  wrapContent: Boolean,
  returnFocus: { type: Function, default: null },
  closeOnConfirm: {
    type: Boolean,
    default: true,
  },
});

const emit = defineEmits(['update:open', 'confirm', 'cancel']);
const id = `app-confirm-${useId().replaceAll(':', '')}`;

watch(() => props.open, (open, wasOpen) => {
  if (open || !wasOpen || !props.returnFocus) return;
  requestAnimationFrame(() => {
    const trigger = props.returnFocus?.();
    if (!props.open && trigger?.isConnected) trigger.focus({ preventScroll: true });
  });
}, { flush: 'post' });

function close() {
  if (props.loading) return;
  emit('cancel');
  emit('update:open', false);
}

function confirm() {
  if (props.loading || props.disabled) return;
  emit('confirm');
  if (props.closeOnConfirm) emit('update:open', false);
}
</script>

<template>
  <CmDialog
    :id="id"
    :class="{ 'app-confirm-dialog--wrapped': wrapContent }"
    :open="open"
    :title="title"
    :description="description"
    :close-label="t('ui.close')"
    :dismissible="!loading"
    @update:open="$event ? emit('update:open', true) : close()"
  >
    <slot />
    <template #footer>
      <div class="app-confirm-dialog__actions" :class="{ 'app-confirm-dialog__actions--wrapped': wrapContent }">
        <CmButton variant="secondary" :disabled="loading" :autofocus="!loading" @click="close">
          {{ cancelLabel }}
        </CmButton>
        <CmButton :variant="confirmVariant" :loading="loading" :disabled="disabled" @click="confirm">
          {{ confirmLabel }}
        </CmButton>
      </div>
    </template>
  </CmDialog>
</template>

<style scoped>
.app-confirm-dialog__actions--wrapped {
  flex-wrap: wrap;
}

.app-confirm-dialog--wrapped :deep(.cm-dialog__description),
.app-confirm-dialog--wrapped :deep(.cm-button__label) {
  white-space: normal;
  overflow-wrap: anywhere;
}
</style>
