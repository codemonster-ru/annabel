<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { requestAdmin } from '../support/adminApi.js';
import { ref } from 'vue';
import { CmAlert } from '@codemonster-ru/ui-vue';
import { CmButton } from '@codemonster-ru/ui-vue';
import { CmInput } from '@codemonster-ru/ui-vue';
import { CmLink } from '@codemonster-ru/ui-vue';
import AppThemeSwitch from '../components/AppThemeSwitch.vue';
import AuthFooter from '../components/AuthFooter.vue';
import AppAuthLayout from '../components/AppAuthLayout.vue';
import { firstError, focusFormError } from '../support/errors';

const props = defineProps({
  emailResetAvailable: Boolean,
  csrfToken: {
    type: String,
    required: true,
  },
});

const email = ref('');
const notice = ref('');
const error = ref('');
const errors = ref({});
const form = ref(null);
const loading = ref(false);
const minimumLoaderDuration = 500;

async function requestPasswordReset() {
  if (!props.emailResetAvailable || loading.value) {
    return;
  }

  loading.value = true;
  const loaderStartedAt = Date.now();

  const body = new FormData();
  body.append('_token', props.csrfToken);
  body.append('email', email.value);

  try {
    const response = await requestAdmin('/admin/forgot-password', {
      method: 'POST', body,
    });
    const payload = response.payload;

    if (!response.ok) {
      if (response.status === 422) {
        notice.value = '';
        error.value = '';
        errors.value = payload.errors || {};
        void focusFormError(form.value);
        return;
      }

      notice.value = '';
      errors.value = {};
      error.value = payload.message || t('error.unable_to_send_reset_link');
      return;
    }

    error.value = '';
    errors.value = {};
    notice.value = payload.message || t('ui.if_an_admin_account_with_that_email_exists');
  } catch (e) {
    notice.value = '';
    errors.value = {};
    error.value = t('error.unable_to_send_reset_link_please_try_again');
  } finally {
    const remainingDuration = minimumLoaderDuration - (Date.now() - loaderStartedAt);

    if (remainingDuration > 0) {
      await new Promise((resolve) => window.setTimeout(resolve, remainingDuration));
    }

    loading.value = false;
  }
}

function submitOnEnter(event) {
  if (event.isComposing || !(event.target instanceof HTMLInputElement)) {
    return;
  }

  event.preventDefault();
  requestPasswordReset();
}
</script>

<template>
  <AppAuthLayout
    class="admin-auth-layout"
    :title="t('ui.reset_your_password')"
    :description="t('ui.enter_your_admin_account_email')"
  >
    <AppThemeSwitch class="auth-panel__theme" variant="switch" size="sm" />

    <form ref="form" class="auth-form" method="post" action="/admin/forgot-password" novalidate @submit.prevent="requestPasswordReset" @keydown.enter="submitOnEnter">
      <CmAlert v-if="!emailResetAvailable" tone="info" :title="t('ui.email_recovery_is_unavailable_contact_your_administrator')" />
      <CmAlert v-if="error" tone="danger" :title="t('ui.password_recovery')">
        {{ error }}
      </CmAlert>

      <CmAlert v-if="notice" tone="info" :title="t('ui.password_recovery')">
        {{ notice }}
      </CmAlert>

      <div v-if="emailResetAvailable" class="field">
        <label for="reset-email">{{ t('ui.email') }}</label>
        <CmInput
          id="reset-email"
          v-model="email"
          type="email"
          autocomplete="email"
          :invalid="Boolean(firstError(errors, 'email'))"
          :aria-describedby="firstError(errors, 'email') ? 'reset-email-error' : undefined"
        />
        <p v-if="firstError(errors, 'email')" id="reset-email-error" class="field__error">
          {{ firstError(errors, 'email') }}
        </p>
      </div>

      <div class="auth-form__back">
        <span class="auth-form__back-label">{{ t('ui.back_to') }}</span>
        <CmLink href="/admin/login" underline="none">
          {{ t('ui.sign_in_2') }}
        </CmLink>
      </div>

      <CmButton v-if="emailResetAvailable" class="auth-form__submit" type="submit" :loading="loading" :disabled="loading">
        {{ loading ? t('ui.sending') : t('ui.send_reset_link') }}
      </CmButton>
    </form>

    <template #footer>
      <AuthFooter />
    </template>
  </AppAuthLayout>
</template>
