<script setup>
import { t, formatNumber } from '../../../../../resources/js/i18n.js';
import { requestAdmin } from '../support/adminApi.js';
import { ref } from 'vue';
import { CmAlert } from '@codemonster-ru/ui-vue';
import { CmButton } from '@codemonster-ru/ui-vue';
import { CmCheckbox } from '@codemonster-ru/ui-vue';
import { CmInput } from '@codemonster-ru/ui-vue';
import { CmLink } from '@codemonster-ru/ui-vue';
import AppThemeSwitch from '../components/AppThemeSwitch.vue';
import AuthFooter from '../components/AuthFooter.vue';
import AppAuthLayout from '../components/AppAuthLayout.vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';
import { firstError, focusFormError } from '../support/errors';

const props = defineProps({
  emailResetAvailable: Boolean,
  csrfToken: {
    type: String,
    required: true,
  },
});

const loginValue = ref('');
const password = ref('');
const remember = ref(false);
const error = ref('');
const errors = ref({});
const form = ref(null);
const loading = ref(false);
const minimumLoaderDuration = 500;

async function login() {
  if (loading.value) {
    return;
  }

  loading.value = true;
  const loaderStartedAt = Date.now();

  const body = new FormData();
  body.append('_token', props.csrfToken);
  body.append('login', loginValue.value);
  body.append('password', password.value);
  body.append('remember', remember.value ? '1' : '0');

  try {
    const response = await requestAdmin('/admin/login', {
      method: 'POST', body,
    });
    const payload = response.payload;

    if (!response.ok) {
      if (response.status === 422) {
        error.value = '';
        errors.value = payload.errors || {};
        void focusFormError(form.value);
        return;
      }

      errors.value = {};

      if (response.status === 429) {
        const retryAfter = response.retryAfter;
        error.value = Number.isFinite(retryAfter) && retryAfter > 0
          ? t('login.throttled', { seconds: formatNumber(retryAfter) })
          : t('ui.too_many_sign_in_attempts_please_try_again');
        return;
      }

      error.value = payload.message || t('ui.sign_in_failed');
      return;
    }

    window.location.assign(payload.redirect || '/admin');
  } catch (e) {
    error.value = t('error.unable_to_sign_in_please_try_again');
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
  login();
}
</script>

<template>
  <AppAuthLayout
    class="admin-auth-layout"
    title="Annabel"
    :description="t('ui.sign_in_to_your_admin_panel')"
  >
    <AppThemeSwitch class="auth-panel__theme" variant="switch" size="sm" />

    <form ref="form" class="auth-form" method="post" action="/admin/login" novalidate @submit.prevent="login" @keydown.enter="submitOnEnter">
      <CmAlert v-if="error" tone="danger" :title="t('ui.sign_in_failed')">
        {{ error }}
      </CmAlert>

      <div class="field">
        <label for="login">{{ t('ui.username_or_email') }}</label>
        <CmInput
          id="login"
          v-model="loginValue"
          type="text"
          autocomplete="username"
          :invalid="Boolean(firstError(errors, 'login'))"
          :aria-describedby="firstError(errors, 'login') ? 'login-error' : undefined"
        />
        <p v-if="firstError(errors, 'login')" id="login-error" class="field__error">
          {{ firstError(errors, 'login') }}
        </p>
      </div>

      <div class="field">
        <label for="password">{{ t('ui.password') }}</label>
        <AppInput
          id="password"
          v-model="password"
          type="password"
          autocomplete="current-password"
          password-reveal
          :invalid="Boolean(firstError(errors, 'password'))"
          :aria-describedby="firstError(errors, 'password') ? 'password-error' : undefined"
        />
        <p v-if="firstError(errors, 'password')" id="password-error" class="field__error">
          {{ firstError(errors, 'password') }}
        </p>
      </div>

      <div class="auth-form__actions">
        <CmCheckbox class="auth-form__remember" v-model="remember" :label="t('ui.remember_me')" />
        <CmLink v-if="emailResetAvailable" href="/admin/forgot-password" underline="none">
          {{ t('ui.forgot_password') }}
        </CmLink>
      </div>

      <CmButton class="auth-form__submit" type="submit" :loading="loading" :disabled="loading">
        {{ loading ? t('ui.signing_in') : t('ui.sign_in') }}
      </CmButton>
    </form>

    <template #footer>
      <AuthFooter />
    </template>
  </AppAuthLayout>
</template>
