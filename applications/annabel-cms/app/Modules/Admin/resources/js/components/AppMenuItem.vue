<script setup>
import { CmIcon } from '@codemonster-ru/ui-vue';

const props = defineProps({
  label: {
    type: String,
    required: true,
  },
  icon: {
    type: Object,
    default: null,
  },
  href: {
    type: String,
    default: '',
  },
  tone: {
    type: String,
    default: 'default',
  },
  disabled: Boolean,
});

const emit = defineEmits(['select']);

function select(event) {
  if (props.disabled) {
    event.preventDefault();
    return;
  }
  const menu = event.currentTarget.closest('[role="menu"]');
  const trigger = document.getElementById(menu?.getAttribute('aria-labelledby') || '');
  emit('select', trigger);
}
</script>

<template>
  <component
    :is="href ? 'a' : 'button'"
    :class="['app-menu__item', { 'app-menu__item--danger': tone === 'danger' }]"
    :type="href ? undefined : 'button'"
    :href="href && !disabled ? href : undefined"
    role="menuitem"
    :disabled="!href && disabled ? true : undefined"
    :aria-disabled="href && disabled ? 'true' : undefined"
    tabindex="-1"
    @click="select"
  >
    <CmIcon v-if="icon" :icon="icon" aria-hidden="true" />
    <span>{{ label }}</span>
  </component>
</template>
