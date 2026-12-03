<script setup>
import { CmButton } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/i18n.js';

defineProps({
  operation: Object,
  unknown: Boolean,
  allowEnable: Boolean,
  operationId: { type: String, default: '' },
});
defineEmits(['refresh', 'enable']);
</script>

<template>
  <div v-if="operation || unknown" class="extension-status">
    <div role="status" aria-live="polite">
      <strong v-if="operation">{{ t('operation.' + operation.phase) }}</strong>
      <p v-if="operation?.phase === 'recovery_required'">{{ t('operation.operator_recovery') }}</p>
      <p v-if="unknown">{{ t('operation.status_unconfirmed') }}</p>
      <small v-if="operation?.extension">{{ operation.extension }}</small>
      <code v-if="operation?.id || operationId">{{ operation?.id || operationId }}</code>
    </div>
    <div class="extension-status__actions">
      <CmButton v-if="unknown || ['prepared', 'applying', 'verified'].includes(operation?.phase)"
        type="button" variant="secondary" @click="$emit('refresh')">
        {{ t('operation.refresh_status') }}
      </CmButton>
      <CmButton v-if="allowEnable && operation?.can_enable_target" type="button" @click="$emit('enable', $event)">
        {{ t('operation.enable_target') }}
      </CmButton>
    </div>
  </div>
</template>

<style scoped>
.extension-status {
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
.extension-status code {
  display: block;
}
.extension-status__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--cm-space-2);
}
.extension-status__actions :deep(.cm-button) {
  min-inline-size: 0;
  max-inline-size: 100%;
}
.extension-status__actions :deep(.cm-button__label) {
  white-space: normal;
  overflow-wrap: anywhere;
}
</style>
