<script setup>
import { ref } from 'vue';
import { CmAlert } from '@codemonster-ru/ui-vue';
import { CmButton } from '@codemonster-ru/ui-vue';
import { CmLink } from '@codemonster-ru/ui-vue';
import AppThemeSwitch from '../components/AppThemeSwitch.vue';
import AuthFooter from '../components/AuthFooter.vue';
import AppAuthLayout from '../components/AppAuthLayout.vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';
import { firstError } from '../support/errors';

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
    const response = await fetch(props.changingPassword ? '/admin/password' : '/admin/reset-password', {
      method: 'POST',
      headers: { Accept: 'application/json' },
      body,
      credentials: 'same-origin',
    });
    const payload = await response.json();

    if (!response.ok) {
      if (response.status === 422) {
        errors.value = payload.errors || {};
        error.value = firstError(errors.value, 'token') || payload.message || 'Unable to update password.';
        return;
      }

      errors.value = {};
      error.value = payload.message || 'Unable to reset password.';
      return;
    }

    window.location.assign(payload.redirect || '/admin/login');
  } catch (e) {
    errors.value = {};
    error.value = 'Unable to reset password. Please try again.';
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
    const response = await fetch('/admin/logout', { method: 'POST', headers: { Accept: 'application/json' }, body, credentials: 'same-origin' });
    if (!response.ok && response.status !== 401) throw new Error('Unable to sign out.');
    window.location.assign('/admin/login');
  } catch {
    error.value = 'Unable to sign out. Please try again.';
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
    title="Choose a new password"
    description="Create a new password for your admin account"
  >
    <AppThemeSwitch class="auth-panel__theme" variant="switch" size="sm" />

    <form class="auth-form" method="post" :action="changingPassword ? '/admin/password' : '/admin/reset-password'" novalidate @submit.prevent="submitResetPassword" @keydown.enter="submitOnEnter">
      <CmAlert v-if="error" tone="danger" title="Reset password failed">
        {{ error }}
      </CmAlert>

      <div v-if="changingPassword" class="field">
        <label for="current-password">Current password</label>
        <AppInput id="current-password" v-model="currentPassword" type="password" autocomplete="current-password" />
      </div>

      <div class="field">
        <label for="new-password">New password</label>
        <AppInput
          id="new-password"
          v-model="password"
          type="password"
          autocomplete="new-password"
          password-reveal
          :invalid="Boolean(firstError(errors, 'password'))"
        />
        <p v-if="firstError(errors, 'password')" class="field__error">
          {{ firstError(errors, 'password') }}
        </p>
      </div>

      <div class="field">
        <label for="new-password-confirmation">Confirm new password</label>
        <AppInput
          id="new-password-confirmation"
          v-model="passwordConfirmation"
          type="password"
          autocomplete="new-password"
          password-reveal
          :invalid="Boolean(firstError(errors, 'password_confirmation'))"
        />
        <p v-if="firstError(errors, 'password_confirmation')" class="field__error">
          {{ firstError(errors, 'password_confirmation') }}
        </p>
      </div>

      <CmButton v-if="changingPassword" type="button" variant="secondary" :disabled="loading" @click="signOut">Sign out</CmButton>
      <div v-else class="auth-form__back">
        <span class="auth-form__back-label">Back to</span>
        <CmLink href="/admin/login" underline="none">
          sign in
        </CmLink>
      </div>

      <CmButton class="auth-form__submit" type="submit" :loading="loading">
        {{ loading ? 'Updating...' : 'Update password' }}
      </CmButton>
    </form>

    <template #footer>
      <AuthFooter />
    </template>
  </AppAuthLayout>
</template>
