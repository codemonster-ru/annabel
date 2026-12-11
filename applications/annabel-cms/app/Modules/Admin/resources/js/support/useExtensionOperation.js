import { onScopeDispose, ref } from 'vue';
import { t } from '../../../../../resources/js/i18n.js';
import { requestAdmin } from './adminApi.js';

const storageKey = 'annabel.lifecycle.operation';
const activePhases = ['prepared', 'applying', 'verified'];
const terminalPhases = ['completed', 'aborted'];
const validId = (id) => typeof id === 'string' && /^[a-f0-9]{32}$/.test(id);

function storedOperationId() {
  try {
    return sessionStorage.getItem(storageKey);
  } catch {
    return null;
  }
}

function rememberOperation(id) {
  try {
    sessionStorage.setItem(storageKey, id);
  } catch {
    // The operation ID is still available in memory for status recovery.
  }
}

export function useExtensionOperation() {
  const operation = ref(null);
  const id = ref('');
  const unknown = ref(false);
  let timer;
  let readGeneration = 0;
  let disposed = false;

  function supersedeRead() {
    clearTimeout(timer);
    return ++readGeneration;
  }

  function accept(result, replaceRead = false) {
    if (!validId(result?.id)) return false;
    const previous = operation.value;
    if (previous?.id === result.id && Number.isSafeInteger(previous.revision)
      && (!Number.isSafeInteger(result.revision) || result.revision < previous.revision)) return false;
    if (replaceRead) supersedeRead();
    id.value = result.id;
    operation.value = result;
    unknown.value = false;
    rememberOperation(result.id);
    return true;
  }

  async function refresh(next) {
    if (disposed) return;
    if (next === undefined) next = id.value || storedOperationId();
    if (!validId(next) || (id.value && id.value !== next)) return;
    const generation = supersedeRead();
    if (!id.value) id.value = next;
    const current = () => !disposed && generation === readGeneration && id.value === next;
    try {
      const result = await requestAdmin('/admin/settings/modules/data/operations/' + next, {
        cache: 'no-store', signal: AbortSignal.timeout(6000),
      });
      if (!current()) return;
      if (result.ok) accept(result.payload);
      else {
        unknown.value = true;
        if (result.status === 401 || result.status === 403) return;
      }
    } catch {
      if (!current()) return;
      unknown.value = true;
    }
    if (current() && (unknown.value || activePhases.includes(operation.value?.phase))) {
      timer = setTimeout(() => refresh(next), 2500);
    }
  }

  async function submit(url, body, operationId) {
    if (!validId(operationId)) return { ok: false, message: t('operation.preview_required') };
    supersedeRead();
    id.value = operationId;
    operation.value = null;
    unknown.value = false;
    rememberOperation(operationId);
    const recover = () => {
      const current = operation.value;
      if (current?.id === operationId && !unknown.value && terminalPhases.includes(current.phase)) return;
      return refresh(operationId);
    };
    try {
      const result = await requestAdmin(url, { method: 'POST', body, signal: AbortSignal.timeout(10000) });
      if (!result.ok) {
        if (result.status === 409) {
          return { ok: false, stale: true, message: t('operation.preview_required') };
        }
        await recover();
        return { ok: false, message: result.payload.message || t('operation.status_unconfirmed') };
      }
      let outcome = result.payload;
      if (!disposed && id.value === operationId) {
        if (accept(outcome, true)) {
          if (activePhases.includes(outcome.phase)) {
            timer = setTimeout(() => refresh(operationId), 2500);
          }
        } else if (operation.value?.id === operationId) {
          outcome = operation.value;
        }
      }

      return { ok: true, outcome };
    } catch {
      await recover();
      const outcome = operation.value?.id === operationId ? operation.value : null;
      return { ok: outcome !== null, outcome, message: t('operation.status_unconfirmed') };
    }
  }

  function resume(serverOperation) {
    if (disposed) return;
    if (validId(serverOperation?.id) && !accept(serverOperation, true)) return;
    if (!serverOperation || activePhases.includes(operation.value?.phase)) refresh();
  }

  onScopeDispose(() => {
    disposed = true;
    supersedeRead();
  });

  return { operation, unknown, id, submit, refresh, resume };
}
