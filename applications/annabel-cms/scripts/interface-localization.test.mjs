import assert from 'node:assert/strict';
import test from 'node:test';
import { createRenderer } from 'vue';
import { catalog } from '../app/resources/js/catalog.js';

const knownFailure = catalog['ui.the_request_did_not_complete_check_the_current'];

test('Setup renders a Russian error with its reference and falls back for an unknown machine code', async (t) => {
  const descriptor = Object.getOwnPropertyDescriptor(globalThis, 'document');
  Object.defineProperty(globalThis, 'document', {
    configurable: true,
    value: { getElementById: (id) => id === 'setup-boot' ? { textContent: '{"interfaceLocale":"ru"}' } : null },
  });
  t.after(() => {
    if (descriptor) Object.defineProperty(globalThis, 'document', descriptor);
    else delete globalThis.document;
  });
  const { useSetupFlow } = await import('../app/Modules/Setup/resources/js/composables/useSetupFlow.js');
  const responses = [
    ['/setup/status', 401, { code: 'authorization_required' }],
    ['/setup/authorize', 503, { code: 'operation_failed', reference: '32fc1245' }],
    ['/setup/status', 503, { code: 'unexpected_error' }],
  ];
  t.mock.method(globalThis, 'fetch', async (path) => {
    const [expectedPath, status, payload] = responses.shift();
    assert.equal(path, expectedPath);
    return new Response(JSON.stringify(payload), { status });
  });

  let flow;
  const renderer = createRenderer({
    createComment: () => ({}),
    insert() {},
    remove() {},
  });
  const app = renderer.createApp({
    setup() {
      flow = useSetupFlow({ csrfToken: 'test-token' });
      return () => null;
    },
  });
  app.mount({});
  t.after(() => app.unmount());
  await new Promise((resolve) => setImmediate(resolve));

  assert.equal(flow.message.value, '');
  assert.equal(flow.busy.value, false);
  await flow.submit();
  assert.equal(flow.message.value, `${knownFailure[1]} Номер обращения: 32fc1245.`);
  assert.equal(flow.needsRefresh.value, true);

  await flow.submit();
  assert.equal(flow.message.value, knownFailure[1]);
  assert.equal(flow.busy.value, false);
  assert.deepEqual(responses, []);
});

test('localized version and reference labels keep their placeholders in both catalogs', () => {
  assert.deepEqual(catalog['ui.installed_with_version'], ['Installed: {version}', 'Установлено: {version}']);
  assert.deepEqual(catalog['ui.message_with_reference'], [
    '{message} Reference {reference}.',
    '{message} Номер обращения: {reference}.',
  ]);
});
