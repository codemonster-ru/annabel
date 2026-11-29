<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { CmAlert, CmButton } from '@codemonster-ru/ui-vue';

function reload() {
  window.location.reload();
}
</script>

<template>
  <CmAlert tone="danger" :title="t('error.unable_to_load_this_screen')">
    <CmButton variant="secondary" @click="reload">{{ t('ui.reload_this_screen') }}</CmButton>
  </CmAlert>
</template>
