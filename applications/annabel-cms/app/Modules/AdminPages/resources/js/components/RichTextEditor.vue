<script setup>
import { computed, ref } from 'vue';
import { CmButton, CmInput, CmTextarea } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/componentI18n.js';
import { move } from './componentFields.js';

defineProps({ disabled: Boolean });
const value = defineModel({ type: Object, required: true });
const kind = ref('p');
const paste = ref('');
const nodeTypes = ['p', 'h2', 'h3', 'quote', 'ul', 'ol', 'codeBlock'];
const markTypes = ['text', 'em', 'strong', 'code', 'link'];
const segment = (text = '') => ({ type: 'text', text });
const nodes = computed(() => value.value.nodes.reduce((total, node) => total + 1
  + (node.children?.length ?? 0) + (node.items?.reduce((sum, items) => sum + 1 + items.length, 0) ?? 0), 0));
const nodeCost = computed(() => kind.value === 'codeBlock' ? 1 : ['ul', 'ol'].includes(kind.value) ? 3 : 2);
const pasteLines = computed(() => paste.value.split(/\r\n|\r|\n/).filter((line) => line !== ''));

function addNode() {
  if (nodes.value + nodeCost.value > 200) return;
  const type = kind.value;
  if (type === 'codeBlock') value.value.nodes.push({ type, text: '' });
  else if (type === 'ul' || type === 'ol') value.value.nodes.push({ type, items: [[segment()]] });
  else value.value.nodes.push({ type, children: [segment()] });
}

function pasteParagraphs() {
  const lines = pasteLines.value;
  if (nodes.value + lines.length * 2 > 200) return;
  value.value.nodes.push(...lines.map((line) => ({ type: 'p', children: [segment(line)] })));
  paste.value = '';
}

function editMark(item, type) {
  item.type = type;
  if (type === 'link') item.url ??= '';
  else delete item.url;
}
</script>

<template>
  <div class="rich-editor">
    <ol class="rich-editor__nodes">
      <li v-for="(node, nodeIndex) in value.nodes" :key="nodeIndex">
        <fieldset :disabled="disabled">
          <legend>{{ t('component.rich_' + node.type) }} {{ nodeIndex + 1 }}</legend>
          <label v-if="node.type === 'codeBlock'">
            {{ t('component.rich_code') }}
            <CmTextarea v-model="node.text" :rows="4" />
          </label>
          <template v-else>
            <div v-for="(items, index) in node.items ?? [node.children]" :key="index" class="rich-editor__segments">
              <div v-for="(item, itemIndex) in items" :key="itemIndex" class="rich-editor__segment">
                <select :aria-label="t('component.rich_mark')" :value="item.type" @change="editMark(item, $event.target.value)">
                  <option v-for="type in markTypes" :key="type" :value="type">{{ t('component.rich_' + type) }}</option>
                </select>
                <CmInput v-model="item.text" :aria-label="t('component.rich_text')" />
                <CmInput v-if="item.type === 'link'" v-model="item.url" :aria-label="t('component.rich_url')" />
                <CmButton type="button" variant="secondary" :disabled="items.length < 2"
                  @click="items.splice(itemIndex, 1)">{{ t('component.remove') }}</CmButton>
              </div>
              <div class="rich-editor__actions">
                <CmButton type="button" variant="secondary" :disabled="items.length >= 32 || nodes + 1 > 200"
                  @click="items.push(segment())">{{ t('component.rich_add_text') }}</CmButton>
                <CmButton v-if="node.items" type="button" variant="secondary" :disabled="node.items.length < 2"
                  @click="node.items.splice(index, 1)">{{ t('component.rich_remove_item') }}</CmButton>
              </div>
            </div>
            <CmButton v-if="node.items" type="button" variant="secondary" :disabled="node.items.length >= 32 || nodes + 2 > 200"
              @click="node.items.push([segment()])">{{ t('component.add_item') }}</CmButton>
          </template>
          <div class="rich-editor__actions">
            <CmButton type="button" variant="secondary" :disabled="nodeIndex === 0" @click="move(value.nodes, nodeIndex, -1)">{{ t('component.up') }}</CmButton>
            <CmButton type="button" variant="secondary" :disabled="nodeIndex === value.nodes.length - 1" @click="move(value.nodes, nodeIndex, 1)">{{ t('component.down') }}</CmButton>
            <CmButton type="button" variant="secondary" @click="value.nodes.splice(nodeIndex, 1)">{{ t('component.remove') }}</CmButton>
          </div>
        </fieldset>
      </li>
    </ol>
    <div class="rich-editor__actions">
      <label>
        {{ t('component.rich_format') }}
        <select v-model="kind" :disabled="disabled">
          <option v-for="type in nodeTypes" :key="type" :value="type">{{ t('component.rich_' + type) }}</option>
        </select>
      </label>
      <CmButton type="button" variant="secondary" :disabled="disabled || nodes + nodeCost > 200" @click="addNode">{{ t('component.rich_add_section') }}</CmButton>
    </div>
    <details>
      <summary>{{ t('component.rich_paste') }}</summary>
      <CmTextarea v-model="paste" :aria-label="t('component.rich_paste')" :rows="4" :disabled="disabled" />
      <CmButton type="button" variant="secondary" :disabled="disabled || !pasteLines.length || nodes + pasteLines.length * 2 > 200"
        @click="pasteParagraphs">{{ t('component.rich_insert') }}</CmButton>
    </details>
  </div>
</template>

<style scoped>
.rich-editor, .rich-editor__nodes, .rich-editor__segments, .rich-editor fieldset { display: grid; grid-template-columns: minmax(0, 1fr); min-width: 0; gap: .75rem; }
.rich-editor__nodes { margin: 0; padding-inline-start: 1.25rem; }
.rich-editor__actions, .rich-editor__segment { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; min-width: 0; }
.rich-editor__actions > label { min-width: 0; max-width: 100%; }
</style>
