{{--
  Actions for a GET list-filter form. The Apply control stays in the form
  so Enter submits when JavaScript is off, and it is clipped out of view.
  Reset submits the sibling reset form (see list_filter_reset_form).

  @include('admin.partials.list_filter_actions', [
    'resetFormId' => 'admin-list-reset-example',
    'resetClass' => 'admin-btn admin-btn--ghost admin-btn--sm',
  ])
--}}
@php
  $resetFormId = $resetFormId ?? 'admin-list-reset';
  $resetClass = $resetClass ?? 'admin-btn admin-btn--ghost admin-btn--sm';
@endphp
<button type="submit" class="admin-list-filters__submit" tabindex="-1" aria-hidden="true">Apply</button>
<button type="submit" class="{{ $resetClass }}" form="{{ $resetFormId }}">Reset</button>
