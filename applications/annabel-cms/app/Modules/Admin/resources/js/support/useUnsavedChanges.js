import { computed, onScopeDispose, ref, watch } from 'vue';

export function useUnsavedChanges(readDraft, enabled, warning) {
  const original = ref(JSON.stringify(readDraft()));
  const dirty = computed(() => enabled() && original.value !== JSON.stringify(readDraft()));

  function beforeUnload(event) {
    event.preventDefault();
    event.returnValue = true;
  }

  watch(dirty, (value) => {
    if (value) window.addEventListener('beforeunload', beforeUnload);
    else window.removeEventListener('beforeunload', beforeUnload);
  }, { flush: 'sync' });
  onScopeDispose(() => window.removeEventListener('beforeunload', beforeUnload));

  function markSaved() {
    original.value = JSON.stringify(readDraft());
  }

  function allowDiscard() {
    return !dirty.value || window.confirm(warning());
  }

  return { dirty, allowDiscard, markSaved };
}
