<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { computed } from 'vue';
import { CmButton, CmIcon, CmSwitch, useCmTheme } from '@codemonster-ru/ui-vue';
import { moon, sun } from '@codemonster-ru/ui-icons';

const props = defineProps({
  variant: {
    type: String,
    default: 'switch',
    validator: value => ['switch', 'button'].includes(value),
  },
  buttonVariant: {
    type: String,
    default: 'secondary',
  },
  size: {
    type: String,
    default: 'md',
  },
});

const theme = useCmTheme();

const checked = computed(() => theme.resolvedTheme.value === 'dark');
const icon = computed(() => (checked.value ? moon : sun));
const label = computed(() => (checked.value ? t('ui.switch_to_light_theme') : t('ui.switch_to_dark_theme')));

function updateTheme(value) {
  theme.setTheme(value ? 'dark' : 'light');
}
</script>

<template>
  <CmButton
    v-if="props.variant === 'button'"
    class="app-theme-switch"
    :variant="props.buttonVariant"
    :size="props.size"
    :aria-label="label"
    @click="updateTheme(!checked)"
  >
    <CmIcon :icon="icon" aria-hidden="true" />
  </CmButton>
  <CmSwitch
    v-else
    class="app-theme-switch"
    :model-value="checked"
    :size="props.size"
    :aria-label="label"
    @update:model-value="updateTheme"
  />
</template>
