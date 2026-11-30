<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { requestAdmin } from '../support/adminApi.js';
import { ref } from 'vue';
import { CmAlert } from '@codemonster-ru/ui-vue';
import { CmButton } from '@codemonster-ru/ui-vue';
import { CmLink } from '@codemonster-ru/ui-vue';
import AppThemeSwitch from '../components/AppThemeSwitch.vue';
import AuthFooter from '../components/AuthFooter.vue';
import AppAuthLayout from '../components/AppAuthLayout.vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';
import { firstError, focusFormError } from '../support/errors';

const props = defineProps({
  csrfToken: {
    type: String,
    required: true,
  },
  changingPassword: Boolean,
  resetToken: {
    type: String,
    required: true,
  },
});

const currentPassword = ref('');
const password = ref('');
const passwordConfirmation = ref('');
const error = ref('');
const errors = ref({});
const form = ref(null);
const loading = ref(false);
const minimumLoaderDuration = 500;

async function submitResetPassword() {
  if (loading.value) {
    return;
  }

  loading.value = true;
  const loaderStartedAt = Date.now();

  const body = new FormData();
  body.append('_token', props.csrfToken);
  if (props.changingPassword) {
    body.append('current_password', currentPassword.value);
  } else {
    body.append('token', props.resetToken);
  }
  body.append('password', password.value);
  body.append('password_confirmation', passwordConfirmation.value);

  try {
    const response = await requestAdmin(props.changingPassword ? '/admin/password' : '/admin/reset-password', {
      method: 'POST', body,
    });
    const payload = response.payload;

    if (!response.ok) {
      if (response.status === 422) {
        errors.value = payload.errors || {};
        void focusFormError(form.value);
        error.value = firstError(errors.value, 'token') || payload.message || t('error.unable_to_update_password');
        return;
      }

      errors.value = {};
      error.value = payload.message || t('error.unable_to_reset_password');
      return;
    }

    window.location.assign(payload.redirect || '/admin/login');
  } catch (e) {
    errors.value = {};
    error.value = t('error.unable_to_reset_password_please_try_again');
  } finally {
    const remainingDuration = minimumLoaderDuration - (Date.now() - loaderStartedAt);

    if (remainingDuration > 0) {
      await new Promise((resolve) => window.setTimeout(resolve, remainingDuration));
    }

    loading.value = false;
  }
}

async function signOut() {
  if (loading.value) return;
  loading.value = true;
  error.value = '';
  const body = new FormData();
  body.append('_token', props.csrfToken);

  try {
    const response = await requestAdmin('/admin/logout', { method: 'POST', body });
    if (!response.ok && response.status !== 401) throw new Error(t('error.unable_to_sign_out'));
    window.location.assign('/admin/login');
  } catch {
    error.value = t('error.unable_to_sign_out_please_try_again');
  } finally {
    loading.value = false;
  }
}

function submitOnEnter(event) {
  if (event.isComposing || !(event.target instanceof HTMLInputElement)) {
    return;
  }

  event.preventDefault();
  submitResetPassword();
}
</script>

<template>
  <AppAuthLayout
    class="admin-auth-layout"
    :title="t('ui.choose_a_new_password')"
    :description="t('ui.create_a_new_password_for_your_admin_account')"
  >
    <AppThemeSwitch class="auth-panel__theme" variant="switch" size="sm" />

    <form ref="form" class="auth-form" method="post" :action="changingPassword ? '/admin/password' : '/admin/reset-password'" novalidate @submit.prevent="submitResetPassword" @keydown.enter="submitOnEnter">
      <CmAlert v-if="error" tone="danger" :title="t('ui.reset_password_failed')">
        {{ error }}
      </CmAlert>

      <div v-if="changingPassword" class="field">
        <label for="current-password">{{ t('ui.current_password') }}</label>
        <AppInput
          id="current-password"
          v-model="currentPassword"
          type="password"
          autocomplete="current-password"
          :invalid="Boolean(firstError(errors, 'current_password'))"
          :aria-describedby="firstError(errors, 'current_password') ? 'current-password-error' : undefined"
        />
        <p v-if="firstError(errors, 'current_password')" id="current-password-error" class="field__error">
          {{ firstError(errors, 'current_password') }}
        </p>
      </div>

      <div class="field">
        <label for="new-password">{{ t('ui.new_password') }}</label>
        <AppInput
          id="new-password"
          v-model="password"
          type="password"
          autocomplete="new-password"
          password-reveal
          :invalid="Boolean(firstError(errors, 'password'))"
          :aria-describedby="firstError(errors, 'password') ? 'new-password-error' : undefined"
        />
        <p v-if="firstError(errors, 'password')" id="new-password-error" class="field__error">
          {{ firstError(errors, 'password') }}
        </p>
      </div>

      <div class="field">
        <label for="new-password-confirmation">{{ t('ui.confirm_new_password') }}</label>
        <AppInput
          id="new-password-confirmation"
          v-model="passwordConfirmation"
          type="password"
          autocomplete="new-password"
          password-reveal
          :invalid="Boolean(firstError(errors, 'password_confirmation'))"
          :aria-describedby="firstError(errors, 'password_confirmation') ? 'new-password-confirmation-error' : undefined"
        />
        <p v-if="firstError(errors, 'password_confirmation')" id="new-password-confirmation-error" class="field__error">
          {{ firstError(errors, 'password_confirmation') }}
        </p>
      </div>

      <CmButton v-if="changingPassword" type="button" variant="secondary" :disabled="loading" @click="signOut">{{ t('ui.sign_out') }}</CmButton>
      <div v-else class="auth-form__back">
        <span class="auth-form__back-label">{{ t('ui.back_to') }}</span>
        <CmLink href="/admin/login" underline="none">
          {{ t('ui.sign_in_2') }}
        </CmLink>
      </div>

      <CmButton class="auth-form__submit" type="submit" :loading="loading" :disabled="loading">
        {{ loading ? t('ui.updating') : t('ui.update_password') }}
      </CmButton>
    </form>

    <template #footer>
      <AuthFooter />
    </template>
  </AppAuthLayout>
</template>
