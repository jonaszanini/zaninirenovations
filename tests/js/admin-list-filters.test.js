'use strict';

const assert = require('assert');
const filters = require('../../public/js/admin-list-filters.js');

assert.strictEqual(filters.DEBOUNCE_MS, 300);

// Debounce: a second keystroke cancels the first and waits 300ms.
const calls = [];
const scheduled = [];
const debounced = filters.debounce(function (value) {
  calls.push(value);
}, filters.DEBOUNCE_MS, {
  set: function (fn, ms) {
    scheduled.push({ fn: fn, ms: ms, cleared: false });
    return scheduled.length;
  },
  clear: function (id) {
    scheduled[id - 1].cleared = true;
  },
});

debounced('k');
debounced('ki');
assert.strictEqual(scheduled.length, 2);
assert.strictEqual(scheduled[0].ms, 300);
assert.strictEqual(scheduled[1].ms, 300);
assert.strictEqual(scheduled[0].cleared, true);
assert.strictEqual(scheduled[1].cleared, false);
assert.deepStrictEqual(calls, []);
scheduled[1].fn();
assert.deepStrictEqual(calls, ['ki']);

debounced.cancel();
assert.strictEqual(debounced.pending(), false);

const cancelled = filters.debounce(function () {
  calls.push('late');
}, 300, {
  set: function (fn) {
    cancelled._fn = fn;
    return 1;
  },
  clear: function () {
    cancelled._fn = null;
  },
});
cancelled('x');
cancelled.cancel();
assert.strictEqual(cancelled._fn, null);
assert.deepStrictEqual(calls, ['ki']);

// Stale responses: a newer request aborts the previous ticket.
const guard = filters.createRequestGuard();
const first = guard.begin();
const second = guard.begin();
const applied = [];
function consider(id, payload) {
  if (!guard.isCurrent(id)) return false;
  applied.push(payload);
  return true;
}
assert.strictEqual(first.signal.aborted, true);
assert.strictEqual(second.signal.aborted, false);
assert.strictEqual(consider(first.id, 'old'), false);
assert.strictEqual(consider(second.id, 'new'), true);
assert.deepStrictEqual(applied, ['new']);
assert.strictEqual(guard.isCurrent(first.id), false);
assert.strictEqual(guard.isCurrent(second.id), true);

// URL sync: empty values and page drop off; params are stable; history is replaced.
const url = filters.buildUrl('/admin/client-projects?page=4', [
  { name: 'q', value: 'kit', type: 'text' },
  { name: 'status', value: '', type: 'select-one' },
  { name: 'list', value: 'ongoing', type: 'hidden' },
  { name: 'per_page', value: '25', type: 'hidden' },
  { name: 'page', value: '4', type: 'hidden' },
  { name: 'ignored', value: '1', type: 'submit' },
], { resetPage: true });
assert.strictEqual(url, '/admin/client-projects?list=ongoing&per_page=25&q=kit');

assert.strictEqual(
  filters.normalizeUrl('/admin/client-projects?q=&status=scheduled&from=', 'http://localhost'),
  '/admin/client-projects?status=scheduled'
);
assert.strictEqual(
  filters.normalizeUrl('http://localhost/admin/client-projects?status=scheduled&q=a+b', 'http://localhost'),
  '/admin/client-projects?q=a+b&status=scheduled'
);

const history = {
  state: { keep: 1 },
  replaceState: function (state, title, next) {
    this.seen = { state: state, title: title, url: next };
  },
  pushState: function () {
    throw new Error('pushState should not run');
  },
};
assert.strictEqual(filters.syncUrl(history, url), url);
assert.strictEqual(history.seen.url, url);
assert.strictEqual(history.seen.title, '');
assert.deepStrictEqual(history.seen.state, { keep: 1 });

const pageLink = filters.overlayTextParams(
  new URLSearchParams('list=ongoing&page=2&q=old'),
  [{ name: 'q', value: 'new', type: 'search' }],
  {},
  {}
);
assert.strictEqual(pageLink.get('q'), 'new');
assert.strictEqual(pageLink.get('page'), '2');
assert.strictEqual(pageLink.get('list'), 'ongoing');

// Short search text keeps the last committed value instead of clearing the list.
const requested = filters.fieldsForRequest(
  [
    { name: 'search', value: 'k', type: 'text' },
    { name: 'status', value: 'paid', type: 'select-one' },
  ],
  { search: 'kit' },
  { search: 2 }
);
assert.strictEqual(requested[0].value, 'kit');
assert.strictEqual(requested[1].value, 'paid');
assert.strictEqual(filters.shouldCommitSearch('', 2), true);
assert.strictEqual(filters.shouldCommitSearch('k', 2), false);
assert.strictEqual(filters.shouldCommitSearch('ki', 2), true);

// Dates apply only when complete or empty.
assert.strictEqual(filters.isApplicableDate(''), true);
assert.strictEqual(filters.isApplicableDate('2026-02-01'), true);
assert.strictEqual(filters.isApplicableDate('2026-02-31'), false);
assert.strictEqual(filters.isApplicableDate('2026-13-01'), false);
assert.strictEqual(filters.isApplicableDate('2026-2-01'), false);
assert.strictEqual(filters.isApplicableDate(null), false);

// Reset clears filter fields and keeps only the reset URL's params.
const resetFields = filters.fieldsAfterReset([
  { name: 'q', value: 'kit', type: 'text' },
  { name: 'status', value: 'scheduled', type: 'select-one' },
  { name: 'from', value: '2026-01-01', type: 'date' },
  { name: 'list', value: 'all', type: 'hidden' },
  { name: 'per_page', value: '50', type: 'hidden' },
], '/admin/client-projects?list=all');
assert.deepStrictEqual(resetFields.map(function (field) { return field.value; }), [
  '',
  '',
  '',
  'all',
  '',
]);

console.log('admin-list-filters.test.js ok');
