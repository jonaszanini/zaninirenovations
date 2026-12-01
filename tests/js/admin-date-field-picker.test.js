'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const picker = require('../../public/js/admin-date-field-picker.js');

function dateInput(opts) {
  opts = opts || {};
  const order = [];
  const el = {
    tagName: 'INPUT',
    type: 'date',
    value: opts.value || '',
    min: '',
    disabled: !!opts.disabled,
    readOnly: !!opts.readOnly,
    focused: 0,
    pickerCalls: 0,
    removed: [],
    order: order,
    focus() {
      this.focused += 1;
      order.push('focus');
    },
    removeAttribute(name) {
      this.removed.push(name);
      if (name === 'min') this.min = '';
    },
    matches(sel) {
      return sel === 'input[type="date"]' && this.type === 'date';
    },
    closest(sel) {
      return this.matches(sel) ? this : null;
    },
    listeners: {},
    addEventListener(type, fn) {
      (this.listeners[type] = this.listeners[type] || []).push(fn);
    },
    dispatch(type) {
      (this.listeners[type] || []).forEach((fn) => fn());
    },
  };
  if (opts.showPicker === 'present') {
    el.showPicker = function () {
      this.pickerCalls += 1;
      order.push('picker');
    };
  } else if (opts.showPicker === 'throws') {
    el.showPicker = function () {
      this.pickerCalls += 1;
      order.push('picker');
      throw new Error('NotAllowedError');
    };
  }
  return el;
}

function clickEvent(target, extra) {
  const event = Object.assign({
    target: target,
    detail: 1,
    defaultPrevented: false,
    prevented: false,
    preventDefault() {
      this.prevented = true;
      this.defaultPrevented = true;
    },
  }, extra || {});
  return event;
}

function fakeRoot() {
  const listeners = {};
  return {
    listeners: listeners,
    addEventListener(type, fn) {
      (listeners[type] = listeners[type] || []).push(fn);
    },
    dispatch(type, event) {
      (listeners[type] || []).forEach((fn) => fn(event));
    },
  };
}

const withPicker = dateInput({ showPicker: 'present' });
assert.strictEqual(picker.openPicker(withPicker), true, 'showPicker present opens the calendar');
assert.deepStrictEqual(withPicker.order, ['focus', 'picker'], 'focus runs before showPicker inside the gesture');
assert.strictEqual(withPicker.pickerCalls, 1);
assert.ok(withPicker.focused >= 1);

const missing = dateInput({ showPicker: 'absent' });
assert.strictEqual(picker.openPicker(missing), false, 'missing showPicker falls back without throwing');
assert.deepStrictEqual(missing.order, ['focus', 'focus'], 'fallback is focus');
assert.strictEqual(missing.pickerCalls, 0);

const throwing = dateInput({ showPicker: 'throws' });
assert.doesNotThrow(() => picker.openPicker(throwing));
assert.strictEqual(picker.openPicker(throwing), false);
assert.ok(throwing.order.indexOf('focus') !== -1 && throwing.order.indexOf('picker') !== -1);
assert.strictEqual(throwing.order[throwing.order.length - 1], 'focus', 'a throwing showPicker still leaves the field focused');

assert.strictEqual(picker.openPicker(dateInput({ disabled: true, showPicker: 'present' })), false);
assert.strictEqual(picker.openPicker(dateInput({ readOnly: true, showPicker: 'present' })), false);
assert.strictEqual(picker.openPicker(null), false);

const clicked = dateInput({ showPicker: 'present' });
const click = clickEvent(clicked);
assert.strictEqual(picker.onDateClick(click), true, 'a pointer click anywhere on the date input opens the calendar');
assert.strictEqual(clicked.pickerCalls, 1);
assert.strictEqual(click.prevented, true, 'preventDefault stops the icon click from toggling the picker shut');

const clickMissing = dateInput({ showPicker: 'absent' });
const clickMissingEvent = clickEvent(clickMissing);
assert.strictEqual(picker.onDateClick(clickMissingEvent), false);
assert.strictEqual(clickMissing.focused, 2, 'absent showPicker still focuses on click');
assert.strictEqual(clickMissingEvent.prevented, false, 'native icon behavior stays when showPicker is missing');

const clickThrows = dateInput({ showPicker: 'throws' });
assert.doesNotThrow(() => picker.onDateClick(clickEvent(clickThrows)));
assert.strictEqual(clickThrows.pickerCalls, 1);
assert.ok(clickThrows.focused >= 2);

const keyboardClick = dateInput({ showPicker: 'present' });
const keyboardEvent = clickEvent(keyboardClick, { detail: 0 });
assert.strictEqual(picker.onDateClick(keyboardEvent), false, 'keyboard-synthesized click does not open the picker');
assert.strictEqual(keyboardClick.pickerCalls, 0);
assert.strictEqual(keyboardEvent.prevented, false);

const root = fakeRoot();
const bound = dateInput({ showPicker: 'present', value: '' });
picker.bindClickToOpen(root);
picker.bindClickToOpen(root);
root.dispatch('click', clickEvent(bound));
assert.strictEqual(bound.pickerCalls, 1, 'binding twice does not open the picker twice');

const typed = { key: '1', target: bound, prevented: false, preventDefault() { this.prevented = true; } };
root.dispatch('keydown', typed);
assert.strictEqual(bound.pickerCalls, 1, 'keydown does not call showPicker');
assert.strictEqual(typed.prevented, false, 'keydown is not cancelled, so typing still works');
assert.deepStrictEqual(Object.keys(root.listeners), ['click'], 'only click is bound');
bound.value = '2026-12-02';
assert.strictEqual(bound.value, '2026-12-02', 'a typed date value is kept');

const timeInput = {
  tagName: 'INPUT',
  type: 'time',
  disabled: false,
  readOnly: false,
  pickerCalls: 0,
  matches() { return false; },
  closest() { return null; },
  showPicker() { this.pickerCalls += 1; },
};
assert.strictEqual(picker.onDateClick(clickEvent(timeInput)), false);
assert.strictEqual(timeInput.pickerCalls, 0, 'time inputs are not opened by the date helper');

const start = dateInput({ showPicker: 'present', value: '2026-12-01' });
const endEmpty = dateInput({ showPicker: 'present', value: '' });
assert.strictEqual(picker.onStartChosen(start, endEmpty), true, 'empty end date opens after start is chosen');
assert.strictEqual(endEmpty.min, '2026-12-01', 'end min is the start date');
assert.strictEqual(endEmpty.pickerCalls, 1);

const endFilled = dateInput({ showPicker: 'present', value: '2026-12-05' });
assert.strictEqual(picker.onStartChosen(start, endFilled), false, 'a filled end date does not reopen');
assert.strictEqual(endFilled.pickerCalls, 0);
assert.strictEqual(endFilled.min, '2026-12-01');

const endNoPicker = dateInput({ showPicker: 'absent', value: '' });
assert.doesNotThrow(() => picker.onStartChosen(start, endNoPicker));
assert.strictEqual(picker.onStartChosen(start, endNoPicker), false);
assert.ok(endNoPicker.focused >= 2);
assert.strictEqual(endNoPicker.min, '2026-12-01');

const endThrows = dateInput({ showPicker: 'throws', value: '' });
assert.doesNotThrow(() => picker.onStartChosen(start, endThrows));
assert.strictEqual(endThrows.pickerCalls, 1);

start.value = '';
picker.onStartChosen(start, endFilled);
assert.strictEqual(endFilled.min, '', 'clearing start removes the end min');
assert.ok(endFilled.removed.indexOf('min') !== -1);

const rangeStart = dateInput({ showPicker: 'present', value: '2026-11-20' });
const rangeEnd = dateInput({ showPicker: 'present', value: '' });
picker.bindStartEnd(rangeStart, rangeEnd);
assert.strictEqual(rangeEnd.min, '2026-11-20', 'min is applied when the range is bound');
rangeStart.value = '2026-11-24';
rangeStart.dispatch('change');
assert.strictEqual(rangeEnd.min, '2026-11-24');
assert.strictEqual(rangeEnd.pickerCalls, 1, 'change opens end only while it is empty');
rangeEnd.value = '2026-11-26';
rangeStart.value = '2026-11-25';
rangeStart.dispatch('change');
assert.strictEqual(rangeEnd.pickerCalls, 1, 'a later change does not reopen a filled end date');
assert.strictEqual(rangeEnd.min, '2026-11-25');

const rootDir = path.resolve(__dirname, '../..');
const overviewJs = fs.readFileSync(path.join(rootDir, 'public/js/admin-client-projects.js'), 'utf8');
assert.ok(overviewJs.includes('AdminDateFieldPicker.openPicker'), 'pencil click opens the picker in the click handler');
assert.ok(overviewJs.includes('bindClickToOpen'), 'visit and other date inputs on the page share the click helper');
assert.ok(overviewJs.includes('bindStartEnd'), 'schedule start/end uses the range helper');
const inline = overviewJs.slice(
  overviewJs.indexOf('function initOverviewInlineEdit'),
  overviewJs.indexOf('document.addEventListener(\'DOMContentLoaded\'')
);
assert.ok(inline.includes('openPicker(firstDate)'), 'pencil handler calls openPicker directly');
assert.ok(!inline.includes('setTimeout'), 'the overview pencil does not defer showPicker');
const layout = fs.readFileSync(path.join(rootDir, 'resources/views/admin/layouts/app.blade.php'), 'utf8');
assert.ok(layout.includes('js/admin-date-field-picker.js'), 'admin layout loads the shared helper');

console.log('admin-date-field-picker.test.js: ok');
