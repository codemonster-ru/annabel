<script setup>
import { computed } from 'vue';
import { t } from '../../../../../resources/js/i18n.js';

const props = defineProps({ plan: { type: Object, required: true } });
const observed = computed(() => props.plan.observations || {});
const dependencies = computed(() => [...new Set([
  ...Object.keys(observed.value.dependencies || {}),
  ...(observed.value.reverseDependencies || []),
])]);

function reason(code) {
  const key = 'operation.blocker.' + code;
  const message = t(key);
  return message === key ? t('operation.blocker.other', { code }) : message;
}
</script>

<template>
  <div class="extension-plan" aria-live="polite">
    <p v-if="plan.source">{{ t('operation.source') }} {{ plan.source.version }} <code>{{ plan.source.digest }}</code></p>
    <p v-if="plan.target">{{ t('operation.target') }} {{ plan.target.version }} <code>{{ plan.target.digest }}</code></p>
    <p v-if="dependencies.length">{{ t('ui.dependencies') }} {{ dependencies.join(', ') }}</p>
    <p v-if="observed.references">{{ t('operation.references', { count: observed.references.count }) }}</p>
    <p v-if="observed.grants">{{ t('operation.grants', { count: observed.grants.count }) }}</p>
    <p v-if="observed.maintenance">{{ t('operation.maintenance') }}</p>
    <ul v-if="plan.blockers?.length">
      <li v-for="blocker in plan.blockers" :key="blocker">{{ reason(blocker) }}</li>
    </ul>
  </div>
</template>

<style scoped>
.extension-plan {
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
.extension-plan code {
  display: block;
}
</style>
