import { t, translateError, translateLabel } from '../../../../../resources/js/i18n.js';
import { onScopeDispose } from 'vue';
import { boot } from '../../../../../resources/js/boot.js';

const statusMessages = {
  401: t('ui.sign_in_again_to_continue'),
  403: t('ui.you_do_not_have_permission_to_perform_this'),
  404: t('ui.this_resource_is_no_longer_available'),
  409: t('ui.the_operation_conflicts_with_the_current_state'),
  419: t('ui.your_session_expired_reload_before_trying_again'),
  422: t('ui.check_the_submitted_fields'),
  429: t('ui.too_many_attempts_please_try_again_later'),
  503: t('ui.the_service_is_temporarily_unavailable'),
};

export async function requestAdmin(url, options = {}) {
  const target = new URL(url, window.location.origin);
  const { moduleSettings, ...fetchOptions } = options;
  const moduleUrl = moduleSettings && [boot.moduleSettings?.read, boot.moduleSettings?.write].includes(url)
    && /^\/extensions\/[a-z0-9-]+\/[a-z0-9-]+\/api\/(?:[a-z0-9][a-z0-9_-]*\/?)+$/.test(target.pathname);
  if (target.origin !== window.location.origin || (moduleSettings ? !moduleUrl : !target.pathname.startsWith('/admin/'))) {
    throw new TypeError('Invalid Admin API URL.');
  }

  const headers = new Headers(options.headers);
  headers.set('Accept', 'application/json');
  if (boot.assetGeneration) headers.set('X-Annabel-Asset-Generation', boot.assetGeneration);
  const csrf = boot.csrfToken;
  if (csrf && options.body instanceof FormData && !options.body.get('_token')) {
    options.body.set('_token', csrf);
  }
  if (csrf && moduleSettings && options.method === 'POST') headers.set('X-CSRF-TOKEN', csrf);

  let response;
  try {
    response = await fetch(target, { ...fetchOptions, headers, credentials: 'same-origin', redirect: 'error' });
  } catch (failure) {
    if (options.signal?.aborted) throw failure;
    throw new Error(t('error.network'));
  }
  let payload = null;
  if (response.headers.get('Content-Type')?.toLowerCase().includes('json')) {
    const decoded = await response.json().catch(() => null);
    if (decoded && typeof decoded === 'object' && !Array.isArray(decoded)) payload = decoded;
  }
  if (!payload && response.ok) throw new Error(t('ui.the_server_returned_an_invalid_response'));

  const code = payload?.code || response.headers.get('X-Annabel-Error-Code') || '';
  const message = typeof payload?.message === 'string' ? payload.message : '';
  const errors = payload?.errors && typeof payload.errors === 'object'
    ? Object.fromEntries(Object.entries(payload.errors).filter(([, values]) => Array.isArray(values))
      .map(([field, values]) => [field, values.map((value) => (
        moduleSettings && code !== 'module_input_invalid' && typeof value === 'string' ? value : translateError(value)
      ))]))
    : undefined;
  const retryAfter = Number(response.headers.get('Retry-After'));
  return {
    ok: response.ok,
    status: response.status,
    code,
    retryAfter: Number.isFinite(retryAfter) && retryAfter > 0 ? retryAfter : null,
    payload: {
      ...payload,
      errors,
      message: code === 'asset_generation_changed'
        ? t('ui.reload_this_screen')
        : message ? (response.ok ? translateLabel(message) : translateError(message))
        : (!response.ok ? statusMessages[response.status] : undefined),
    },
  };
}

export function useLatestAdminRead() {
  let latest;
  onScopeDispose(() => latest?.abort());

  return () => {
    latest?.abort();
    const controller = new AbortController();
    latest = controller;

    return {
      request: (url, options = {}) => requestAdmin(url, { ...options, signal: controller.signal }),
      current: () => latest === controller && !controller.signal.aborted,
    };
  };
}

export function applyAdminPagination(payload, page, pageSize) {
  if (Number.isSafeInteger(payload.current_page) && payload.current_page > 0) page.value = payload.current_page;
  if ([10, 25, 50].includes(payload.per_page)) pageSize.value = payload.per_page;
}
