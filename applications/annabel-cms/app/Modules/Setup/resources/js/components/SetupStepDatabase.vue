<script setup>
import { CmAlert, CmInput } from '@codemonster-ru/ui-vue';
import CmField from '../../../../../resources/js/components/AppField.vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';

defineProps({ target: { type: Object, required: true } });
const username = defineModel('username', { type: String, required: true });
const password = defineModel('password', { type: String, required: true });
</script>

<template>
  <div class="setup-step">
    <CmAlert tone="info" title="Approved database">
      {{ target.host }}:{{ target.port }} / {{ target.database }}
    </CmAlert>

    <div class="setup-fields setup-fields--credentials">
      <CmField label="Database username" required v-slot="{ controlId }">
        <CmInput :id="controlId" v-model="username" required autocomplete="off" />
      </CmField>
      <CmField label="Database password" v-slot="{ controlId }">
        <AppInput :id="controlId" v-model="password" type="password" autocomplete="off" password-reveal />
      </CmField>
    </div>
  </div>
</template>
