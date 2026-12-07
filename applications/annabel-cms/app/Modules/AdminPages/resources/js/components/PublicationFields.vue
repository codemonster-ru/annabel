<script setup>
import { computed, nextTick, ref } from 'vue';
import { CmButton, CmInput, CmTextarea } from '@codemonster-ru/ui-vue';
import { t } from '../../../../../resources/js/i18n.js';
import AppField from '../../../../../resources/js/components/AppField.vue';
import { firstError } from '../../../../Admin/resources/js/support/errors.js';
import MediaPicker from './MediaPicker.vue';
import PublicationCategoryPicker from './PublicationCategoryPicker.vue';

const props = defineProps({
  disabled: Boolean,
  classificationLocked: Boolean,
  canViewMedia: Boolean,
  errors: { type: Object, required: true },
});
const publication = defineModel({ type: Object, required: true });
const cover = ref(null);
const errorFor = (field) => firstError(props.errors, 'publication.' + field);
const coverPreview = computed(() => props.canViewMedia && /^[0-9a-f]{32}$/.test(publication.value.cover_media_id)
  ? '/admin/media/' + publication.value.cover_media_id + '/preview'
  : '');

function clearCover() {
  publication.value.cover_media_id = '';
  void nextTick(() => (cover.value?.querySelector('[aria-haspopup="dialog"]:not(:disabled)') ?? cover.value)?.focus());
}
</script>

<template>
  <AppField :label="t('publication.author')" :description="t('publication.author_hint')" :error="errorFor('author')">
    <template #default="{ controlId, describedBy, invalid }">
      <CmInput :id="controlId" v-model="publication.author" :aria-describedby="describedBy"
        :invalid="invalid" :disabled="disabled" />
    </template>
  </AppField>
  <AppField :label="t('publication.excerpt')" :error="errorFor('excerpt')">
    <template #default="{ controlId, describedBy, invalid }">
      <CmTextarea :id="controlId" v-model="publication.excerpt" rows="3" :aria-describedby="describedBy"
        :invalid="invalid" :disabled="disabled" />
    </template>
  </AppField>
  <PublicationCategoryPicker v-model="publication.categories" :error="errorFor('category_ids')"
    :disabled="disabled || classificationLocked" />
  <div ref="cover" class="publication-fields__cover" tabindex="-1">
    <img v-if="coverPreview" :src="coverPreview" alt="" width="96" height="72" />
    <MediaPicker v-if="canViewMedia" v-model="publication.cover_media_id" :label="t('publication.cover')"
      :error="errorFor('cover_media_id')" :disabled="disabled || classificationLocked" images />
    <template v-else>
      <span>{{ t('publication.cover') }}</span>
      <span v-if="publication.cover_media_id">{{ t('media.selected') }}</span>
      <p v-if="errorFor('cover_media_id')" role="alert" tabindex="-1">{{ errorFor('cover_media_id') }}</p>
    </template>
    <CmButton v-if="publication.cover_media_id" type="button" size="sm" variant="secondary"
      :disabled="disabled" @click="clearCover">{{ t('publication.remove_cover') }}</CmButton>
  </div>
</template>

<style scoped>
.publication-fields__cover { display: grid; justify-items: start; min-inline-size: 0; gap: var(--cm-space-2); }
.publication-fields__cover img { display: block; max-inline-size: 100%; object-fit: contain; }
</style>
