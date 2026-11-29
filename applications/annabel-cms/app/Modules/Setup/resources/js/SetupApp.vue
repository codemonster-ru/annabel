<script setup>
import { locale, t } from '../../../../resources/js/i18n.js';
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
import translatedAgreement from '../content/license-agreement.ru.txt?raw';
import { useSetupFlow } from './composables/useSetupFlow';

const props = defineProps({ boot: { type: Object, required: true } });
const {
  step, title, token, target, username, password, adminUsername, adminEmail, adminPassword, confirmation,
  licenseAccepted, requirements, status, busy, message, needsRefresh, blocked, errors, submit,
} = useSetupFlow(props.boot);
const titleElement = ref(null);

function changeSetupLocale(event) {
  document.cookie = `annabel-setup-locale=${event.target.value}; Path=/setup; SameSite=Lax; Secure; Max-Age=31536000`;
  window.location.reload();
}

watch(step, async () => {
  await nextTick();
  titleElement.value?.focus();
});

const phases = {
  migrations: t('ui.preparing_the_database_schema'),
  seeds: t('ui.initializing_site_defaults'),
  administrator: t('ui.creating_the_first_administrator'),
  verify: t('ui.checking_readiness'),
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
      <label v-if="step === 'authorize'">
        {{ t('ui.setup_language') }}
        <select :value="boot.interfaceLocale || 'en'" @change="changeSetupLocale">
          <option value="en" lang="en">English</option>
          <option value="ru" lang="ru">Русский</option>
        </select>
      </label>
      <CmField v-if="step === 'authorize'" :label="t('ui.installation_token')" required v-slot="{ controlId }">
        <CmInput :id="controlId" v-model="token" type="password" required maxlength="64" spellcheck="false" autocomplete="off" />
      </CmField>
      <SetupStepRequirements
        v-else-if="step === 'requirements'"
        :checks="requirements?.checks || []"
        :passed="Boolean(requirements?.passed)"
        :loading="busy"
      />
      <SetupStepLicense
        v-else-if="step === 'license'"
        v-model:accepted="licenseAccepted"
        :agreement="agreement"
        :translation="locale === 'ru' ? translatedAgreement : ''"
      />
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
        <AppProgressBar v-if="busy" indeterminate :label="t('ui.installation_progress')" />
      </div>
      <p v-else-if="step === 'closed'">{{ t('ui.sign_in_if_installation_has_already_completed') }}</p>
      <p v-else-if="step === 'installed'" role="status">{{ t('ui.annabel_is_ready_sign_in_with_the_administrator') }}</p>

      <CmAlert v-if="message || status?.error" tone="danger" :title="t('ui.setup_needs_attention')">
        <span role="alert">{{ message || errors[status.error] || errors.operation_failed }}</span>
      </CmAlert>
    </div>

    <template #actions>
      <a v-if="step === 'installed' || step === 'closed'" href="/admin/login">{{ t('ui.sign_in_to_admin') }}</a>
      <CmButton
        v-else-if="!blocked || needsRefresh"
        type="submit"
        :loading="busy"
        :disabled="busy || (step === 'license' && !licenseAccepted)"
      >
        {{ needsRefresh ? t('ui.refresh_status')
          : step === 'authorize' ? t('ui.authorize')
          : step === 'requirements' && !requirements?.passed ? t('ui.recheck')
          : step === 'administrator' ? t('ui.create_administrator')
          : step === 'database' ? t('ui.start_installation')
          : t('ui.continue') }}
      </CmButton>
    </template>
  </AppSetupLayout>
</template>
