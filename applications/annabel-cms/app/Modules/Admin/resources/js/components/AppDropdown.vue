<script setup>
import { useId } from 'vue';
import { CmDropdown, CmPopover } from '@codemonster-ru/ui-vue';

defineProps({
  label: { type: String, required: true },
  placement: { type: String, default: 'bottom-start' },
  disclosure: Boolean,
});

const id = `admin-overlay-${useId()}`;
</script>

<template>
  <component
    :is="disclosure ? CmPopover : CmDropdown"
    :id="id"
    :label="label"
    :placement="placement"
    v-bind="disclosure ? { focusOnOpen: true } : {}"
    teleport-to="body"
    trigger-as-child
  >
    <template #trigger><slot name="trigger" /></template>
    <template #default="scope"><slot v-bind="scope" /></template>
  </component>
</template>
