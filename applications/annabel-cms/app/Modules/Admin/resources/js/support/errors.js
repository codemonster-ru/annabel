import { nextTick } from 'vue';

export function firstError(errors, field) {
  const source = errors && typeof errors === 'object' && 'value' in errors
    ? errors.value
    : errors || {};
  const messages = source[field];

  return Array.isArray(messages) && messages.length > 0
    ? messages[0]
    : '';
}
export async function focusFormError(form) {
  await nextTick();
  const control = form?.querySelector('[aria-invalid="true"]:not(:disabled)');
  (control ?? form?.querySelector('[role="alert"][tabindex="-1"]'))?.focus();
}
