<script setup>
import { t } from '../../../../../resources/js/i18n.js';
defineProps({
  screen: {
    type: String,
    required: true,
  },
});
</script>

<template>
  <p class="field__error">
    {{ t('screen.missing', { screen }) }}
  </p>
</template>
