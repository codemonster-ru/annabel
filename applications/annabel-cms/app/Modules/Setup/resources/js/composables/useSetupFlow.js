import { t } from '../../../../../resources/js/i18n.js';
import { computed, onMounted, ref } from 'vue';
import { setupRequest } from '../api/setupApi.js';

const errors = {
  authorization_denied: t('ui.this_token_was_rejected_check_it_or_obtain'),
  authorization_required: t('ui.your_setup_session_ended_obtain_a_new_permission'),
  authorization_rate_limited: t('ui.too_many_attempts_wait_a_minute_and_try'),
  request_denied: t('ui.your_request_expired_reload_setup_before_trying_again'),
  setup_closed: t('ui.setup_is_closed_check_the_operator_permission_or'),
  requirements_failed: t('ui.resolve_the_required_system_checks_before_continuing'),
  database_target_invalid: t('ui.the_configured_database_target_is_invalid'),
  database_transport_unapproved: t('ui.the_database_connection_does_not_meet_the_approved'),
  database_profile_unsupported: t('ui.use_a_dedicated_mysql_8_4_database_with'),
  database_not_empty: t('ui.the_database_contains_existing_objects_ask_the_operator'),
  database_credentials_invalid: t('ui.check_the_database_username_and_password'),
  database_unavailable: t('ui.the_database_could_not_be_reached_check_its'),
  configuration_invalid: t('ui.the_deployment_configuration_could_not_be_saved_check'),
  configuration_mismatch: t('ui.the_active_configuration_differs_from_the_installation_ask'),
  configuration_unwritable: t('ui.the_configuration_could_not_be_saved_ask_the'),
  state_unwritable: t('ui.the_installation_state_could_not_be_saved_ask'),
  migration_uncertain: t('ui.a_schema_change_needs_operator_review_keep_the'),
  recovery_required: t('ui.the_installation_needs_operator_review_before_it_can'),
  readiness_failed: t('ui.the_website_did_not_pass_its_readiness_checks'),
  administrator_invalid: t('ui.enter_a_valid_email_a_username_with_3'),
  busy: t('ui.another_request_is_applying_an_installation_step_refresh'),
  stale_state: t('ui.the_installation_has_advanced_check_the_current_step'),
  operation_failed: t('ui.the_request_did_not_complete_check_the_current'),
};

const stepTitles = {
  authorize: t('ui.authorize_installation'),
  requirements: t('ui.system_requirements'),
  license: t('ui.license_agreement'),
  database: t('ui.database_configuration'),
  progress: t('ui.installation_progress'),
  administrator: t('ui.administrator_account'),
  installed: t('ui.installation_complete'),
  closed: t('ui.setup_is_closed'),
};

export function useSetupFlow(boot) {
  const csrf = ref(boot.csrfToken);
  const step = ref('authorize');
  const token = ref('');
  const target = ref(null);
  const username = ref('');
  const password = ref('');
  const adminUsername = ref('');
  const adminEmail = ref('');
  const adminPassword = ref('');
  const confirmation = ref('');
  const licenseAccepted = ref(false);
  const requirements = ref(null);
  const status = ref(null);
  const busy = ref(false);
  const message = ref('');
  const needsRefresh = ref(false);
  const title = computed(() => stepTitles[step.value]);
  const blocked = computed(() => ['migration_uncertain', 'recovery_required', 'configuration_mismatch'].includes(status.value?.error));

  const call = (endpoint, body) => setupRequest(endpoint, csrf.value, body);

  function showStatus(value) {
    status.value = value;
    if (value.target) target.value = value.target;
    if (value.state === 'ready') step.value = 'requirements';
    else if (value.state === 'installed') step.value = 'installed';
    else if (value.phase === 'configure') {
      licenseAccepted.value = true;
      step.value = 'database';
    } else if (value.phase === 'administrator') step.value = 'administrator';
    else step.value = 'progress';
  }

  async function refresh() {
    const value = await call('status');
    showStatus(value);
    needsRefresh.value = false;
    if (value.state === 'ready') {
      requirements.value = await call('requirements');
    }
  }

  async function run(operation, { silentUnauthorized = false } = {}) {
    if (busy.value) return;
    busy.value = true;
    message.value = '';
    try {
      await operation();
    } catch (error) {
      if (!(silentUnauthorized && error.status === 401)) {
        const failure = Object.hasOwn(errors, error.message) ? errors[error.message] : errors.operation_failed;
        message.value = error.reference
          ? t('ui.message_with_reference', { message: failure, reference: error.reference })
          : failure;
      }
      if (error.status === 401) {
        needsRefresh.value = false;
        step.value = 'authorize';
      } else if (error.status === 404) {
        needsRefresh.value = false;
        step.value = 'closed';
      } else if (error.status === 409 || error.status === 503 || error.status === undefined) {
        needsRefresh.value = !silentUnauthorized;
      }
    } finally {
      busy.value = false;
    }
  }

  async function submit() {
    await run(async () => {
      if (needsRefresh.value) {
        await refresh();
        return;
      }
      if (step.value === 'authorize') {
        try {
          const grant = await call('authorize', { token: token.value.trim() });
          csrf.value = grant.csrfToken;
          await refresh();
        } finally {
          token.value = '';
        }
      } else if (step.value === 'requirements') {
        if (requirements.value?.passed) step.value = 'license';
        else requirements.value = await call('requirements');
      } else if (step.value === 'license' && licenseAccepted.value) {
        step.value = 'database';
      } else if (step.value === 'database') {
        const credentials = { db_username: username.value, db_password: password.value };
        try {
          if (status.value.state === 'ready') await call('database', credentials);
          showStatus(await call('', { ...credentials, license_accepted: licenseAccepted.value }));
          await advanceSchema();
        } finally {
          password.value = '';
        }
      } else if (step.value === 'progress' && !blocked.value) {
        await advanceSchema();
      } else if (step.value === 'administrator') {
        try {
          showStatus(await call('continue', {
            ...context(), admin_username: adminUsername.value, admin_email: adminEmail.value,
            admin_password: adminPassword.value, admin_password_confirmation: confirmation.value,
          }));
          await advanceSchema();
        } finally {
          adminPassword.value = confirmation.value = '';
        }
      }
    });
  }

  function context() {
    return { installation_id: status.value.installation_id, revision: status.value.revision };
  }

  async function advanceSchema() {
    while (step.value === 'progress' && !blocked.value) {
      showStatus(await call('continue', context()));
    }
  }

  onMounted(() => run(refresh, { silentUnauthorized: true }));

  return {
    step, title, token, target, username, password, adminUsername, adminEmail, adminPassword, confirmation,
    licenseAccepted, requirements, status, busy, message, needsRefresh, blocked, errors, submit,
  };
}
