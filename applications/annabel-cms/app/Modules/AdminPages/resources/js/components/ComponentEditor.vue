<script setup>
import { computed, nextTick, ref } from 'vue';
import { CmButton } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/componentI18n.js';
import ComponentField from './ComponentField.vue';
import MediaPicker from './MediaPicker.vue';
import { copyValue, initialObject, move } from './componentFields.js';

const props = defineProps({
  definitions: { type: Array, required: true },
  errors: { type: Object, required: true },
  disabled: Boolean,
  canChooseMedia: Boolean,
});
const document = defineModel({ type: Object, required: true });
const choice = ref('');
const announcement = ref('');
const definitions = computed(() => new Map(props.definitions.map((item) => [item.id, item])));
const availableDefinitions = computed(() => props.definitions.filter((item) => item.id !== 'annabel/media' || props.canChooseMedia));
const pendingRemoval = ref(null);
const at = (block) => 'content_document.blocks.' + block.id;
const hasErrors = (block) => Object.keys(props.errors).some((key) => key.startsWith(at(block)));

function withFocus(id) {
  void nextTick(() => window.document.getElementById(id)?.focus());
}

function append() {
  const definition = availableDefinitions.value.find((item) => item.id === choice.value);
  if (!definition || document.value.blocks.length >= 128) return;
  const block = {
    id: window.crypto.randomUUID(), type: definition.id, schemaVersion: definition.schemaVersion,
    data: initialObject(definition.dataSchema), settings: initialObject(definition.settingsSchema),
  };
  document.value.blocks.push(block);
  withFocus('editor-' + block.id);
}

function reorder(index, direction) {
  const id = document.value.blocks[index].id;
  move(document.value.blocks, index, direction);
  announcement.value = t('component.moved', { position: index + direction + 1 });
  withFocus('editor-' + id);
}

function duplicate(index) {
  if (document.value.blocks.length >= 128 || (document.value.blocks[index].type === 'annabel/media' && !props.canChooseMedia)) return;
  const block = { ...copyValue(document.value.blocks[index]), id: window.crypto.randomUUID() };
  document.value.blocks.splice(index + 1, 0, block);
  withFocus('editor-' + block.id);
}

function remove(index) {
  document.value.blocks.splice(index, 1);
  pendingRemoval.value = null;
  const next = document.value.blocks[index] ?? document.value.blocks.at(-1);
  withFocus(next ? 'editor-' + next.id : 'component-picker');
}
</script>

<template>
  <section class="components-editor" :aria-label="t('component.structured')">
    <p class="components-editor__status" aria-live="polite">{{ announcement }}</p>
    <p v-if="errors.content_document?.[0]" role="alert">{{ errors.content_document[0] }}</p>
    <div class="components-editor__actions">
      <label for="component-picker">{{ t('component.choose') }}</label>
      <select id="component-picker" v-model="choice" :disabled="disabled">
        <option value="" disabled>{{ t('component.choose') }}</option>
        <option v-for="definition in availableDefinitions" :key="definition.id" :value="definition.id">{{ definition.name }}</option>
      </select>
      <CmButton type="button" :disabled="disabled || !choice || document.blocks.length >= 128" @click="append">{{ t('component.add') }}</CmButton>
    </div>
    <ol class="components-editor__blocks">
      <li v-for="(block, index) in document.blocks" :key="block.id">
        <details :open="hasErrors(block) || undefined">
          <summary :id="'editor-' + block.id">{{ definitions.get(block.type)?.name ?? block.type }}</summary>
          <p v-if="!definitions.has(block.type)" role="alert">{{ t('component.unavailable') }}</p>
          <template v-else>
            <template v-for="field in definitions.get(block.type).dataSchema" :key="'data-' + field.key">
              <MediaPicker v-if="block.type === 'annabel/media' && field.key === 'mediaId'" v-model="block.data.mediaId"
                :label="field.label" :error="errors[at(block) + '.data.mediaId']?.[0]" :disabled="disabled || !canChooseMedia" />
              <ComponentField v-else v-model="block.data[field.key]" :field="field"
                :path="at(block) + '.data.' + field.key" :errors="errors" :disabled="disabled" />
            </template>
            <ComponentField v-for="field in definitions.get(block.type).settingsSchema" :key="'settings-' + field.key"
              v-model="block.settings[field.key]" :field="field" :path="at(block) + '.settings.' + field.key" :errors="errors" :disabled="disabled" />
          </template>
        </details>
        <div v-if="pendingRemoval === block.id" class="components-editor__actions">
          <p>{{ t('component.remove_confirm') }}</p>
          <CmButton type="button" variant="danger" :disabled="disabled" @click="remove(index)">{{ t('component.remove') }}</CmButton>
          <CmButton type="button" variant="secondary" @click="pendingRemoval = null">{{ t('ui.cancel') }}</CmButton>
        </div>
        <div v-else class="components-editor__actions">
          <CmButton type="button" variant="secondary" :disabled="disabled || index === 0" @click="reorder(index, -1)">{{ t('component.up') }}</CmButton>
          <CmButton type="button" variant="secondary" :disabled="disabled || index === document.blocks.length - 1" @click="reorder(index, 1)">{{ t('component.down') }}</CmButton>
          <CmButton type="button" variant="secondary" :disabled="disabled || document.blocks.length >= 128 || (block.type === 'annabel/media' && !canChooseMedia)" @click="duplicate(index)">{{ t('component.duplicate') }}</CmButton>
          <CmButton type="button" variant="secondary" :disabled="disabled" @click="pendingRemoval = block.id">{{ t('component.remove') }}</CmButton>
        </div>
      </li>
    </ol>
  </section>
</template>

<style scoped>
.components-editor, .components-editor__blocks { display: grid; grid-template-columns: minmax(0, 1fr); min-width: 0; gap: .75rem; }
.components-editor__blocks { margin: 0; padding-inline-start: 1.25rem; }
.components-editor__blocks > li { padding-block: .5rem; }
.components-editor__blocks summary { cursor: pointer; font-weight: 600; padding-block: .5rem; }
.components-editor__actions { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.components-editor__status:empty { margin: 0; height: 0; }
</style>
