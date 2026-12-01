<script setup>
import { computed } from 'vue';
import { CmButton, CmCheckbox, CmInput, CmTextarea } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/componentI18n.js';
import AppField from '../../../../../resources/js/components/AppField.vue';
import RichTextEditor from './RichTextEditor.vue';
import { initialValue, move } from './componentFields.js';

const props = defineProps({
  field: { type: Object, required: true },
  path: { type: String, required: true },
  errors: { type: Object, required: true },
  disabled: Boolean,
});
const value = defineModel();
const optional = computed(() => !props.field.required && !Object.hasOwn(props.field, 'default'));
const error = computed(() => props.errors[props.path]?.[0] || '');
const label = computed(() => props.field.label || t('component.item'));

function setScalar(text) {
  if (props.field.type === 'integer' && /^-?(0|[1-9][0-9]*)$/.test(text) && Number.isSafeInteger(Number(text))) {
    value.value = Number(text);
  } else {
    value.value = text;
  }
}
</script>

<template>
  <div class="component-field">
    <label v-if="optional" class="component-field__optional">
      <CmCheckbox :model-value="value !== undefined" :disabled="disabled"
        @update:model-value="value = $event ? initialValue(field) : undefined" />
      {{ t('component.include', { label }) }}
    </label>
    <template v-if="value !== undefined">
      <label v-if="field.nullable" class="component-field__optional">
        <CmCheckbox :model-value="value === null" :disabled="disabled"
          @update:model-value="value = $event ? null : initialValue(field, false)" />
        {{ t('component.null_value', { label }) }}
      </label>
      <fieldset v-if="value !== null && (field.type === 'object' || field.type === 'list' || field.type === 'richText')"
        :disabled="disabled" :aria-invalid="Boolean(error)">
        <legend>{{ label }}</legend>
        <p v-if="error" role="alert">{{ error }}</p>
        <template v-if="field.type === 'object'">
          <ComponentField v-for="child in field.fields" :key="child.key" v-model="value[child.key]"
            :field="child" :path="path + '.' + child.key" :errors="errors" :disabled="disabled" />
        </template>
        <template v-else-if="field.type === 'list'">
          <ol class="component-field__items">
            <li v-for="(item, index) in value" :key="index">
              <ComponentField v-model="value[index]" :field="field.item" :path="path + '.' + index"
                :errors="errors" :disabled="disabled" />
              <div class="component-field__actions">
                <CmButton type="button" variant="secondary" :disabled="disabled || index === 0" @click="move(value, index, -1)">{{ t('component.up') }}</CmButton>
                <CmButton type="button" variant="secondary" :disabled="disabled || index === value.length - 1" @click="move(value, index, 1)">{{ t('component.down') }}</CmButton>
                <CmButton type="button" variant="secondary" :disabled="disabled || value.length <= (field.minItems ?? 0)" @click="value.splice(index, 1)">{{ t('component.remove') }}</CmButton>
              </div>
            </li>
          </ol>
          <CmButton type="button" variant="secondary" :disabled="disabled || value.length >= field.maxItems"
            @click="value.push(initialValue(field.item))">{{ t('component.add_item') }}</CmButton>
        </template>
        <RichTextEditor v-else v-model="value" :disabled="disabled" />
      </fieldset>
      <AppField v-else-if="value !== null" :label="label" :error="error" :required="field.required">
        <template #default="{ controlId, describedBy, invalid }">
          <CmTextarea v-if="field.type === 'multiline'" :id="controlId" v-model="value" :rows="4"
            :aria-describedby="describedBy" :invalid="invalid" :disabled="disabled" />
          <CmCheckbox v-else-if="field.type === 'boolean'" :id="controlId" v-model="value"
            :aria-describedby="describedBy" :disabled="disabled" />
          <select v-else-if="field.type === 'enum'" :id="controlId" v-model="value" :aria-describedby="describedBy"
            :aria-invalid="invalid" :disabled="disabled">
            <option v-for="option in field.values" :key="option" :value="option">{{ option }}</option>
          </select>
          <CmInput v-else :id="controlId" :model-value="String(value)" :aria-describedby="describedBy"
            :inputmode="field.type === 'integer' ? 'numeric' : field.type === 'decimal' ? 'decimal' : undefined"
            :invalid="invalid" :disabled="disabled" @update:model-value="setScalar" />
        </template>
      </AppField>
    </template>
  </div>
</template>

<style scoped>
.component-field { display: grid; grid-template-columns: minmax(0, 1fr); min-width: 0; gap: .5rem; }
.component-field fieldset { min-width: 0; display: grid; grid-template-columns: minmax(0, 1fr); gap: .75rem; }
.component-field__optional { display: flex; align-items: center; gap: .5rem; }
.component-field__items { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; margin: 0; padding-inline-start: 1.25rem; }
.component-field__actions { display: flex; flex-wrap: wrap; gap: .5rem; margin-block-start: .5rem; }
</style>
