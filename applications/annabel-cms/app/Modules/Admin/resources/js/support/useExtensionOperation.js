import { onScopeDispose, ref } from 'vue';
import { t } from '../../../../../resources/js/i18n.js';
import { requestAdmin } from './adminApi.js';

const storageKey = 'annabel.lifecycle.operation';
const activePhases = ['prepared', 'applying', 'verified'];
const validId = (id) => typeof id === 'string' && /^[a-f0-9]{32}$/.test(id);

export function useExtensionOperation() {
  const operation = ref(null);
  const id = ref('');
  const unknown = ref(false);
  let timer;
  let disposed = false;

  function accept(result) {
    if (!validId(result?.id)) return;
    id.value = result.id;
    operation.value = result;
    unknown.value = false;
    sessionStorage.setItem(storageKey, result.id);
  }

  async function refresh(next = id.value || sessionStorage.getItem(storageKey)) {
    if (!validId(next) || disposed) return;
    if (!id.value) id.value = next;
    clearTimeout(timer);
    try {
      const result = await requestAdmin('/admin/settings/modules/data/operations/' + next, {
        cache: 'no-store', signal: AbortSignal.timeout(6000),
      });
      if (disposed || (id.value && id.value !== next)) return;
      if (result.ok) accept(result.payload);
      else {
        unknown.value = true;
        if (result.status === 401 || result.status === 403) return;
      }
    } catch {
      if (!disposed) unknown.value = true;
    }
    if (!disposed && id.value === next && (unknown.value || activePhases.includes(operation.value?.phase))) {
      timer = setTimeout(() => refresh(next), 2500);
    }
  }

  async function submit(url, body, operationId) {
    if (!validId(operationId)) return { ok: false, message: t('operation.preview_required') };
    id.value = operationId;
    operation.value = null;
    unknown.value = false;
    sessionStorage.setItem(storageKey, operationId);
    clearTimeout(timer);
    try {
      const result = await requestAdmin(url, { method: 'POST', body, signal: AbortSignal.timeout(10000) });
      if (!result.ok) {
        if (result.status === 409) {
          return { ok: false, stale: true, message: t('operation.preview_required') };
        }
        await refresh(operationId);
        return { ok: false, message: result.payload.message || t('operation.status_unconfirmed') };
      }
      accept(result.payload);
      if (activePhases.includes(result.payload.phase)) {
        timer = setTimeout(() => refresh(operationId), 2500);
      }

      return { ok: true, outcome: result.payload };
    } catch {
      await refresh(operationId);
      return { ok: operation.value !== null, outcome: operation.value, message: t('operation.status_unconfirmed') };
    }
  }

  function resume(serverOperation) {
    if (serverOperation) accept(serverOperation);
    if (!serverOperation || activePhases.includes(operation.value?.phase)) refresh();
  }

  onScopeDispose(() => {
    disposed = true;
    clearTimeout(timer);
  });

  return { operation, unknown, id, submit, refresh, resume };
}
