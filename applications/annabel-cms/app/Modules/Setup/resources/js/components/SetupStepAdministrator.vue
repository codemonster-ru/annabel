<script setup>
import { t } from '../../../../../resources/js/i18n.js';
import CmField from '../../../../../resources/js/components/AppField.vue';
import { CmInput } from '@codemonster-ru/ui-vue';
import AppInput from '../../../../../resources/js/components/AppInput.vue';

const props = defineProps({
  adminUsername: {
    type: String,
    default: '',
  },
  adminEmail: {
    type: String,
    default: '',
  },
  adminPassword: {
    type: String,
    default: '',
  },
  adminPasswordConfirmation: {
    type: String,
    default: '',
  },
  errors: {
    type: Object,
    default: () => ({}),
  },
});

const emit = defineEmits([
  'update:adminUsername',
  'update:adminEmail',
  'update:adminPassword',
  'update:adminPasswordConfirmation',
  'clearErrors',
]);

const errorFields = {
  adminUsername: 'admin_username',
  adminEmail: 'admin_email',
  adminPassword: 'admin_password',
  adminPasswordConfirmation: 'admin_password_confirmation',
};

function firstError(field) {
  const messages = props.errors[field];

  return Array.isArray(messages) && messages.length > 0 ? messages[0] : '';
}

function update(field, value) {
  emit('clearErrors', errorFields[field] || field);
  emit(`update:${field}`, value);
}
</script>

<template>
  <div class="setup-step">
    <p class="setup-muted">
      {{ t('ui.create_the_first_administrator_account_for_signing_in') }}
    </p>

    <div class="setup-fields setup-fields--credentials">
      <CmField :label="t('ui.username')" :error="firstError('admin_username')" required>
        <template #default="{ controlId, describedBy, invalid }">
          <CmInput
            :id="controlId"
            :model-value="adminUsername"
            type="text"
            placeholder="admin"
            autocomplete="username"
            required
            :aria-describedby="describedBy"
            :invalid="invalid"
            @update:model-value="update('adminUsername', $event)"
          />
        </template>
      </CmField>

      <CmField :label="t('ui.email')" :error="firstError('admin_email')" required>
        <template #default="{ controlId, describedBy, invalid }">
          <CmInput
            :id="controlId"
            :model-value="adminEmail"
            type="email"
            placeholder="admin@example.com"
            autocomplete="email"
            required
            :aria-describedby="describedBy"
            :invalid="invalid"
            @update:model-value="update('adminEmail', $event)"
          />
        </template>
      </CmField>
    </div>

    <div class="setup-fields setup-fields--credentials">
      <CmField :label="t('ui.password')" :error="firstError('admin_password')" required>
        <template #default="{ controlId, describedBy, invalid }">
          <AppInput
            :id="controlId"
            :model-value="adminPassword"
            type="password"
            :placeholder="t('ui.enter_password')"
            autocomplete="new-password"
            password-reveal
            required
            :aria-describedby="describedBy"
            :invalid="invalid"
            @update:model-value="update('adminPassword', $event)"
          />
        </template>
      </CmField>

      <CmField
        :label="t('ui.confirm_password')"
        :error="firstError('admin_password_confirmation')"
        required
      >
        <template #default="{ controlId, describedBy, invalid }">
          <AppInput
            :id="controlId"
            :model-value="adminPasswordConfirmation"
            type="password"
            :placeholder="t('ui.repeat_password')"
            autocomplete="new-password"
            password-reveal
            required
            :aria-describedby="describedBy"
            :invalid="invalid"
            @update:model-value="update('adminPasswordConfirmation', $event)"
          />
        </template>
      </CmField>
    </div>
  </div>
</template>
