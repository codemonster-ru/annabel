<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import { ref } from 'vue';
import { CmAlert, CmButton, CmLink } from '@codemonster-ru/ui-vue';
import AppField from '../../../../../resources/js/components/AppField.vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';
import AppAuthLayout from '../components/AppAuthLayout.vue';
import AppThemeSwitch from '../components/AppThemeSwitch.vue';
import AuthFooter from '../components/AuthFooter.vue';
import { requestAdmin } from '../support/adminApi.js';
import { firstError, focusFormError } from '../support/errors.js';

const props = defineProps({
  token: { type: String, default: '' },
  invitation: Boolean,
});

const password = ref('');
const confirmation = ref('');
const pending = ref(false);
const form = ref(null);
const errors = ref({});
const error = ref('');
const done = ref(false);

async function submit() {
  if (!props.token || pending.value || done.value) return;
  pending.value = true;
  error.value = '';
  errors.value = {};
  const body = new FormData();
  body.set('token', props.token);
  if (props.invitation) {
    body.set('password', password.value);
    body.set('password_confirmation', confirmation.value);
  }

  try {
    const response = await requestAdmin(props.invitation ? '/admin/invitation' : '/admin/verify-email', {
      method: 'POST',
      body,
    });
    if (!response.ok) {
      if (response.status === 422) errors.value = response.payload.errors || {};
      throw new Error(response.payload.message || t('error.unable_to_complete_this_request_2'));
    }
    password.value = '';
    confirmation.value = '';
    done.value = true;
    window.history.replaceState(null, '', window.location.pathname);
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : t('error.unable_to_complete_this_request_2');
    void focusFormError(form.value);
  } finally {
    pending.value = false;
  }
}
</script>

<template>
  <AppAuthLayout
    class="admin-auth-layout"
    :title="invitation ? t('ui.accept_invitation') : t('ui.confirm_email_address')"
  >
    <AppThemeSwitch class="auth-panel__theme" variant="switch" size="sm" />
    <form ref="form" class="auth-form" novalidate @submit.prevent="submit">
      <CmAlert v-if="!token" tone="danger" :title="t('ui.this_account_link_is_invalid_or_expired')" />
      <CmAlert v-else-if="done" tone="success" :title="invitation ? t('ui.your_account_is_ready') : t('ui.your_email_address_is_confirmed')" />
      <template v-else>
        <CmAlert v-if="error" tone="danger" tabindex="-1" :title="t('error.unable_to_complete_this_request')">{{ error }}</CmAlert>
        <template v-if="invitation">
          <AppField :label="t('ui.new_password')" :error="firstError(errors, 'password')" required>
            <template #default="{ controlId, describedBy, invalid }">
              <AppInput :id="controlId" v-model="password" type="password" autocomplete="new-password" :aria-describedby="describedBy" :invalid="invalid" :disabled="pending" password-reveal />
            </template>
          </AppField>
          <AppField :label="t('ui.confirm_new_password')" :error="firstError(errors, 'password_confirmation')" required>
            <template #default="{ controlId, describedBy, invalid }">
              <AppInput :id="controlId" v-model="confirmation" type="password" autocomplete="new-password" :aria-describedby="describedBy" :invalid="invalid" :disabled="pending" password-reveal />
            </template>
          </AppField>
        </template>
        <p v-else>{{ t('ui.confirm_that_this_email_address_belongs_to_you') }}</p>
        <CmButton class="auth-form__submit" type="submit" :loading="pending" :disabled="pending">
          {{ invitation ? t('ui.accept_invitation') : t('ui.confirm_email_address') }}
        </CmButton>
      </template>
      <CmLink v-if="!token || done" href="/admin/login">{{ t('ui.sign_in') }}</CmLink>
    </form>
    <template #footer><AuthFooter /></template>
  </AppAuthLayout>
</template>
