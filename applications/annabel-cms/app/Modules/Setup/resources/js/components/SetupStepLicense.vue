<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { CmCheckbox } from '@codemonster-ru/ui-vue';
import AppFieldset from './AppFieldset.vue';
import AppPanel from './AppPanel.vue';

const props = defineProps({
  agreement: {
    type: String,
    default: '',
  },
  translation: { type: String, default: '' },
  accepted: {
    type: Boolean,
    default: false,
  },
  error: {
    type: String,
    default: '',
  },
});

const emit = defineEmits([
  'update:accepted',
  'clear-errors',
]);

function updateAccepted(event) {
  emit('clear-errors');
  emit('update:accepted', event);
}
</script>

<template>
  <div class="setup-step">
    <p class="setup-muted">
      {{ t('ui.please_review_the_license_terms_before_continuing') }}
    </p>

    <AppPanel>
      <template v-if="translation">
        <p>{{ t('ui.license_translation') }}</p>
        <pre class="setup-license" lang="ru">{{ translation }}</pre>
      </template>
      <pre class="setup-license" lang="en">{{ agreement }}</pre>
    </AppPanel>

    <AppFieldset :error="error" v-slot="{ describedBy, invalid }">
      <CmCheckbox
        class="setup-license-confirm"
        :model-value="accepted"
        :aria-describedby="describedBy"
        :invalid="invalid"
        :label="t('ui.i_have_read_and_accept_the_license_terms')"
        @update:model-value="updateAccepted"
      />
    </AppFieldset>
  </div>
</template>
