/**
 * Live admin list filters.
 * Forms inside [data-admin-filters-accordion] apply as the user types
 * (search, debounced) or changes a select, date, or quick-filter chip.
 * Results swap in place. Enter still submits the form when JS is off.
 */
(function (root, factory) {
  var api = factory();
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = api;
  }
  if (root) root.AdminListFilters = api;
  if (typeof document !== 'undefined') {
    var boot = function () { api.mount(document); };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', boot);
    } else {
      boot();
    }
  }
})(typeof window !== 'undefined' ? window : globalThis, function () {
  var DEBOUNCE_MS = 300;
  var TEXT_TYPES = { text: 1, search: 1, textarea: 1 };
  var states = typeof WeakMap !== 'undefined' ? new WeakMap() : null;
  var stateList = [];

  function debounce(fn, wait, scheduler) {
    var set = (scheduler && scheduler.set) || function (cb, ms) { return setTimeout(cb, ms); };
    var clear = (scheduler && scheduler.clear) || function (id) { clearTimeout(id); };
    var timer = null;

    function debounced() {
      var args = Array.prototype.slice.call(arguments);
      var ctx = this;
      if (timer != null) clear(timer);
      timer = set(function () {
        timer = null;
        fn.apply(ctx, args);
      }, wait);
    }

    debounced.cancel = function () {
      if (timer != null) {
        clear(timer);
        timer = null;
      }
    };

    debounced.pending = function () {
      return timer != null;
    };

    return debounced;
  }

  function createRequestGuard(Abort) {
    var Ctor = Abort || (typeof AbortController !== 'undefined' ? AbortController : null);
    var seq = 0;
    var current = null;

    return {
      begin: function () {
        if (current && typeof current.abort === 'function') current.abort();
        seq += 1;
        var id = seq;
        var controller = Ctor ? new Ctor() : null;
        var signal = controller ? controller.signal : { aborted: false };
        var ticket = {
          id: id,
          signal: signal,
          abort: function () {
            if (controller) controller.abort();
            else signal.aborted = true;
          },
        };
        current = ticket;
        return ticket;
      },
      isCurrent: function (id) {
        return id === seq;
      },
    };
  }

  function shouldCommitSearch(value, minLength) {
    var text = value == null ? '' : String(value).trim();
    if (text === '') return true;
    var min = Number(minLength || 0);
    if (min > 0 && text.length < min) return false;
    return true;
  }

  function isApplicableDate(value) {
    if (value == null) return false;
    var text = String(value).trim();
    if (text === '') return true;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(text)) return false;
    var year = Number(text.slice(0, 4));
    var month = Number(text.slice(5, 7));
    var day = Number(text.slice(8, 10));
    if (month < 1 || month > 12 || day < 1 || day > 31) return false;
    var date = new Date(Date.UTC(year, month - 1, day));
    return date.getUTCFullYear() === year
      && date.getUTCMonth() === month - 1
      && date.getUTCDate() === day;
  }

  function sortParams(params) {
    var keys = [];
    params.forEach(function (_, key) {
      if (keys.indexOf(key) === -1) keys.push(key);
    });
    keys.sort();
    var sorted = new URLSearchParams();
    keys.forEach(function (key) {
      params.getAll(key).forEach(function (value) {
        if (String(value).trim() === '') return;
        sorted.append(key, value);
      });
    });
    return sorted;
  }

  function joinUrl(action, params) {
    var base = String(action || '').split('#')[0];
    var queryIndex = base.indexOf('?');
    if (queryIndex !== -1) base = base.slice(0, queryIndex);
    var qs = sortParams(params).toString();
    return base + (qs ? '?' + qs : '');
  }

  function buildUrl(action, fields, options) {
    options = options || {};
    var resetPage = options.resetPage !== false;
    var params = new URLSearchParams();
    (fields || []).forEach(function (field) {
      if (!field || !field.name || field.disabled) return;
      var type = String(field.type || '').toLowerCase();
      if (type === 'submit' || type === 'button' || type === 'reset' || type === 'image' || type === 'file') return;
      if ((type === 'checkbox' || type === 'radio') && !field.checked) return;
      if (field.name === 'page' && resetPage && !options.page) return;
      var value = field.value == null ? '' : String(field.value);
      if (TEXT_TYPES[type]) value = value.trim();
      if (value.trim() === '') return;
      params.append(field.name, value);
    });
    if (options.page) params.set('page', String(options.page));
    return joinUrl(action, params);
  }

  function normalizeUrl(href, baseOrigin) {
    var origin = baseOrigin || 'http://localhost';
    var url = new URL(href, origin);
    return joinUrl(url.pathname, new URLSearchParams(url.search));
  }

  function syncUrl(history, url) {
    var next = String(url);
    if (!history || typeof history.replaceState !== 'function') return next;
    history.replaceState(history.state, '', next);
    return next;
  }

  function fieldsAfterReset(fields, resetUrl, baseOrigin) {
    var url = new URL(resetUrl, baseOrigin || 'http://localhost');
    var params = url.searchParams;
    return (fields || []).map(function (field) {
      var copy = {
        name: field.name,
        value: field.value,
        type: field.type,
        disabled: field.disabled,
        checked: field.checked,
      };
      if (!field.name) return copy;
      var type = String(field.type || '').toLowerCase();
      if (type === 'submit' || type === 'button' || type === 'reset') return copy;
      if (params.has(field.name)) {
        copy.value = params.get(field.name);
        copy.checked = copy.value !== '';
        return copy;
      }
      copy.value = '';
      copy.checked = false;
      return copy;
    });
  }

  function fieldsForRequest(fields, committed, minLengths) {
    committed = committed || {};
    minLengths = minLengths || {};
    return (fields || []).map(function (field) {
      var type = String(field.type || '').toLowerCase();
      if (!TEXT_TYPES[type]) return field;
      var min = minLengths[field.name] || 0;
      if (shouldCommitSearch(field.value, min)) {
        return Object.assign({}, field, {
          value: field.value == null ? '' : String(field.value).trim(),
        });
      }
      var kept = committed[field.name] != null ? committed[field.name] : '';
      return Object.assign({}, field, { value: kept });
    });
  }

  function overlayTextParams(params, fields, committed, minLengths) {
    var ready = fieldsForRequest(fields, committed, minLengths);
    var next = new URLSearchParams(params.toString());
    ready.forEach(function (field) {
      var type = String(field.type || '').toLowerCase();
      if (!TEXT_TYPES[type] || !field.name) return;
      if (String(field.value).trim() === '') next.delete(field.name);
      else next.set(field.name, String(field.value).trim());
    });
    return next;
  }

  function isTextField(el) {
    if (!el) return false;
    if (el.tagName === 'TEXTAREA') return true;
    if (el.tagName !== 'INPUT') return false;
    var type = String(el.type || 'text').toLowerCase();
    return type === 'text' || type === 'search';
  }

  function isDateField(el) {
    return !!(el && el.tagName === 'INPUT' && String(el.type || '').toLowerCase() === 'date');
  }

  function minLengthOf(el) {
    if (!el || !el.getAttribute) return 0;
    var attr = el.getAttribute('minlength');
    if (attr != null && attr !== '') {
      var parsed = parseInt(attr, 10);
      return isNaN(parsed) ? 0 : parsed;
    }
    if (el.minLength && el.minLength > 0) return el.minLength;
    return 0;
  }

  function cssEscape(value) {
    if (typeof CSS !== 'undefined' && CSS.escape) return CSS.escape(String(value));
    return String(value).replace(/["\\]/g, '\\$&');
  }

  function pathOf(action, origin) {
    try {
      return new URL(action, origin || (typeof window !== 'undefined' ? window.location.origin : 'http://localhost')).pathname;
    } catch (err) {
      return String(action || '').split('?')[0];
    }
  }

  function fieldsFromForm(form) {
    var out = [];
    if (!form || !form.elements) return out;
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.name) return;
      out.push({
        name: el.name,
        value: el.value,
        type: String(el.type || (el.tagName === 'TEXTAREA' ? 'textarea' : '')).toLowerCase(),
        disabled: !!el.disabled,
        checked: !!el.checked,
      });
    });
    return out;
  }

  function writeFields(form, fields) {
    (fields || []).forEach(function (field) {
      if (!field.name) return;
      var el = form.querySelector('[name="' + cssEscape(field.name) + '"]');
      if (!el) return;
      var type = String(el.type || '').toLowerCase();
      if (type === 'checkbox' || type === 'radio') {
        el.checked = !!field.checked;
        return;
      }
      el.value = field.value == null ? '' : String(field.value);
    });
  }

  function stateFor(form) {
    if (states) {
      if (!states.has(form)) states.set(form, blankState());
      return states.get(form);
    }
    for (var i = 0; i < stateList.length; i++) {
      if (stateList[i].form === form) return stateList[i].state;
    }
    var created = blankState();
    stateList.push({ form: form, state: created });
    return created;
  }

  function blankState() {
    return {
      ready: false,
      guard: createRequestGuard(),
      lastUrl: '',
      debounced: null,
      minLengths: {},
      committed: {},
      sent: {},
    };
  }

  function isFilterForm(form) {
    if (!form || !form.tagName || form.tagName !== 'FORM') return false;
    if (form.hasAttribute('data-admin-list-reset-form')) return false;
    if (form.hasAttribute('data-admin-list-filters')) return true;
    if (!form.closest || !form.closest('[data-admin-filters-accordion]')) return false;
    return String(form.getAttribute('method') || 'get').toLowerCase() === 'get';
  }

  function ensureState(form) {
    var state = stateFor(form);
    if (state.ready) return state;
    state.ready = true;
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!isTextField(el) || !el.name) return;
      var min = minLengthOf(el);
      state.minLengths[el.name] = min;
      var value = String(el.value || '').trim();
      state.committed[el.name] = shouldCommitSearch(value, min) ? value : '';
    });
    state.debounced = debounce(function () {
      runApply(form, { resetPage: true });
    }, DEBOUNCE_MS);
    if (typeof window !== 'undefined') {
      state.lastUrl = normalizeUrl(window.location.href, window.location.origin);
    }
    return state;
  }

  function textFieldsReady(form, state) {
    var ready = true;
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!isTextField(el) || !el.name) return;
      var min = state.minLengths[el.name] != null ? state.minLengths[el.name] : minLengthOf(el);
      if (!shouldCommitSearch(el.value, min)) ready = false;
    });
    return ready;
  }

  function owningFilterForm(node) {
    if (!node) return null;
    var doc = node.ownerDocument || (typeof document !== 'undefined' ? document : null);
    if (!doc) return null;
    var page = node.closest && node.closest('[data-admin-list-page]');
    var scope = page || doc;
    var marked = scope.querySelector('[data-admin-list-filters]');
    if (marked) return marked;
    var details = scope.querySelector('[data-admin-filters-accordion]');
    if (!details) return null;
    var forms = details.querySelectorAll('form');
    for (var i = 0; i < forms.length; i++) {
      if (isFilterForm(forms[i])) return forms[i];
    }
    return null;
  }

  function resultsFor(form) {
    var doc = form.ownerDocument;
    var page = form.closest('[data-admin-list-page]');
    return (page || doc).querySelector('[data-admin-list-results]');
  }

  function setLoading(form, on) {
    var results = resultsFor(form);
    if (!results) return;
    results.classList.toggle('is-loading', !!on);
    if (on) results.setAttribute('aria-busy', 'true');
    else results.removeAttribute('aria-busy');
  }

  function captureCaret() {
    if (typeof document === 'undefined') return null;
    var el = document.activeElement;
    if (!isTextField(el)) return null;
    return {
      el: el,
      value: el.value,
      start: el.selectionStart,
      end: el.selectionEnd,
    };
  }

  function restoreCaret(snap) {
    if (!snap || !snap.el || !snap.el.isConnected) return;
    if (snap.el.value !== snap.value) return;
    if (document.activeElement !== snap.el) snap.el.focus();
    try {
      if (typeof snap.start === 'number') snap.el.setSelectionRange(snap.start, snap.end);
    } catch (err) { /* date-like inputs */ }
  }

  function rememberSent(state, url) {
    state.sent = {};
    try {
      var parsed = new URL(url, window.location.origin);
      parsed.searchParams.forEach(function (value, key) {
        state.sent[key] = value;
      });
    } catch (err) {
      state.sent = {};
    }
    Object.keys(state.minLengths).forEach(function (key) {
      state.committed[key] = state.sent[key] != null ? state.sent[key] : '';
    });
  }

  function runApply(form, options) {
    options = options || {};
    var state = ensureState(form);
    if (state.debounced) state.debounced.cancel();
    var fields = fieldsForRequest(fieldsFromForm(form), state.committed, state.minLengths);
    var url = buildUrl(form.getAttribute('action') || window.location.pathname, fields, {
      resetPage: options.resetPage !== false,
      page: options.page,
    });
    fetchUrl(form, url);
  }

  function scheduleText(form) {
    var state = ensureState(form);
    if (!textFieldsReady(form, state)) {
      if (state.debounced) state.debounced.cancel();
      return;
    }
    state.debounced();
  }

  function resetFormFor(filterForm) {
    var buttons = filterForm.querySelectorAll('[form]');
    for (var i = 0; i < buttons.length; i++) {
      var id = buttons[i].getAttribute('form');
      if (!id) continue;
      var other = filterForm.ownerDocument.getElementById(id);
      if (other && other.hasAttribute('data-admin-list-reset-form')) return other;
    }
    if (filterForm.parentElement) {
      return filterForm.parentElement.querySelector('[data-admin-list-reset-form]');
    }
    return null;
  }

  function resetUrlFromForm(resetForm) {
    var params = new URLSearchParams();
    Array.prototype.forEach.call(resetForm.elements, function (el) {
      if (!el.name || el.type === 'submit' || el.type === 'button') return;
      if (String(el.value).trim() === '') return;
      params.append(el.name, el.value);
    });
    return joinUrl(resetForm.getAttribute('action') || window.location.pathname, params);
  }

  function runReset(resetForm) {
    var filter = null;
    var ownerId = resetForm.getAttribute('data-filters-form');
    if (ownerId) filter = resetForm.ownerDocument.getElementById(ownerId);
    if (!filter || !isFilterForm(filter)) {
      var doc = resetForm.ownerDocument;
      filter = doc.querySelector('[data-admin-list-filters]');
    }
    var url = resetUrlFromForm(resetForm);
    if (!filter) {
      window.location.assign(url);
      return;
    }
    var state = ensureState(filter);
    if (state.debounced) state.debounced.cancel();
    writeFields(filter, fieldsAfterReset(fieldsFromForm(filter), url, window.location.origin));
    fetchUrl(filter, url);
  }

  function applyNamedFilter(form, name, value, toggle) {
    var el = form.querySelector('[name="' + cssEscape(name) + '"]');
    if (toggle && el && el.value === value) {
      if (String(el.type || '').toLowerCase() === 'hidden') el.remove();
      else el.value = '';
    } else if (value === '' && el && String(el.type || '').toLowerCase() === 'hidden') {
      el.remove();
    } else if (!el) {
      if (value === '') {
        runApply(form, { immediate: true, resetPage: true });
        return;
      }
      el = form.ownerDocument.createElement('input');
      el.type = 'hidden';
      el.name = name;
      el.value = value;
      form.appendChild(el);
    } else {
      el.value = value;
    }
    runApply(form, { immediate: true, resetPage: true });
  }

  function updateBadge(liveDetails, nextDetails) {
    var wasOpen = liveDetails.open;
    var count = nextDetails.getAttribute('data-active-count') || '0';
    liveDetails.setAttribute('data-active-count', count);
    var nextBadge = nextDetails.querySelector('.admin-filters-accordion__badge');
    var liveBadge = liveDetails.querySelector('.admin-filters-accordion__badge');
    if (!nextBadge || String(count) === '0') {
      if (liveBadge) liveBadge.remove();
    } else {
      if (!liveBadge) {
        liveBadge = liveDetails.ownerDocument.createElement('span');
        liveBadge.className = 'admin-filters-accordion__badge';
        var title = liveDetails.querySelector('.admin-filters-accordion__title');
        if (title) title.insertAdjacentElement('afterend', liveBadge);
        else {
          var summary = liveDetails.querySelector('summary');
          if (summary) summary.appendChild(liveBadge);
        }
      }
      if (liveBadge) liveBadge.textContent = (nextBadge.textContent || '').trim();
    }
    if (liveDetails.open !== wasOpen) liveDetails.open = wasOpen;
  }

  function mirrorForm(liveForm, nextForm, state) {
    if (!nextForm) return;
    var seen = {};
    Array.prototype.forEach.call(nextForm.elements, function (next) {
      if (!next.name) return;
      var type = String(next.type || '').toLowerCase();
      if (type === 'submit' || type === 'button' || type === 'reset') return;
      seen[next.name] = true;
      var live = liveForm.querySelector('[name="' + cssEscape(next.name) + '"]');
      if (!live) {
        if (type === 'hidden') {
          var hidden = liveForm.ownerDocument.createElement('input');
          hidden.type = 'hidden';
          hidden.name = next.name;
          hidden.value = next.value;
          liveForm.appendChild(hidden);
        }
        return;
      }
      if (isTextField(live)) {
        var sentValue = '';
        if (state && state.sent && Object.prototype.hasOwnProperty.call(state.sent, live.name)) {
          sentValue = String(state.sent[live.name]);
        }
        if (live.value.trim() !== sentValue.trim()) return;
        if (live.value.trim() === String(next.value == null ? '' : next.value).trim()) return;
      }
      if (type === 'checkbox' || type === 'radio') {
        live.checked = !!next.checked;
        return;
      }
      if (live.value !== next.value) live.value = next.value;
    });
    Array.prototype.slice.call(liveForm.querySelectorAll('input[type="hidden"]')).forEach(function (live) {
      if (!live.name || seen[live.name]) return;
      live.remove();
    });
  }

  function replaceSync(liveDoc, nextDoc) {
    var nextNodes = nextDoc.querySelectorAll('[data-admin-list-sync]');
    Array.prototype.forEach.call(nextNodes, function (next) {
      var key = next.getAttribute('data-admin-list-sync');
      if (!key) return;
      var live = liveDoc.querySelector('[data-admin-list-sync="' + cssEscape(key) + '"]');
      if (live) live.innerHTML = next.innerHTML;
    });
  }

  function dismissTransientUi(doc) {
    if (!doc.querySelector('.cp-status-menu:not([hidden])')) return;
    try {
      doc.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    } catch (err) { /* older DOM */ }
  }

  function rebind(root) {
    if (!root || typeof window === 'undefined') return;
    if (window.AdminProjectListRows && typeof window.AdminProjectListRows.bind === 'function') {
      window.AdminProjectListRows.bind(root);
    }
    if (window.AdminContactHold && typeof window.AdminContactHold.bind === 'function') {
      window.AdminContactHold.bind(root);
    }
    if (typeof window.cpBindProjectListInteractions === 'function') {
      window.cpBindProjectListInteractions(root);
    }
    try {
      root.ownerDocument.dispatchEvent(new CustomEvent('admin-list-filters:updated', {
        detail: { root: root },
      }));
    } catch (err) { /* custom event unsupported */ }
  }

  function swapFromHtml(form, html, state) {
    var doc = form.ownerDocument;
    var parsed = new DOMParser().parseFromString(html, 'text/html');
    var nextResults = parsed.querySelector('[data-admin-list-results]');
    if (!nextResults) {
      if (parsed.querySelector('input[name="password"], form[action*="login"]')) {
        window.location.reload();
      }
      throw new Error('missing results');
    }
    var liveDetails = form.closest('[data-admin-filters-accordion]');
    var nextDetails = null;
    if (liveDetails && liveDetails.id && parsed.getElementById) {
      nextDetails = parsed.getElementById(liveDetails.id);
    }
    if (!nextDetails) nextDetails = parsed.querySelector('[data-admin-filters-accordion]');
    if (liveDetails && nextDetails) updateBadge(liveDetails, nextDetails);
    var nextForm = nextDetails
      ? (nextDetails.querySelector('[data-admin-list-filters]') || nextDetails.querySelector('form[method="get"]:not([data-admin-list-reset-form])'))
      : null;
    if (nextForm) mirrorForm(form, nextForm, state);

    dismissTransientUi(doc);
    var liveResults = resultsFor(form);
    if (liveResults) liveResults.innerHTML = nextResults.innerHTML;
    replaceSync(doc, parsed);
    if (liveResults) rebind(liveResults);
  }

  function fetchUrl(form, url) {
    var state = ensureState(form);
    var normalized = normalizeUrl(url, window.location.origin);
    if (state.lastUrl === normalized) return;
    var ticket = state.guard.begin();
    rememberSent(state, normalized);
    setLoading(form, true);
    var caret = captureCaret();
    window.fetch(normalized, {
      method: 'GET',
      credentials: 'same-origin',
      cache: 'no-store',
      signal: ticket.signal,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'text/html',
      },
    }).then(function (res) {
      if (!state.guard.isCurrent(ticket.id)) return null;
      if (res.redirected && /\/login(?:\?|$)/.test(res.url)) {
        window.location.assign(res.url);
        return null;
      }
      if (!res.ok) throw new Error('filter request failed');
      return res.text();
    }).then(function (html) {
      if (html == null || !state.guard.isCurrent(ticket.id)) return;
      swapFromHtml(form, html, state);
      state.lastUrl = normalized;
      syncUrl(window.history, normalized);
      restoreCaret(caret);
    }).catch(function (err) {
      if (err && err.name === 'AbortError') return;
      if (!state.guard.isCurrent(ticket.id)) return;
    }).then(function () {
      if (state.guard.isCurrent(ticket.id)) setLoading(form, false);
    });
  }

  function onInput(event) {
    var el = event.target;
    if (!el || !el.form || !isFilterForm(el.form)) return;
    if (el.__adminListComposing) return;
    if (isTextField(el)) scheduleText(el.form);
  }

  function onChange(event) {
    var el = event.target;
    if (!el || !el.form || !isFilterForm(el.form)) return;
    if (isTextField(el)) return;
    if (isDateField(el)) {
      if (!isApplicableDate(el.value)) return;
      runApply(el.form, { immediate: true, resetPage: true });
      return;
    }
    var type = String(el.type || '').toLowerCase();
    if (el.tagName === 'SELECT' || type === 'checkbox' || type === 'radio') {
      runApply(el.form, { immediate: true, resetPage: true });
    }
  }

  function onSubmit(event) {
    var form = event.target;
    if (!form || form.tagName !== 'FORM') return;
    if (form.hasAttribute('data-admin-list-reset-form')) {
      event.preventDefault();
      runReset(form);
      return;
    }
    if (isFilterForm(form)) {
      event.preventDefault();
      runApply(form, { immediate: true, resetPage: true });
      return;
    }
    if (String(form.getAttribute('method') || 'get').toLowerCase() !== 'get') return;
    if (!form.closest('[data-admin-list-results]')) return;
    var filter = owningFilterForm(form);
    if (!filter) return;
    if (pathOf(form.getAttribute('action') || form.action) !== pathOf(filter.getAttribute('action') || filter.action)) return;
    event.preventDefault();
    var state = ensureState(filter);
    var built = buildUrl(form.getAttribute('action') || form.action, fieldsFromForm(form), { resetPage: true });
    var parsed = new URL(built, window.location.origin);
    var params = overlayTextParams(parsed.searchParams, fieldsFromForm(filter), state.committed, state.minLengths);
    fetchUrl(filter, joinUrl(parsed.pathname, params));
  }

  function onClick(event) {
    if (event.defaultPrevented) return;
    if (event.button != null && event.button !== 0) return;
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    var target = event.target;
    if (!target || !target.closest) return;

    var chip = target.closest('[data-admin-list-chip]');
    if (chip) {
      var chipForm = owningFilterForm(chip);
      if (!chipForm) return;
      var name = chip.getAttribute('data-filter-name');
      if (!name) return;
      event.preventDefault();
      applyNamedFilter(
        chipForm,
        name,
        chip.getAttribute('data-filter-value') || '',
        chip.getAttribute('data-filter-toggle') !== 'off'
      );
      return;
    }

    var link = target.closest('a[href]');
    if (!link) return;
    if (link.target && link.target !== '_self') return;
    var pager = link.closest('.admin-pagination, .bp-list-pager');
    if (!pager || !pager.closest('[data-admin-list-results]')) return;
    var filterForm = owningFilterForm(link);
    if (!filterForm) return;
    var linkUrl;
    try {
      linkUrl = new URL(link.href, window.location.origin);
    } catch (err) {
      return;
    }
    if (linkUrl.origin !== window.location.origin) return;
    if (linkUrl.pathname !== pathOf(filterForm.getAttribute('action') || filterForm.action)) return;
    event.preventDefault();
    var state = ensureState(filterForm);
    var params = overlayTextParams(linkUrl.searchParams, fieldsFromForm(filterForm), state.committed, state.minLengths);
    fetchUrl(filterForm, joinUrl(linkUrl.pathname, params));
  }

  function onCompositionStart(event) {
    if (isTextField(event.target)) event.target.__adminListComposing = true;
  }

  function onCompositionEnd(event) {
    var el = event.target;
    if (!isTextField(el)) return;
    el.__adminListComposing = false;
    if (el.form && isFilterForm(el.form)) scheduleText(el.form);
  }

  function mount(doc) {
    doc = doc || (typeof document !== 'undefined' ? document : null);
    if (!doc || doc.__adminListFiltersMounted) return;
    doc.__adminListFiltersMounted = true;
    doc.addEventListener('input', onInput);
    doc.addEventListener('change', onChange);
    doc.addEventListener('submit', onSubmit, true);
    doc.addEventListener('click', onClick);
    doc.addEventListener('compositionstart', onCompositionStart);
    doc.addEventListener('compositionend', onCompositionEnd);
    var forms = doc.querySelectorAll('[data-admin-list-filters], [data-admin-filters-accordion] form');
    Array.prototype.forEach.call(forms, function (form) {
      if (isFilterForm(form)) ensureState(form);
    });
  }

  return {
    DEBOUNCE_MS: DEBOUNCE_MS,
    debounce: debounce,
    createRequestGuard: createRequestGuard,
    shouldCommitSearch: shouldCommitSearch,
    isApplicableDate: isApplicableDate,
    buildUrl: buildUrl,
    normalizeUrl: normalizeUrl,
    syncUrl: syncUrl,
    fieldsAfterReset: fieldsAfterReset,
    fieldsForRequest: fieldsForRequest,
    overlayTextParams: overlayTextParams,
    mount: mount,
  };
});
