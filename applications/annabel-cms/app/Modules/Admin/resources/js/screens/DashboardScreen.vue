<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { CmCard } from '@codemonster-ru/ui-vue';

defineProps({ user: { type: Object, default: null } });
</script>

<template>
  <CmCard>
    <div class="dashboard-welcome">
      <h2>{{ t('ui.welcome_to_annabel') }}</h2>
      <p>{{ t('ui.choose_a_section_from_the_navigation_to_manage') }}</p>
    </div>
  </CmCard>
</template>

<style scoped>
.dashboard-welcome {
  display: grid;
  gap: var(--cm-space-3);
}

.dashboard-welcome h2,
.dashboard-welcome p {
  margin: 0;
}

.dashboard-welcome p {
  color: var(--cm-color-text-muted);
}
</style>
