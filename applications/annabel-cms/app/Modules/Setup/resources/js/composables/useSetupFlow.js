import { computed, onMounted, ref } from 'vue';
import { setupRequest } from '../api/setupApi';

const errors = {
  authorization_denied: 'This token was rejected. Check it or obtain a new permission from your operator.',
  authorization_required: 'Your setup session ended. Obtain a new permission to continue.',
  authorization_rate_limited: 'Too many attempts. Wait a minute and try again.',
  request_denied: 'Your request expired. Reload Setup before trying again.',
  setup_closed: 'Setup is closed. Check the operator permission or sign in to the installed site.',
  requirements_failed: 'Resolve the required system checks before continuing.',
  database_target_invalid: 'The configured database target is invalid.',
  database_transport_unapproved: 'The database connection does not meet the approved transport policy.',
  database_profile_unsupported: 'Use a dedicated MySQL 8.4 database with InnoDB.',
  database_not_empty: 'The database contains existing objects. Ask the operator to review it.',
  database_credentials_invalid: 'Check the database username and password.',
  database_unavailable: 'The database could not be reached. Check its availability and credentials.',
  configuration_invalid: 'The deployment configuration could not be saved. Check the values with the operator.',
  configuration_mismatch: 'The active configuration differs from the installation. Ask the operator to review it.',
  configuration_unwritable: 'The configuration could not be saved. Ask the operator to check its permissions.',
  state_unwritable: 'The installation state could not be saved. Ask the operator to check its permissions.',
  migration_uncertain: 'A schema change needs operator review. Keep the database and installation files for recovery.',
  recovery_required: 'The installation needs operator review before it can continue.',
  readiness_failed: 'The website did not pass its readiness checks. Ask the operator to review the installation.',
  administrator_invalid: 'Enter a valid email, a username with 3 to 60 permitted characters, and matching passwords of 8 to 72 bytes.',
  busy: 'Another request is applying an installation step. Refresh the status before continuing.',
  stale_state: 'The installation has advanced. Check the current step and continue.',
  operation_failed: 'The request did not complete. Check the current installation status before continuing.',
};

const stepTitles = {
  authorize: 'Authorize installation',
  requirements: 'System requirements',
  license: 'License agreement',
  database: 'Database configuration',
  progress: 'Installation progress',
  administrator: 'Administrator account',
  installed: 'Installation complete',
  closed: 'Setup is closed',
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
        message.value = errors[error.message] || errors.operation_failed;
        if (error.reference) message.value += ` Reference ${error.reference}.`;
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
