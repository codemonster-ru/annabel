import { createRuntime } from '../../../ui/js/runtime-forms.mjs';

const runtime = createRuntime();
runtime.start(document.querySelector('[data-fieldnotes-about]'));

for (const details of document.querySelectorAll('details[data-fieldnotes-about]')) {
    const label = details.querySelector('[data-fieldnotes-label]');

    if (label) {
        const update = () => {
            label.textContent = details.open ? details.dataset.openLabel : details.dataset.closedLabel;
        };

        details.addEventListener('toggle', update);
        update();
    }
}
