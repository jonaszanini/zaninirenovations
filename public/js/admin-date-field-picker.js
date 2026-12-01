/**
 * Open a native date calendar from a click anywhere on the field, and from
 * an explicit user gesture (the overview pencil). Keyboard focus and typing
 * stay with the browser: Tab, focus(), and keydown never call showPicker.
 */
(function (root, factory) {
  var api = factory();
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = api;
  }
  root.AdminDateFieldPicker = api;
})(typeof window !== 'undefined' ? window : globalThis, function () {
  var DATE_SEL = 'input[type="date"]';

  function isDateInput(el) {
    if (!el) return false;
    if (el.matches) return !!el.matches(DATE_SEL);
    return String(el.tagName || '').toUpperCase() === 'INPUT' && el.type === 'date';
  }

  function canOpen(el) {
    return isDateInput(el) && !el.disabled && !el.readOnly;
  }

  function focusInput(input) {
    if (!input || typeof input.focus !== 'function') return;
    try {
      input.focus();
    } catch (err) { /* ignore */ }
  }

  /**
   * Focus the field and open its calendar inside the current user gesture.
   * Browsers without showPicker, or a showPicker that throws, fall back to focus.
   */
  function openPicker(input) {
    if (!canOpen(input)) return false;
    focusInput(input);
    if (typeof input.showPicker !== 'function') {
      focusInput(input);
      return false;
    }
    try {
      input.showPicker();
      return true;
    } catch (err) {
      focusInput(input);
      return false;
    }
  }

  function dateInputFromEvent(event) {
    var target = event && event.target;
    if (!target || typeof target.closest !== 'function') return null;
    return target.closest(DATE_SEL);
  }

  /**
   * Click anywhere on a date input (not only the calendar icon).
   * detail 0 is a keyboard-synthesized click, which must not open the picker
   * so typed dates keep working. Keydown is not handled here.
   */
  function onDateClick(event) {
    if (!event || event.defaultPrevented) return false;
    if (event.detail === 0) return false;
    var input = dateInputFromEvent(event);
    if (!canOpen(input)) return false;
    if (typeof input.showPicker === 'function' && typeof event.preventDefault === 'function') {
      event.preventDefault();
    }
    return openPicker(input);
  }

  function bindClickToOpen(rootEl) {
    if (!rootEl || typeof rootEl.addEventListener !== 'function') return;
    if (rootEl._adminDateFieldPickerBound) return;
    rootEl._adminDateFieldPickerBound = true;
    rootEl.addEventListener('click', onDateClick);
  }

  function syncEndMin(start, end) {
    if (!isDateInput(start) || !isDateInput(end)) return;
    if (start.value) {
      end.min = start.value;
    } else if (typeof end.removeAttribute === 'function') {
      end.removeAttribute('min');
    } else {
      end.min = '';
    }
  }

  /**
   * After a start date is chosen, keep end >= start. Open the end calendar
   * only when end is still empty.
   */
  function onStartChosen(start, end) {
    syncEndMin(start, end);
    if (!isDateInput(start) || !isDateInput(end)) return false;
    if (start.value && !end.value) return openPicker(end);
    return false;
  }

  function bindStartEnd(start, end) {
    if (!isDateInput(start) || !isDateInput(end) || start._adminDateRangeBound) return;
    start._adminDateRangeBound = true;
    syncEndMin(start, end);
    start.addEventListener('change', function () {
      onStartChosen(start, end);
    });
  }

  return {
    isDateInput: isDateInput,
    canOpen: canOpen,
    openPicker: openPicker,
    onDateClick: onDateClick,
    bindClickToOpen: bindClickToOpen,
    syncEndMin: syncEndMin,
    onStartChosen: onStartChosen,
    bindStartEnd: bindStartEnd,
  };
});
