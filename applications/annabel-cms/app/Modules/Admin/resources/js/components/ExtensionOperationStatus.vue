<script setup>
import { CmButton, CmLink } from '@codemonster-ru/ui-vue';
import { locale, t } from '../../../../../resources/js/i18n.js';

const docs = 'https://github.com/codemonster-ru/annabel/blob/main/docs/cms/';
const labels = locale === 'ru'
  ? {
    revision: 'Ревизия',
    history: 'История операции',
    omitted: 'Показаны доступные последние этапы. Полная история хранится в журнале операции.',
    procedure: 'Процедуры ANN-007',
    recovery: 'Восстановление по ANN-007',
  }
  : {
    revision: 'Revision',
    history: 'Operation history',
    omitted: 'Showing available recent checkpoints. The operation journal keeps the complete history.',
    procedure: 'ANN-007 procedures',
    recovery: 'ANN-007 recovery',
  };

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
      <code v-if="operation?.id || operationId" class="extension-status__id">{{ operation?.id || operationId }}</code>
      <small v-if="operation?.revision">{{ labels.revision }} {{ operation.revision }}</small>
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
    <details v-if="operation?.history?.checkpoints?.length || operation?.history?.omitted">
      <summary>{{ labels.history }}</summary>
      <p v-if="operation.history.omitted">{{ labels.omitted }}</p>
      <ol>
        <li v-for="(checkpoint, index) in operation.history.checkpoints" :key="index">
          {{ t('operation.' + checkpoint.phase) }}
          <code>{{ checkpoint.step }}</code>
          <time :datetime="checkpoint.at">{{ checkpoint.at.replace('T', ' ').replace('Z', ' UTC') }}</time>
        </li>
      </ol>
    </details>
    <div v-if="operation?.history || unknown" class="extension-status__actions">
      <CmLink :href="docs + 'extension-lifecycle-standard.md'" target="_blank" rel="noopener noreferrer">{{ labels.procedure }}</CmLink>
      <CmLink :href="docs + 'extension-lifecycle-recovery.md'" target="_blank" rel="noopener noreferrer">{{ labels.recovery }}</CmLink>
    </div>
  </div>
</template>

<style scoped>
.extension-status {
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
.extension-status__id {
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
