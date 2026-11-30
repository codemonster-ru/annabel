<script setup>
import { t, translateLabel } from '../../../../../resources/js/i18n.js';
import { computed } from 'vue';
import { externalLink } from '@codemonster-ru/ui-icons';
import { CmAlert, CmIcon } from '@codemonster-ru/ui-vue';
import AppDataTable from '../../../../../resources/js/components/AppDataTable.vue';
import { CmLink } from '@codemonster-ru/ui-vue';

const filesGroupName = 'Files and folders';
const phpConfigurationGroupName = 'PHP configuration';

const requirementColumns = [
  { key: 'label', header: t('ui.parameter') },
  { key: 'expected', header: t('ui.required') },
  { key: 'actual', header: t('ui.current_value') },
];

const filesystemRequirementColumns = [
  { key: 'label', header: t('ui.parameter') },
  { key: 'actual', header: t('ui.current_value') },
];

const recommendationColumns = [
  { key: 'label', header: t('ui.parameter') },
  { key: 'expected', header: t('ui.recommended') },
  { key: 'actual', header: t('ui.current_value') },
];

const props = defineProps({
  checks: {
    type: Array,
    default: () => [],
  },
  loading: {
    type: Boolean,
    default: false,
  },
  error: {
    type: String,
    default: '',
  },
  passed: {
    type: Boolean,
    default: false,
  },
});

const hasRecommendedWarnings = computed(() => (
  props.checks.some((check) => check.severity === 'recommended' && !check.passed)
));

const groupedChecks = computed(() => {
  const groups = [];

  for (const check of props.checks) {
    const name = check.group;
    let group = groups[groups.length - 1];

    if (!group || group.name !== name) {
      group = {
        name,
        checks: [],
      };
      groups.push(group);
    }

    group.checks.push(check);
  }

  return groups;
});

function columnsForGroup(group) {
  if (group.name === filesGroupName) {
    return filesystemRequirementColumns;
  }

  if (group.name === phpConfigurationGroupName) {
    return recommendationColumns;
  }

  return requirementColumns;
}

function currentValueClass(row) {
  if (row.passed) {
    return 'setup-requirement-current--passed';
  }

  return row.severity === 'recommended'
    ? 'setup-requirement-current--warning'
    : 'setup-requirement-current--failed';
}
</script>

<template>
  <div class="setup-step">
    <p class="setup-muted">
      {{ t('ui.the_installer_will_verify_that_the_current_server') }}
    </p>

    <div class="setup-requirements" :aria-busy="loading ? 'true' : 'false'">
      <section v-for="group in groupedChecks" :key="group.name" class="setup-requirements-group">
        <h3 class="setup-requirements-group__title">{{ translateLabel(group.name) }}</h3>

        <AppDataTable
          class="setup-requirements-table"
          :columns="columnsForGroup(group)"
          :rows="group.checks"
          :loading="loading"
          row-key="id"
          density="compact"
          column-dividers
        >
          <template #cell-label="{ row, value }">
            <span class="setup-requirement-parameter">
              <CmLink
                v-if="row.documentationUrl"
                class="setup-requirement-doc-link"
                :href="row.documentationUrl"
                target="_blank"
                underline="hover"
              >
                <span>{{ translateLabel(value) }}</span>
                <CmIcon
                  class="setup-requirement-doc-link__icon"
                  :icon="externalLink"
                  aria-hidden="true"
                />
              </CmLink>
              <span v-else>{{ translateLabel(value) }}</span>
              <template v-if="row.path">
                <span>: </span>
                <code class="setup-requirement-path">{{ row.path }}</code>
              </template>
            </span>
          </template>

          <template #cell-expected="{ value }">{{ translateLabel(value) }}</template>
          <template #cell-actual="{ row, value }">
            <span
              class="setup-requirement-current"
              :class="currentValueClass(row)"
            >
              {{ translateLabel(value) }}
            </span>
          </template>
        </AppDataTable>
      </section>

      <p v-if="loading && checks.length === 0" class="setup-muted">
        {{ t('ui.checking_the_current_environment') }}
      </p>
    </div>

    <CmAlert v-if="error" tone="danger" :title="t('error.unable_to_check_requirements')">
      {{ error }}
    </CmAlert>

    <CmAlert v-else-if="!passed && checks.length > 0" tone="danger" :title="t('ui.environment_is_not_ready')">
      {{ t('ui.resolve_the_failed_checks_before_continuing') }}
    </CmAlert>

    <CmAlert
      v-else-if="hasRecommendedWarnings"
      tone="warn"
      :title="t('ui.recommended_settings_need_attention')"
    >
      {{ t('ui.you_can_continue_but_review_the_highlighted_settings') }}
    </CmAlert>
  </div>
</template>
