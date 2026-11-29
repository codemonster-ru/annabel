<script setup>
import { nextTick, ref, watch } from 'vue';
import { CmAlert, CmButton, CmInput } from '@codemonster-ru/ui-vue';
import CmField from '../../../../resources/js/components/AppField.vue';
import AppSetupLayout from './components/AppSetupLayout.vue';
import AppProgressBar from './components/AppProgressBar.vue';
import SetupStepAdministrator from './components/SetupStepAdministrator.vue';
import SetupStepDatabase from './components/SetupStepDatabase.vue';
import SetupStepLicense from './components/SetupStepLicense.vue';
import SetupStepRequirements from './components/SetupStepRequirements.vue';
import agreement from '../content/license-agreement.txt?raw';
import { useSetupFlow } from './composables/useSetupFlow';

const props = defineProps({ boot: { type: Object, required: true } });
const {
  step, title, token, target, username, password, adminUsername, adminEmail, adminPassword, confirmation,
  licenseAccepted, requirements, status, busy, message, needsRefresh, blocked, errors, submit,
} = useSetupFlow(props.boot);
const titleElement = ref(null);

watch(step, async () => {
  await nextTick();
  titleElement.value?.focus();
});

const phases = {
  migrations: 'Preparing the database schema',
  seeds: 'Initializing site defaults',
  administrator: 'Creating the first administrator',
  verify: 'Checking readiness',
};
</script>

<template>
  <AppSetupLayout as="form" :aria-busy="busy" @submit.prevent="submit" method="post">
    <template #brand>
      <span class="setup-brand__name">Annabel</span>
    </template>
    <template #title>
      <span ref="titleElement" tabindex="-1">{{ title }}</span>
    </template>

    <div class="setup-form">
      <CmField v-if="step === 'authorize'" label="Installation token" required v-slot="{ controlId }">
        <CmInput :id="controlId" v-model="token" type="password" required maxlength="64" spellcheck="false" autocomplete="off" />
      </CmField>
      <SetupStepRequirements
        v-else-if="step === 'requirements'"
        :checks="requirements?.checks || []"
        :passed="Boolean(requirements?.passed)"
        :loading="busy"
      />
      <SetupStepLicense v-else-if="step === 'license'" v-model:accepted="licenseAccepted" :agreement="agreement" />
      <SetupStepDatabase v-else-if="step === 'database' && target" :target="target" v-model:username="username" v-model:password="password" />
      <SetupStepAdministrator
        v-else-if="step === 'administrator'"
        v-model:admin-username="adminUsername"
        v-model:admin-email="adminEmail"
        v-model:admin-password="adminPassword"
        v-model:admin-password-confirmation="confirmation"
      />
      <div v-else-if="step === 'progress'" class="setup-step">
        <p aria-live="polite">{{ phases[status?.phase] }}</p>
        <AppProgressBar v-if="busy" indeterminate label="Installation progress" />
      </div>
      <p v-else-if="step === 'closed'">Sign in if installation has already completed.</p>
      <p v-else-if="step === 'installed'" role="status">Annabel is ready. Sign in with the administrator account you created.</p>

      <CmAlert v-if="message || status?.error" tone="danger" title="Setup needs attention">
        <span role="alert">{{ message || errors[status.error] || errors.operation_failed }}</span>
      </CmAlert>
    </div>

    <template #actions>
      <a v-if="step === 'installed' || step === 'closed'" href="/admin/login">Sign in to Admin</a>
      <CmButton
        v-else-if="!blocked || needsRefresh"
        type="submit"
        :loading="busy"
        :disabled="busy || (step === 'license' && !licenseAccepted)"
      >
        {{ needsRefresh ? 'Refresh status'
          : step === 'authorize' ? 'Authorize'
          : step === 'requirements' && !requirements?.passed ? 'Recheck'
          : step === 'administrator' ? 'Create administrator'
          : step === 'database' ? 'Start installation'
          : 'Continue' }}
      </CmButton>
    </template>
  </AppSetupLayout>
</template>
