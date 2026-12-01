{{--
  No-JS reset target. Place this after the filter form, never inside it.
  The visible Reset button uses form="{{ $resetFormId }}".

  @include('admin.partials.list_filter_reset_form', [
    'resetFormId' => 'admin-list-reset-example',
    'resetAction' => route('admin.example.index'),
    'resetParams' => ['list' => 'ongoing'],
  ])
--}}
<form id="{{ $resetFormId }}" method="get" action="{{ $resetAction }}" data-admin-list-reset-form hidden>
  @foreach (($resetParams ?? []) as $name => $value)
    @if ($value !== null && $value !== '')
      <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endif
  @endforeach
</form>
