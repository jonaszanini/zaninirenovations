@php
  $index = $index ?? 0;
  $lineType = $lineType ?? 'other';
  $linkedExpenseIds = $linkedExpenseIds ?? [];
  $expenseChoices = $expenseChoices ?? [];
@endphp
<div class="cp-invoice-expense-picker @if ($lineType !== 'material') is-hidden @endif">
  <div class="cp-invoice-expense-picker__head">
    <span>Project expenses</span>
    <x-admin.info-tip label="Project expenses">Tick one or more receipts. The amount becomes their sum and stays read-only until you unlink. Descriptions can still be edited. An expense already billed on another invoice cannot be selected.</x-admin.info-tip>
    <button type="button" class="admin-btn admin-btn--ghost admin-btn--sm cp-invoice-unlink-expenses">Unlink</button>
  </div>
  @forelse ($expenseChoices as $choice)
    @php
      $choiceId = (int) $choice['id'];
      $checked = in_array($choiceId, $linkedExpenseIds, true);
      $blocked = ! empty($choice['blocked']) && ! $checked;
    @endphp
    <label class="cp-invoice-expense-option @if ($blocked) is-blocked @endif">
      <input type="checkbox"
             class="cp-invoice-expense-check"
             name="items[{{ $index }}][expense_ids][]"
             value="{{ $choiceId }}"
             data-expense-desc="{{ $choice['description'] }}"
             data-expense-date="{{ $choice['occurred_on'] }}"
             data-expense-amount="{{ number_format((float) $choice['amount'], 2, '.', '') }}"
             @checked($checked)
             @disabled($blocked)>
      <span class="cp-invoice-expense-option__body">
        <span class="cp-invoice-expense-option__title">{{ $choice['description'] }}</span>
        <span class="cp-invoice-expense-option__meta">
          {{ $choice['occurred_on'] }}
          · {{ \App\Models\ClientProject::formatMoney($choice['amount']) }}
          @if ($blocked && ! empty($choice['invoice_number']))
            · On {{ $choice['invoice_number'] }}
          @endif
        </span>
      </span>
    </label>
  @empty
    <span class="cp-invoice-expense-empty">No expenses on this project yet.</span>
  @endforelse
</div>
