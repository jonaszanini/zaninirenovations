{{--
  Collapsible Filters card for admin list pages.

  @component('admin.partials.filters_accordion', [
    'id' => 'admin-filters-client-projects',
    'storageKey' => 'admin-filters:client-projects',
    'activeCount' => $activeFilterCount,
    'hint' => 'Optional helper text shown inside the open panel.',
  ])
    <form method="get" class="cp-filters" data-admin-list-filters>…</form>
  @endcomponent

  Collapsed by default. Opens when $activeCount > 0 unless the user
  explicitly closed it (localStorage; see public/js/admin-filters-accordion.js).

  Live filtering (public/js/admin-list-filters.js) is the one behavior for
  every list that uses this accordion: search is debounced, selects, dates,
  and [data-admin-list-chip] controls apply immediately, and the
  [data-admin-list-results] region swaps in place. Keep a clipped Apply
  submit in the form (list_filter_actions) so Enter still works without JS,
  and a real Reset button that posts list_filter_reset_form.
--}}
@php
  $id = $id ?? 'admin-filters';
  $storageKey = $storageKey ?? ('admin-filters:'.$id);
  $activeCount = (int) ($activeCount ?? 0);
  $hint = $hint ?? null;
  $panelId = $id.'-panel';
@endphp
<details
  class="admin-filters-accordion admin-card"
  id="{{ $id }}"
  data-admin-filters-accordion
  data-storage-key="{{ $storageKey }}"
  data-active-count="{{ $activeCount }}"
  @if ($activeCount > 0) open @endif
>
  <summary
    class="admin-filters-accordion__summary admin-chevron-summary"
    aria-controls="{{ $panelId }}"
  >
    <span class="admin-filters-accordion__icon" aria-hidden="true"><i class="fa fa-filter"></i></span>
    <span class="admin-filters-accordion__title">
      Filters
      @if (filled($hint))
        <x-admin.info-tip label="Filters">{{ $hint }}</x-admin.info-tip>
      @endif
    </span>
    @if ($activeCount > 0)
      <span class="admin-filters-accordion__badge">{{ $activeCount }} active</span>
    @endif
  </summary>
  <div class="admin-filters-accordion__panel" id="{{ $panelId }}">
    {{ $slot }}
  </div>
</details>
