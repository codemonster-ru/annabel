import { createRuntime } from '../ui/js/runtime-forms.mjs';

for (const root of document.querySelectorAll('[data-annabel-form-enhancement]')) {
  const runtime = createRuntime();
  runtime.start(root);
}
