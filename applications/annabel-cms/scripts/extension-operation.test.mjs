import assert from 'node:assert/strict';
import test from 'node:test';
import { effectScope } from 'vue';
import { useExtensionOperation } from '../app/Modules/Admin/resources/js/support/useExtensionOperation.js';

const operationId = 'a'.repeat(32);
const otherId = 'b'.repeat(32);
const origin = 'https://annabel.test';
const operationPath = '/admin/settings/modules/data/operations/';

function json(body, status = 200) {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function setup(t, storage = { getItem: () => null, setItem: () => {} }) {
  for (const [name, value] of Object.entries({ window: { location: { origin } }, sessionStorage: storage })) {
    const previous = Object.getOwnPropertyDescriptor(globalThis, name);
    Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    t.after(() => {
      if (previous) Object.defineProperty(globalThis, name, previous);
      else delete globalThis[name];
    });
  }

  t.mock.timers.enable({ apis: ['setTimeout'] });
  const requests = [];
  t.mock.method(globalThis, 'fetch', (url, options) => {
    const { promise, resolve, reject } = Promise.withResolvers();
    requests.push({ path: url.pathname, options, resolve, reject });
    return promise;
  });
  const scope = effectScope();
  t.after(() => scope.stop());
  return { status: scope.run(useExtensionOperation), requests, scope };
}

test('a late successful read cannot overwrite a newer completed read for the same operation', async (t) => {
  const { status, requests } = setup(t);
  const old = status.refresh(operationId);
  const newest = status.refresh(operationId);
  assert.equal(requests[0].options.cache, 'no-store');
  assert.equal(requests[0].path, operationPath + operationId);

  requests[1].resolve(json({ id: operationId, phase: 'completed', revision: 3 }));
  await newest;
  requests[0].resolve(json({ id: operationId, phase: 'prepared', revision: 2 }));
  await old;

  assert.equal(status.operation.value.revision, 3);
  assert.equal(status.unknown.value, false);
  t.mock.timers.tick(2500);
  assert.equal(requests.length, 2);
});

test('a superseded read completing first cannot change state while the new read is pending', async (t) => {
  const { status, requests } = setup(t);
  const old = status.refresh(operationId);
  const newest = status.refresh(operationId);
  requests[0].resolve(json({ id: operationId, phase: 'applying' }));
  await old;
  assert.equal(status.operation.value, null);
  t.mock.timers.tick(2500);
  assert.equal(requests.length, 2);

  requests[1].resolve(json({ id: operationId, phase: 'completed' }));
  await newest;
  assert.equal(status.operation.value.phase, 'completed');
});

test('a late network error cannot mark a completed read as unknown or restart polling', async (t) => {
  const { status, requests } = setup(t);
  const old = status.refresh(operationId);
  const newest = status.refresh(operationId);
  requests[1].resolve(json({ id: operationId, phase: 'completed' }));
  await newest;
  requests[0].reject(new Error('late network error'));
  await old;

  assert.equal(status.operation.value.phase, 'completed');
  assert.equal(status.unknown.value, false);
  t.mock.timers.tick(2500);
  assert.equal(requests.length, 2);
});

test('resuming a server operation invalidates the old read and clears obsolete polling', async (t) => {
  const { status, requests } = setup(t);
  const old = status.refresh(operationId);
  status.resume({ id: operationId, phase: 'completed' });
  requests[0].resolve(json({ id: operationId, phase: 'applying' }));
  await old;
  assert.equal(status.operation.value.phase, 'completed');

  const newer = status.refresh(operationId);
  requests[1].resolve(json({ id: operationId, phase: 'applying' }));
  await newer;
  status.resume({ id: otherId, phase: 'completed' });
  t.mock.timers.tick(2500);
  assert.equal(requests.length, 2);
  assert.equal(status.id.value, otherId);
});

test('submitting an operation invalidates reads started before and during the POST', async (t) => {
  const { status, requests } = setup(t);
  const old = status.refresh(operationId);
  const submit = status.submit('/admin/operation/submit', new FormData(), operationId);
  const overlapping = status.refresh(operationId);
  requests[0].resolve(json({ id: operationId, phase: 'prepared' }));
  await old;
  assert.equal(status.operation.value, null);

  assert.equal(requests[1].options.method, 'POST');
  requests[1].resolve(json({ id: operationId, phase: 'completed' }));
  assert.equal((await submit).ok, true);
  requests[2].reject(new Error('late status error'));
  await overlapping;

  assert.equal(status.operation.value.phase, 'completed');
  assert.equal(status.unknown.value, false);
  t.mock.timers.tick(2500);
  assert.equal(requests.length, 3);
});

test('disposing the composable discards an outstanding read and prevents polling', async (t) => {
  const { status, requests, scope } = setup(t);
  const pending = status.refresh(operationId);
  scope.stop();
  requests[0].resolve(json({ id: operationId, phase: 'applying' }));
  await pending;
  t.mock.timers.tick(2500);

  assert.equal(status.operation.value, null);
  assert.equal(status.unknown.value, false);
  assert.equal(requests.length, 1);
});

test('a failed submission cannot recover a different operation as its own outcome', async (t) => {
  const { status, requests } = setup(t);
  const pending = status.submit('/admin/operation/submit', new FormData(), operationId);
  status.resume({ id: otherId, phase: 'completed' });
  requests[0].reject(new Error('late submission error'));

  const result = await pending;
  assert.equal(result.ok, false);
  assert.equal(result.outcome, null);
  assert.equal(status.operation.value.id, otherId);
  assert.equal(requests.length, 1);
});

test('a submit still makes exactly one POST when storage refuses writes', async (t) => {
  const { status, requests } = setup(t, {
    getItem: () => null,
    setItem() { throw new DOMException('Storage full', 'QuotaExceededError'); },
  });
  const pending = status.submit('/admin/operation/submit', new FormData(), operationId);
  assert.equal(requests.length, 1);
  assert.equal(requests[0].options.method, 'POST');
  requests[0].resolve(json({ id: operationId, phase: 'completed' }));

  assert.equal((await pending).ok, true);
  assert.equal(status.id.value, operationId);
  assert.equal(status.operation.value.phase, 'completed');
  assert.equal(status.unknown.value, false);
  assert.equal(requests.length, 1);
});

test('blocked storage access does not prevent server-supplied status from resuming', async (t) => {
  const { status, requests } = setup(t);
  Object.defineProperty(globalThis, 'sessionStorage', {
    configurable: true,
    get() { throw new DOMException('Storage unavailable', 'SecurityError'); },
  });

  status.resume();
  await status.refresh();
  assert.equal(requests.length, 0);
  status.resume({ id: operationId, phase: 'applying' });
  assert.equal(requests.length, 1);
  assert.equal(requests[0].path, operationPath + operationId);
  requests[0].resolve(json({ id: operationId, phase: 'completed' }));
  await new Promise(setImmediate);

  assert.equal(status.operation.value.phase, 'completed');
  assert.equal(status.unknown.value, false);
});

test('an uncertain submission recovers by the original ID without storage or a repeat POST', async (t) => {
  const { status, requests } = setup(t, {
    getItem() { throw new DOMException('Storage unavailable', 'SecurityError'); },
    setItem() { throw new DOMException('Storage unavailable', 'SecurityError'); },
  });
  const pending = status.submit('/admin/operation/submit', new FormData(), operationId);
  requests[0].reject(new Error('POST response lost'));
  await new Promise(setImmediate);
  assert.equal(requests[1].path, operationPath + operationId);
  assert.equal(requests[1].options.method, undefined);

  requests[1].resolve(json({}, 503));
  const result = await pending;
  assert.equal(result.ok, false);
  assert.equal(status.unknown.value, true);
  assert.equal(status.id.value, operationId);

  t.mock.timers.tick(2500);
  assert.equal(requests[2].path, operationPath + operationId);
  assert.equal(requests.filter(({ options }) => options.method === 'POST').length, 1);
  requests[2].resolve(json({ id: operationId, phase: 'completed' }));
  await new Promise(setImmediate);
  assert.equal(status.operation.value.phase, 'completed');
  assert.equal(status.unknown.value, false);
});

test('a persisted ID is restored when session storage is available', async (t) => {
  const stored = new Map([['annabel.lifecycle.operation', operationId]]);
  const { status, requests } = setup(t, {
    getItem: (key) => stored.get(key),
    setItem: (key, value) => stored.set(key, value),
  });
  const pending = status.refresh();
  assert.equal(requests[0].path, operationPath + operationId);
  requests[0].resolve(json({ id: operationId, phase: 'completed' }));
  await pending;

  assert.equal(status.operation.value.phase, 'completed');
  assert.equal(stored.get('annabel.lifecycle.operation'), operationId);
});

test('a late successful POST cannot replace a newer read or discard an outstanding read', async (t) => {
  const { status, requests } = setup(t);
  const post = status.submit('/admin/operation/submit', new FormData(), operationId);
  const completed = status.refresh(operationId);
  requests[1].resolve(json({ id: operationId, phase: 'completed', revision: 3 }));
  await completed;
  const outstanding = status.refresh(operationId);

  requests[0].resolve(json({ id: operationId, phase: 'applying', revision: 2 }));
  const result = await post;
  assert.equal(result.ok, true);
  assert.equal(result.outcome.revision, 3);
  assert.equal(status.operation.value.phase, 'completed');

  requests[2].resolve(json({ id: operationId, phase: 'completed', revision: 4 }));
  await outstanding;
  assert.equal(status.operation.value.revision, 4);
  t.mock.timers.tick(2500);
  assert.equal(requests.length, 3);
});

test('a stale same-ID resume cannot replace completed status or restart polling', async (t) => {
  const { status, requests } = setup(t);
  const fresh = status.refresh(operationId);
  requests[0].resolve(json({ id: operationId, phase: 'completed', revision: 3 }));
  await fresh;

  status.resume({ id: operationId, phase: 'applying', revision: 2 });
  assert.equal(status.operation.value.revision, 3);
  assert.equal(status.operation.value.phase, 'completed');

  t.mock.timers.tick(2500);
  assert.equal(requests.length, 1);
});

test('rejected resume snapshots preserve active polling and the accepted operation revision', async (t) => {
  const { status, requests } = setup(t);
  const fresh = status.refresh(operationId);
  requests[0].resolve(json({ id: operationId, phase: 'applying', revision: 3 }));
  await fresh;
  t.mock.timers.tick(500);

  status.resume({ id: operationId, phase: 'prepared', revision: 2 });
  status.resume({ id: operationId, phase: 'prepared' });
  assert.equal(status.operation.value.revision, 3);
  assert.equal(status.operation.value.phase, 'applying');
  assert.equal(requests.length, 1);
  t.mock.timers.tick(2000);
  assert.equal(requests.length, 2);
  assert.equal(requests[1].path, operationPath + operationId);
});

test('late POST failures preserve a confirmed terminal status without another GET', async (t) => {
  for (const kind of ['network failure', 'HTTP failure']) {
    await t.test(kind, async (t) => {
      const { status, requests } = setup(t);
      const post = status.submit('/admin/operation/submit', new FormData(), operationId);
      const read = status.refresh(operationId);
      requests[1].resolve(json({ id: operationId, phase: 'completed', revision: 3 }));
      await read;

      if (kind === 'network failure') requests[0].reject(new Error('POST response lost'));
      else requests[0].resolve(json({}, 503));
      await new Promise(setImmediate);
      if (requests[2]) requests[2].resolve(json({}, 503));
      const result = await post;

      assert.equal(result.ok, kind === 'network failure');
      assert.equal(status.operation.value.revision, 3);
      assert.equal(status.unknown.value, false);
      t.mock.timers.tick(2500);
      assert.equal(requests.length, 2);
    });
  }
});

test('a late conflict keeps the existing preview-required result without recovering', async (t) => {
  const { status, requests } = setup(t);
  const post = status.submit('/admin/operation/submit', new FormData(), operationId);
  const read = status.refresh(operationId);
  requests[1].resolve(json({ id: operationId, phase: 'completed', revision: 3 }));
  await read;
  requests[0].resolve(json({}, 409));

  const result = await post;
  assert.equal(result.ok, false);
  assert.equal(result.stale, true);
  assert.equal(status.operation.value.revision, 3);
  assert.equal(status.unknown.value, false);
  assert.equal(requests.length, 2);
});
