import assert from 'node:assert/strict';
import test from 'node:test';
import { localDateTimeValueToIso, toLocalDateTimeValue } from '../app/Modules/Admin/resources/js/support/dateTime.js';

process.env.TZ = 'America/New_York';

test('an unchanged local field preserves the selected instant during a DST overlap', () => {
  const earlier = '2026-11-01T05:30:12.000Z';
  const later = '2026-11-01T06:30:17.000Z';
  const value = '2026-11-01T01:30';
  assert.equal(toLocalDateTimeValue(earlier), value);
  assert.equal(toLocalDateTimeValue(later), value);
  assert.equal(localDateTimeValueToIso(value, earlier), earlier);
  assert.equal(localDateTimeValueToIso(value, later), later);
});

test('nonexistent wall times are rejected and ordinary times are converted to UTC', () => {
  assert.equal(localDateTimeValueToIso('2026-03-08T02:30'), null);
  assert.equal(localDateTimeValueToIso('2026-03-08T03:30'), '2026-03-08T07:30:00.000Z');
});
