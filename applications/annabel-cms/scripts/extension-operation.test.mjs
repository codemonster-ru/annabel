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
