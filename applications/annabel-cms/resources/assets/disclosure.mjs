import { CmRuntime, createCmAccordionController } from '../ui/js/runtime.mjs';

const runtime = new CmRuntime().register('accordion', createCmAccordionController);
const connected = new Map();

function start() {
    for (const root of document.querySelectorAll('[data-annabel-disclosure]')) {
        if (connected.has(root)) continue;
        const native = root.querySelector('[data-annabel-disclosure-native]');
        const enhanced = root.querySelector('[data-annabel-disclosure-enhanced]');
        if (!native || !enhanced || !enhanced.querySelector('[data-cm-controller="accordion"]')
            || native.contains(document.activeElement) || native.querySelector('details[open]')) {
            continue;
        }
        try {
            runtime.start(enhanced);
            native.hidden = true;
            enhanced.hidden = false;
            connected.set(root, { native, enhanced });
        } catch {
            runtime.stop(enhanced);
        }
    }
}

function stop() {
    for (const { native, enhanced } of connected.values()) {
        enhanced.hidden = true;
        native.hidden = false;
        runtime.stop(enhanced);
    }
    connected.clear();
}

start();
window.addEventListener('pagehide', stop);
window.addEventListener('pageshow', start);
