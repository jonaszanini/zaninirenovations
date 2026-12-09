@extends('admin.layouts.app')

@section('heading', 'Edit Invoice, '.$project->name)

@section('content')
  @php
    /*
     * Build the items array rendered on initial load. Need at least one
     * row visible so the user has something to type into. Saved items
     * are shown first; if none, three empty rows.
     */
    $existing = old('items') ?? array_map(
        fn ($i) => [
            'description' => $i['description'],
            'amount' => $i['amount'],
            'line_kind' => $i['line_kind'] ?? 'labour',
            'expense_id' => $i['expense_id'] ?? null,
            'type' => $i['type'] ?? \App\Models\ClientProjectInvoice::LINE_TYPE_OTHER,
            'expense_ids' => $i['expense_ids'] ?? [],
        ],
        $invoice->cleanItems()
    );
    if (empty($existing)) {
        $existing = [[
            'description' => '',
            'amount' => '',
            'line_kind' => 'labour',
            'expense_id' => null,
            'type' => $invoice->isManual()
                ? \App\Models\ClientProjectInvoice::LINE_TYPE_OTHER
                : \App\Models\ClientProjectInvoice::LINE_TYPE_INSTALLMENT,
            'expense_ids' => [],
        ]];
    }
    $expenseChoices = $expenseChoices ?? [];
    $installmentLineDescription = $installmentLineDescription ?? null;

    $isManual = $invoice->isManual();
    $isHourlyManual = $project->isHourly() && $isManual;
    $isFromTimeEntries = $isManual && $invoice->isFromTimeEntries();
    $manualDescription = old('manual_description', $invoice->installment_description);
    $manualTotal = old('manual_total', $invoice->subtotal> 0 ? number_format((float) $invoice->subtotal, 2, '.', '') : '');
    $dueOn = old('due_on', $invoice->due_on ? $invoice->due_on->toDateString() : null);
    $hstExempt = (bool) old('hst_exempt', $invoice->isHstExempt());

    $discountPercent = old(
        'discount_percent',
        $invoice->discount_percent !== null
            ? number_format((float) $invoice->discount_percent, 4, '.', '')
            : ''
    );
    $discountAmount = old(
        'discount_amount',
        $invoice->discount_amount !== null
            ? number_format((float) $invoice->discount_amount, 2, '.', '')
            : ''
    );
    $discountComment = old('discount_comment', $invoice->discount_comment ?? '');
    $clientNote = old('client_note', $invoice->client_note ?? '');

    // $lockedSubtotal + $lockedHst + $lockedTotalWithHst are provided by
    // the controller. For installment-linked invoices, $lockedHst is the
    // proportional share of the quotation's HST (NOT a flat 13% of the
    // subtotal), so HST-exempt quotation lines aren't re-taxed.
  @endphp

  <div class="admin-card cp-contract-editor-card">
    <div class="cp-contract-editor-toolbar">
      <div class="cp-contract-editor-toolbar-left">
        <a href="{{ route('admin.client-projects.show', $project) }}#invoice"
           class="admin-btn admin-btn--ghost admin-btn--sm">
          <i class="fa fa-arrow-left"></i> Back to project
        </a>
      </div>
      <div class="cp-contract-editor-toolbar-right">
        <a href="{{ route('admin.client-projects.show', $project) }}#invoice"
           class="admin-btn admin-btn--ghost admin-btn--sm">
          Cancel
        </a>
        <button type="submit"
                form="cp-invoice-form"
                class="admin-btn admin-btn--ghost admin-btn--sm"
                data-cp-invoice-intent="draft"
                data-hotkey-save>
          Save Draft
        </button>
        <button type="submit"
                form="cp-invoice-form"
                class="admin-btn admin-btn--primary admin-btn--sm"
                data-cp-invoice-intent="close">
          Save &amp; Close
        </button>
      </div>
    </div>

    <div class="cp-contract-editor-heading">
      <h3 class="cp-heading-reset">
        Invoice editor, <span class="cp-quotation-number">{{ $invoice->invoice_number }}</span>
        @if ($invoice->isSent())
          <span class="cp-badge cp-badge--sent cp-badge--ml">Sent</span>
        @elseif ($invoice->isPaid())
          <span class="cp-badge cp-badge--paid cp-badge--ml">Paid</span>
        @else
          <span class="cp-badge cp-badge--draft cp-badge--ml">Draft</span>
        @endif
      </h3>
      @include('admin.client_projects._invoice_payment_meta', ['invoice' => $invoice])
      <p class="admin-form-help admin-form-help--tight">
        @if ($isFromTimeEntries)
          Hourly invoice, prefilled from {{ $invoice->timeEntries->count() }} unbilled time entr{{ $invoice->timeEntries->count() === 1 ? 'y' : 'ies' }}.
          You can edit the descriptions and amounts freely before sending. Deleting this draft will release the entries back to "unbilled".
          Material lines are tax-included (no extra HST on materials); HST applies to labour only.
          Use <strong>Credit</strong> for a pre-tax deduction (e.g. deposit already paid toward an estimate). Enter the credit as a <strong>positive</strong> amount; it reduces labour before HST is calculated.
        @elseif ($isManual)
          Manual invoice, no installment link. Enter the pre-HST total and optionally itemise the work below.
        @else
          <strong>{{ $invoice->installmentTitle() }}</strong>
          <x-admin.info-tip label="Installment invoice lines">The installment line stays at the payment-plan amount. Its HST is the quotation share. Material lines are extra receipts and already include HST, so they are added at face value. Labour and other lines are extra pre-tax amounts, and HST is added on those. Special terms apply to the pre-tax amount only.</x-admin.info-tip>
        @endif
      </p>
    </div>

    <form action="{{ route('admin.client-projects.invoices.update', [$project, $invoice]) }}"
          method="post"
          id="cp-invoice-form">
      @csrf
      @method('PUT')

      @error('items')
        <p class="admin-form-error admin-form-error--block">{{ $message }}</p>
      @enderror

      <input type="hidden" name="intent" value="draft" id="cp-invoice-intent">

      {{-- Installment / header info ---------------------------------- --}}
      <div class="cp-quotation-form-grid">
        <div class="admin-form-group">
          <label>
            @if ($isFromTimeEntries) Source @else Linked installment @endif
          </label>
          @if ($isFromTimeEntries)
            <div class="cp-invoice-locked-field">
              <span class="cp-badge cp-badge--hourly">
                <i class="fa fa-clock-o"></i>
                Hourly, {{ $invoice->timeEntries->count() }} time entr{{ $invoice->timeEntries->count() === 1 ? 'y' : 'ies' }}
              </span>
            </div>
          @elseif ($isManual)
            <div class="cp-invoice-locked-field">
              <span class="cp-badge cp-badge--manual">Manual, no installment</span>
            </div>
          @else
            <div class="cp-invoice-locked-field">
              <strong>{{ $invoice->installmentTitle() }}</strong>
            </div>
          @endif
        </div>

        <div class="admin-form-group">
          <span class="admin-label-with-tip">
            <label for="cp-invoice-due">Due date</label>
            <span class="admin-label-with-tip__end">
              <span class="cp-required">*</span>
              <x-admin.info-tip label="Due date">Required before the invoice can be sent to the client. Leave a draft blank when the date is unknown. Blank drafts show Upon completion until you choose a date.</x-admin.info-tip>
            </span>
          </span>
          <input type="date"
                 id="cp-invoice-due"
                 name="due_on"
                 class="admin-input"
                 value="{{ $dueOn }}">
        </div>
      </div>

      {{-- The HST toggle now lives inline in the totals breakdown below
           (look for the checkbox next to the HST row). We still need a
           hidden input so the form posts the current value — JS keeps it
           in sync with the inline checkbox. --}}
      <input type="hidden" name="hst_exempt" id="cp-invoice-hst-exempt-hidden" value="{{ $hstExempt ? '1' : '0' }}">

      @if ($isManual)
        <div class="admin-form-grid-2">
          <div class="admin-form-group">
            <label for="cp-invoice-manual-desc">Invoice description</label>
            <input type="text"
                   id="cp-invoice-manual-desc"
                   name="manual_description"
                   class="admin-input"
                   maxlength="255"
                   value="{{ $manualDescription }}"
                   placeholder="e.g. Extra work, additional drywall">
          </div>
          @unless ($isHourlyManual)
            <div class="admin-form-group">
              <label for="cp-invoice-manual-total">Pre-HST total (CAD)</label>
              <input type="text"
                     id="cp-invoice-manual-total"
                     name="manual_total"
                     class="admin-input cp-money-input"
                     inputmode="decimal"
                     autocomplete="off"
                     placeholder="0.00"
                     value="{{ $manualTotal }}" data-cp-money-entry="direct">
              <p class="admin-form-help admin-form-help--tight">
                If you itemise the work below, the sum of the line items will be used instead.
              </p>
            </div>
          @else
            <div class="admin-form-group">
                <span class="admin-form-help cp-invoice-help-block">
                  Mark each line as Labour (pre-tax), <strong>Credit</strong> (pre-tax deduction, enter a positive amount), or Materials/Gas (<strong>amount includes HST</strong>). Invoice HST applies to net labour only, materials and gas pass through tax-included.
                </span>
            </div>
          @endunless
        </div>
      @else
        @php
          $lockedHstDisplay = $hstExempt ? 0.0 : (float) $lockedHst;
          $lockedTotalDisplay = $hstExempt ? (float) $lockedSubtotal : (float) $lockedTotalWithHst;
        @endphp
        <div class="cp-invoice-locked-total">
          <div>
            <span class="admin-label-with-tip">
              <span class="admin-form-help">Locked total (from Financials)</span>
              <x-admin.info-tip label="Locked total">Reference only. Extra lines do not change this payment-plan amount.</x-admin.info-tip>
            </span>
          </div>
          <div class="cp-invoice-locked-total-value">
            <div class="cp-invoice-locked-total-subtotal">
              Subtotal: <strong>{{ \App\Models\ClientProject::formatMoney($lockedSubtotal) }}</strong>
            </div>
            <div class="cp-invoice-locked-total-subtotal @if ($hstExempt) is-hidden @endif" id="cp-invoice-locked-hst-row">
              HST (from quotation share): <strong id="cp-invoice-locked-hst">{{ \App\Models\ClientProject::formatMoney($lockedHstDisplay) }}</strong>
            </div>
            <div class="cp-invoice-locked-total-grand">
              <span id="cp-invoice-locked-total-label">{{ $hstExempt ? 'Total (no HST):' : 'Total (incl. HST):' }}</span>
              <strong id="cp-invoice-locked-total">{{ \App\Models\ClientProject::formatMoney($lockedTotalDisplay) }}</strong>
            </div>
          </div>
        </div>
      @endif

      {{-- Line items ------------------------------------------------- --}}
      <div class="cp-quotation-items-card cp-section-spaced">
        <div class="cp-quotation-items-header">
          <h4>Line items</h4>
        </div>

        <table class="cp-quotation-items-table" id="cp-invoice-items">
          <thead>
            <tr>
              <th class="col-description">Description</th>
              <th class="col-line-kind">Type</th>
              <th class="col-amount">Amount (CA$)</th>
              <th class="col-actions"><span class="visually-hidden">Actions</span></th>
            </tr>
          </thead>
          <tbody>
            @foreach ($existing as $i => $row)
              @php
                $lk = strtolower((string) ($row['line_kind'] ?? 'labour'));
                if (! in_array($lk, ['materials', 'labour_credit', 'gas'], true)) {
                    $lk = 'labour';
                }
                $expenseId = $row['expense_id'] ?? null;
                $lineType = strtolower((string) ($row['type'] ?? ($isManual ? 'other' : ($i === 0 ? 'installment' : 'other'))));
                if ($isManual && $lineType === 'installment') {
                    $lineType = 'other';
                }
                $linkedExpenseIds = array_values(array_filter(array_map('intval', (array) ($row['expense_ids'] ?? []))));
                $isInstallmentLine = ! $isHourlyManual && ! $isManual && $lineType === 'installment';
                $rowDescription = $isInstallmentLine && $installmentLineDescription
                    ? $installmentLineDescription
                    : ($row['description'] ?? '');
                $rowAmount = $isInstallmentLine
                    ? $lockedSubtotal
                    : ($row['amount'] ?? '');
                $amountLocked = $isInstallmentLine || ($lineType === 'material' && $linkedExpenseIds !== []);
                $allowNegativeAmount = $isHourlyManual
                    ? in_array($lk, ['labour', 'labour_credit'], true)
                    : (! $amountLocked && $lineType !== 'material');
              @endphp
              <tr class="cp-quotation-row" data-line-type="{{ $isHourlyManual ? $lk : $lineType }}">
                <td class="col-description">
                  @if ($isManual)
                    <input type="text"
                           name="items[{{ $i }}][description]"
                           class="admin-input cp-quotation-row-desc"
                           maxlength="2000"
                           value="{{ $rowDescription }}"
                           placeholder="Describe this line item"
                           @if($isInstallmentLine) readonly @endif>
                  @else
                    <textarea name="items[{{ $i }}][description]"
                              class="admin-input cp-quotation-row-desc"
                              rows="2"
                              placeholder="Describe this line item"
                              @if($isInstallmentLine) readonly @endif>{{ $rowDescription }}</textarea>
                  @endif
                  @unless ($isHourlyManual)
                    @include('admin.client_projects.invoice._expense_picker', [
                      'index' => $i,
                      'lineType' => $lineType,
                      'linkedExpenseIds' => $linkedExpenseIds,
                      'expenseChoices' => $expenseChoices,
                    ])
                  @endunless
                </td>
                <td class="col-line-kind">
                  @if ($isHourlyManual)
                    @if (!empty($expenseId))
                      <span class="cp-badge cp-badge--materials">Materials (expense)</span>
                      <input type="hidden" name="items[{{ $i }}][line_kind]" value="materials">
                      <input type="hidden" name="items[{{ $i }}][expense_id]" value="{{ (int) $expenseId }}">
                    @else
                      <select name="items[{{ $i }}][line_kind]" class="admin-input cp-invoice-line-kind" aria-label="Line type">
                        <option value="labour" @selected($lk === 'labour')>Labour</option>
                        <option value="labour_credit" @selected($lk === 'labour_credit')>Credit</option>
                        <option value="materials" @selected($lk === 'materials')>Materials</option>
                        <option value="gas" @selected($lk === 'gas')>Gas</option>
                      </select>
                    @endif
                  @elseif ($isInstallmentLine)
                    <input type="hidden" name="items[{{ $i }}][type]" value="installment">
                    <select class="admin-input cp-invoice-line-type" aria-label="Line type" disabled>
                      <option value="installment" selected>Installment</option>
                    </select>
                  @else
                    <select name="items[{{ $i }}][type]" class="admin-input cp-invoice-line-type" aria-label="Line type">
                      <option value="material" @selected($lineType === 'material')>Material</option>
                      <option value="labour" @selected($lineType === 'labour')>Labour</option>
                      <option value="other" @selected($lineType === 'other')>Other</option>
                    </select>
                  @endif
                </td>
                <td class="col-amount">
                  <input type="text"
                         inputmode="decimal"
                         autocomplete="off"
                         name="items[{{ $i }}][amount]"
                         value="{{ $rowAmount !== '' && $rowAmount !== null ? number_format((float) $rowAmount, 2, '.', '') : '' }}"
                         class="admin-input cp-money-input cp-quotation-row-amount"
                         placeholder="0.00" data-cp-money-entry="direct"
                         @if($amountLocked) readonly @endif
                         {{ $allowNegativeAmount ? ' data-cp-money-allow-negative' : '' }}>
                </td>
                <td class="col-actions">
                  @unless ($isInstallmentLine)
                    <button type="button"
                            class="admin-btn admin-btn--ghost admin-btn--sm cp-quotation-remove-row"
                            aria-label="Remove row">
                      <i class="fa fa-trash"></i>
                    </button>
                  @endunless
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>

        <div class="cp-quotation-add-row-slot cp-invoice-add-rows">
          <button type="button"
                  id="cp-invoice-add-row"
                  class="cp-quotation-add-row-btn">
            <i class="fa fa-plus"></i> Add row
          </button>
          @if ($isHourlyManual)
            <button type="button"
                    id="cp-invoice-add-labour-credit"
                    class="cp-quotation-add-row-btn"
                    title="Pre-tax deduction (e.g. prepaid toward estimate)">
              <i class="fa fa-minus-circle"></i> Add credit
            </button>
          @endif
        </div>

        @if ($isHourlyManual)
          <div class="cp-quotation-totals" id="cp-invoice-hourly-totals">
            <div class="cp-quotation-totals-row">
              <span>Labour subtotal (pre-HST)</span>
              <span id="cp-invoice-labour-sub">CA$0.00</span>
            </div>
            <div class="cp-quotation-totals-row">
              <span>Materials / Gas (tax-included)</span>
              <span id="cp-invoice-materials-sub">CA$0.00</span>
            </div>
            <div class="cp-quotation-totals-row cp-invoice-hst-row">
              <label class="admin-checkbox admin-checkbox--sm cp-invoice-hst-toggle" for="cp-invoice-include-hst">
                <input type="checkbox"
                       id="cp-invoice-include-hst"
                       class="admin-checkbox__input cp-invoice-include-hst"
                       title="Uncheck to exclude HST (e.g. cash payment)."
                       @checked(!$hstExempt)>
                <span class="admin-checkbox__mark" aria-hidden="true"></span>
                <span class="admin-checkbox__text" id="cp-invoice-hst-label">HST (13% on labour)</span>
              </label>
              <span id="cp-invoice-hst">CA$0.00</span>
            </div>
            <div class="cp-quotation-totals-row cp-quotation-totals-grand">
              <span id="cp-invoice-grand-label">Total due</span>
              <span id="cp-invoice-grand">CA$0.00</span>
            </div>
          </div>
        @else
          <div class="cp-quotation-totals" id="cp-invoice-standard-totals">
            @unless ($isManual || $isHourlyManual)
              <div class="cp-quotation-totals-row">
                <span>Line items subtotal</span>
                <span id="cp-invoice-line-subtotal">CA$0.00</span>
              </div>
              <div class="cp-quotation-totals-row cp-invoice-discount-field-row">
                <span>
                  <label for="cp-invoice-discount-pct">Discount (%)</label>
                  <x-admin.info-tip label="Discount">Pre-tax only. The client PDF and email call this special terms. Material lines are HST-included and are not reduced.</x-admin.info-tip>
                </span>
                <span class="cp-discount-field-value">
                  <input type="text"
                         inputmode="decimal"
                         name="discount_percent"
                         id="cp-invoice-discount-pct"
                         class="admin-input cp-input-amount"
                         value="{{ $discountPercent }}"
                         placeholder="0"
                         autocomplete="off">
                </span>
              </div>
              <div class="cp-quotation-totals-row cp-invoice-discount-field-row">
                <span><label for="cp-invoice-discount-amt">Discount (CAD)</label></span>
                <span class="cp-discount-field-value">
                  <input type="text"
                         inputmode="decimal"
                         name="discount_amount"
                         id="cp-invoice-discount-amt"
                         class="admin-input cp-money-input cp-input-amount"
                         data-cp-money-entry="direct"
                         value="{{ $discountAmount }}"
                         placeholder="0.00"
                         autocomplete="off">
                </span>
              </div>
              <div class="cp-quotation-totals-row cp-invoice-discount-field-row">
                <span>
                  <label for="cp-invoice-discount-comment">Discount note</label>
                  <x-admin.info-tip label="Discount note">Optional. Shown on the client PDF alongside special terms.</x-admin.info-tip>
                </span>
                <span class="cp-discount-field-value">
                  <input type="text"
                         name="discount_comment"
                         id="cp-invoice-discount-comment"
                         class="admin-input cp-input-note"
                         maxlength="120"
                         value="{{ $discountComment }}"
                         placeholder="e.g. Material"
                         autocomplete="off">
                </span>
              </div>
              <div class="cp-quotation-totals-row">
                <span>Net subtotal (pre-tax)</span>
                <span id="cp-invoice-net-subtotal">CA$0.00</span>
              </div>
            @else
              <div class="cp-quotation-totals-row">
                <span>Subtotal</span>
                <span id="cp-invoice-subtotal">CA$0.00</span>
              </div>
            @endunless
            <div class="cp-quotation-totals-row cp-invoice-hst-row">
              <label class="admin-checkbox admin-checkbox--sm cp-invoice-hst-toggle" for="cp-invoice-include-hst">
                <input type="checkbox"
                       id="cp-invoice-include-hst"
                       class="admin-checkbox__input cp-invoice-include-hst"
                       title="Uncheck to exclude HST (e.g. cash payment)."
                       @checked(!$hstExempt)>
                <span class="admin-checkbox__mark" aria-hidden="true"></span>
                <span class="admin-checkbox__text" id="cp-invoice-hst-label">{{ $isManual ? 'HST (13%)' : 'HST (from quotation share)' }}</span>
              </label>
              <span id="cp-invoice-hst">CA$0.00</span>
            </div>
            @unless ($isHourlyManual)
              <div class="cp-quotation-totals-row is-hidden" id="cp-invoice-materials-included-row">
                <span>
                  Extra materials (HST included)
                  <x-admin.info-tip label="Extra materials">Receipt amounts already include HST. They are added at face value and are not taxed again.</x-admin.info-tip>
                </span>
                <span id="cp-invoice-materials-included">CA$0.00</span>
              </div>
            @endunless
            <div class="cp-quotation-totals-row cp-quotation-totals-grand">
              <span id="cp-invoice-grand-label">Total with HST</span>
              <span id="cp-invoice-grand">CA$0.00</span>
            </div>
          </div>
        @endif
      </div>

      <div class="admin-form-group cp-section-spaced">
        <span class="admin-label-with-tip">
          <label for="cp-invoice-client-note">Note</label>
          <span class="admin-label-with-tip__end">
            <x-admin.info-tip label="Note">Optional. Shown in the invoice email to the client as "Note: your message". Not shown on the PDF.</x-admin.info-tip>
          </span>
        </span>
        <textarea id="cp-invoice-client-note"
                  name="client_note"
                  class="admin-input"
                  rows="3"
                  maxlength="2000"
                  placeholder="Optional note for the client email">{{ $clientNote }}</textarea>
        @error('client_note')
          <p class="admin-form-error">{{ $message }}</p>
        @enderror
      </div>

      <div class="cp-contract-editor-actions">
        <a href="{{ route('admin.client-projects.show', $project) }}#invoice"
           class="admin-btn admin-btn--ghost">
          Cancel
        </a>
        <button type="submit"
                class="admin-btn admin-btn--ghost"
                data-cp-invoice-intent="draft"
                data-hotkey-save>
          Save Draft
        </button>
        <button type="submit"
                class="admin-btn admin-btn--primary"
                data-cp-invoice-intent="close">
          Save &amp; Close
        </button>
      </div>
    </form>
  </div>

  {{-- Templates for dynamically-added rows. Hourly/manual includes Labour vs Materials column. --}}
  @if ($isHourlyManual)
    <template id="cp-invoice-row-template-hourly">
      <tr class="cp-quotation-row">
        <td class="col-description">
          <input type="text"
                 name="items[__INDEX__][description]"
                 class="admin-input cp-quotation-row-desc"
                 maxlength="2000"
                 placeholder="Describe this line item">
        </td>
        <td class="col-line-kind">
          <select name="items[__INDEX__][line_kind]" class="admin-input cp-invoice-line-kind" aria-label="Line type">
            <option value="labour" selected>Labour</option>
            <option value="labour_credit">Credit</option>
            <option value="materials">Materials</option>
            <option value="gas">Gas</option>
          </select>
        </td>
        <td class="col-amount">
          <input type="text"
                 inputmode="decimal"
                 autocomplete="off"
                 name="items[__INDEX__][amount]"
                 class="admin-input cp-money-input cp-quotation-row-amount"
                 placeholder="0.00" data-cp-money-entry="direct">
        </td>
        <td class="col-actions">
          <button type="button"
                  class="admin-btn admin-btn--ghost admin-btn--sm cp-quotation-remove-row"
                  aria-label="Remove row">
            <i class="fa fa-trash"></i>
          </button>
        </td>
      </tr>
    </template>
  @else
    <template id="cp-invoice-row-template">
      <tr class="cp-quotation-row" data-line-type="other">
        <td class="col-description">
          @if ($isManual)
            <input type="text"
                   name="items[__INDEX__][description]"
                   class="admin-input cp-quotation-row-desc"
                   maxlength="2000"
                   placeholder="Describe this line item">
          @else
            <textarea name="items[__INDEX__][description]"
                      class="admin-input cp-quotation-row-desc"
                      rows="2"
                      placeholder="Describe this line item"></textarea>
          @endif
          @include('admin.client_projects.invoice._expense_picker', [
            'index' => '__INDEX__',
            'lineType' => 'other',
            'linkedExpenseIds' => [],
            'expenseChoices' => $expenseChoices,
          ])
        </td>
        <td class="col-line-kind">
          <select name="items[__INDEX__][type]" class="admin-input cp-invoice-line-type" aria-label="Line type">
            <option value="material">Material</option>
            <option value="labour">Labour</option>
            <option value="other" selected>Other</option>
          </select>
        </td>
        <td class="col-amount">
          <input type="text"
                 inputmode="decimal"
                 autocomplete="off"
                 name="items[__INDEX__][amount]"
                 class="admin-input cp-money-input cp-quotation-row-amount"
                 placeholder="0.00" data-cp-money-entry="direct" data-cp-money-allow-negative>
        </td>
        <td class="col-actions">
          <button type="button"
                  class="admin-btn admin-btn--ghost admin-btn--sm cp-quotation-remove-row"
                  aria-label="Remove row">
            <i class="fa fa-trash"></i>
          </button>
        </td>
      </tr>
    </template>
  @endif

  <script>
    (function () {
      // Manual invoices use a flat 13% on the full line sum, except hourly manual:
      // labour lines are pre-tax; materials are tax-included; HST = 13% × labour only.
      // Installment-linked invoices scale quotation-share HST when the net subtotal changes.
      var HST_RATE = 0.13;
      var HOURLY_MANUAL = {{ $isHourlyManual ? 'true' : 'false' }};
      var INSTALLMENT_EDITOR = {{ (!$isManual && !$isHourlyManual) ? 'true' : 'false' }};
      var LOCKED_SUBTOTAL = {{ $isManual ? 'null' : json_encode(round((float) $lockedSubtotal, 2)) }};
      var LOCKED_HST = {{ $isManual ? 'null' : json_encode(round((float) $lockedHst, 2)) }};

      var tbody = document.querySelector('#cp-invoice-items tbody');
      var addBtn = document.getElementById('cp-invoice-add-row');
      var addLabourCreditBtn = document.getElementById('cp-invoice-add-labour-credit');
      var template = document.getElementById(HOURLY_MANUAL ? 'cp-invoice-row-template-hourly' : 'cp-invoice-row-template');
      var subtotalEl = document.getElementById('cp-invoice-subtotal');
      var lineSubtotalEl = document.getElementById('cp-invoice-line-subtotal');
      var netSubtotalEl = document.getElementById('cp-invoice-net-subtotal');
      var labourEl = document.getElementById('cp-invoice-labour-sub');
      var materialsEl = document.getElementById('cp-invoice-materials-sub');
      var hstEl = document.getElementById('cp-invoice-hst');
      var hstLabelEl = document.getElementById('cp-invoice-hst-label');
      var hstRowEl = document.querySelector('.cp-invoice-hst-row');
      var grandEl = document.getElementById('cp-invoice-grand');
      var grandLabelEl = document.getElementById('cp-invoice-grand-label');
      var materialsIncludedEl = document.getElementById('cp-invoice-materials-included');
      var materialsIncludedRow = document.getElementById('cp-invoice-materials-included-row');
      // Inline "include HST" checkbox: checked = HST applies, unchecked = exempt.
      var includeHstCb = document.getElementById('cp-invoice-include-hst');
      var hstExemptHidden = document.getElementById('cp-invoice-hst-exempt-hidden');
      var ORIGINAL_GRAND_LABEL = grandLabelEl ? grandLabelEl.textContent : '';
      var EXEMPT_GRAND_LABEL = HOURLY_MANUAL ? 'Total due (no HST)' : 'Total (no HST)';

      // Locked-total panel (installment-linked invoices only).
      var lockedHstRow = document.getElementById('cp-invoice-locked-hst-row');
      var lockedHstEl = document.getElementById('cp-invoice-locked-hst');
      var lockedTotalEl = document.getElementById('cp-invoice-locked-total');
      var lockedTotalLabelEl = document.getElementById('cp-invoice-locked-total-label');
      var LOCKED_HST_BASE = {{ $isManual ? 'null' : json_encode(round((float) $lockedHst, 2)) }};
      var LOCKED_TOTAL_BASE = {{ $isManual ? 'null' : json_encode(round((float) ($lockedTotalWithHst ?? 0), 2)) }};

      function isExempt() {
        // No checkbox = treat as not exempt (HST applies).
        return !!(includeHstCb && !includeHstCb.checked);
      }
      function syncHstExemptHidden() {
        if (hstExemptHidden) hstExemptHidden.value = isExempt() ? '1' : '0';
      }

      function syncLockedPanel() {
        if (!lockedTotalEl) return;
        var exempt = isExempt();
        if (lockedHstRow) lockedHstRow.classList.toggle('is-hidden', exempt);
        if (lockedHstEl && LOCKED_HST_BASE !== null) {
          lockedHstEl.textContent = formatMoney(exempt ? 0 : LOCKED_HST_BASE);
        }
        if (lockedTotalEl && LOCKED_TOTAL_BASE !== null) {
          var sub = LOCKED_SUBTOTAL || 0;
          lockedTotalEl.textContent = formatMoney(exempt ? sub : LOCKED_TOTAL_BASE);
        }
        if (lockedTotalLabelEl) {
          lockedTotalLabelEl.textContent = exempt ? 'Total (no HST):' : 'Total (incl. HST):';
        }
      }

      function formatMoney(n) {
        var v = (typeof n === 'number' && !isNaN(n)) ? n : 0;
        return 'CA$' + v.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
      }

      /** Half away from zero, matching PHP round() / cpMoneyMask.round. */
      function roundCad(n) {
        if (window.cpMoneyMask && typeof window.cpMoneyMask.round === 'function') {
          return window.cpMoneyMask.round(n, 2);
        }
        var sign = n < 0 ? -1 : 1;
        return sign * Math.round(Math.abs(n) * 100) / 100;
      }

      function lineKindAllowsNegative(kind) {
        return kind === 'labour' || kind === 'labour_credit';
      }

      function syncRowMoneySign(tr) {
        var input = tr && tr.querySelector ? tr.querySelector('.cp-quotation-row-amount') : null;
        if (!input) return;
        var allowNegative = HOURLY_MANUAL
          ? lineKindAllowsNegative(rowLineKind(tr))
          : (rowLineType(tr) !== 'material' && rowLineType(tr) !== 'installment');
        if (allowNegative) {
          input.setAttribute('data-cp-money-allow-negative', '');
        } else {
          input.removeAttribute('data-cp-money-allow-negative');
        }
        if (window.cpMoneyMask && typeof window.cpMoneyMask.refresh === 'function') {
          window.cpMoneyMask.refresh(input);
        } else if (window.cpMoneyMask && typeof window.cpMoneyMask.wire === 'function') {
          window.cpMoneyMask.wire(input);
        }
      }

      function parseAmount(input) {
        if (!input) return 0;
        if (window.cpMoneyMask && typeof window.cpMoneyMask.parse === 'function') {
          return window.cpMoneyMask.parse(input.value, undefined, {
            allowNegative: input.hasAttribute('data-cp-money-allow-negative')
          });
        }
        var n = parseFloat(String(input.value).replace(/,/g, ''));
        return isFinite(n) ? n : 0;
      }

      /** Discount (%) only — not calculator-masked. */
      function parsePlainDecimal(input) {
        if (!input) return 0;
        var n = parseFloat(String(input.value || '').replace(/,/g, '').trim());
        return isFinite(n) ? n : 0;
      }

      function rowLineKind(tr) {
        var hidden = tr.querySelector('input[type="hidden"][name*="[line_kind]"]');
        if (hidden) return hidden.value || 'labour';
        var sel = tr.querySelector('select.cp-invoice-line-kind');
        return sel ? sel.value : 'labour';
      }

      function rowLineType(tr) {
        var hidden = tr.querySelector('input[type="hidden"][name*="[type]"]');
        if (hidden) return hidden.value || 'other';
        var sel = tr.querySelector('select.cp-invoice-line-type');
        return sel ? sel.value : 'other';
      }

      function setAmountLocked(tr, locked) {
        var input = tr.querySelector('.cp-quotation-row-amount');
        if (!input) return;
        if (locked) {
          input.setAttribute('readonly', 'readonly');
          input.removeAttribute('data-cp-money-allow-negative');
        } else {
          input.removeAttribute('readonly');
          if (rowLineType(tr) === 'material' || rowLineType(tr) === 'installment') {
            input.removeAttribute('data-cp-money-allow-negative');
          } else {
            input.setAttribute('data-cp-money-allow-negative', '');
          }
        }
      }

      function expenseAutoDescription(tr) {
        var parts = [];
        tr.querySelectorAll('.cp-invoice-expense-check:checked').forEach(function (box) {
          var name = box.getAttribute('data-expense-desc') || 'Expense';
          var date = box.getAttribute('data-expense-date') || '';
          parts.push(date ? (name + ' ' + date) : name);
        });
        return parts.length ? ('Materials: ' + parts.join(', ')) : '';
      }

      function applyExpenseSelection(tr) {
        var picker = tr.querySelector('.cp-invoice-expense-picker');
        var amount = tr.querySelector('.cp-quotation-row-amount');
        var desc = tr.querySelector('.cp-quotation-row-desc');
        if (!picker || !amount) return;
        var checked = picker.querySelectorAll('.cp-invoice-expense-check:checked');
        if (!checked.length) {
          setAmountLocked(tr, false);
          return;
        }
        var sum = 0;
        checked.forEach(function (box) {
          sum += parseFloat(box.getAttribute('data-expense-amount') || '0') || 0;
        });
        sum = roundCad(sum);
        amount.value = sum.toFixed(2);
        setAmountLocked(tr, true);
        if (desc) {
          var auto = expenseAutoDescription(tr);
          var previous = desc.getAttribute('data-auto-desc') || '';
          if (!desc.value || desc.value === previous) {
            desc.value = auto;
          }
          desc.setAttribute('data-auto-desc', auto);
        }
      }

      function syncExpensePicker(tr) {
        var picker = tr.querySelector('.cp-invoice-expense-picker');
        if (!picker) return;
        var type = rowLineType(tr);
        var show = type === 'material';
        picker.classList.toggle('is-hidden', !show);
        tr.setAttribute('data-line-type', type);
        if (!show) {
          picker.querySelectorAll('.cp-invoice-expense-check').forEach(function (box) {
            box.checked = false;
          });
          setAmountLocked(tr, type === 'installment');
        } else {
          applyExpenseSelection(tr);
        }
      }

      function recalc() {
        var exempt = isExempt();
        // Visual cue: grey out the HST row when excluded, swap the grand
        // label so users know HST isn't part of the total.
        if (hstRowEl) hstRowEl.classList.toggle('cp-invoice-hst-row--excluded', exempt);
        if (grandLabelEl) grandLabelEl.textContent = exempt ? EXEMPT_GRAND_LABEL : ORIGINAL_GRAND_LABEL;

        if (HOURLY_MANUAL) {
          var labour = 0;
          var materials = 0;
          tbody.querySelectorAll('tr.cp-quotation-row').forEach(function (tr) {
            var amt = parseAmount(tr.querySelector('.cp-quotation-row-amount'));
            var kind = rowLineKind(tr);
            if (kind === 'materials' || kind === 'gas') {
              materials += amt;
            } else if (kind === 'labour_credit') {
              labour -= Math.abs(amt);
            } else {
              labour += amt;
            }
          });
          labour = roundCad(labour);
          materials = roundCad(materials);
          var hst = exempt ? 0 : roundCad(labour * HST_RATE);
          if (labourEl) labourEl.textContent = formatMoney(labour);
          if (materialsEl) materialsEl.textContent = formatMoney(materials);
          if (hstEl) hstEl.textContent = formatMoney(hst);
          if (grandEl) grandEl.textContent = formatMoney(roundCad(labour + hst + materials));
          return;
        }

        if (INSTALLMENT_EDITOR) {
          var installment = LOCKED_SUBTOTAL || 0;
          var taxableExtras = 0;
          var materials = 0;
          tbody.querySelectorAll('tr.cp-quotation-row').forEach(function (tr) {
            var amt = parseAmount(tr.querySelector('.cp-quotation-row-amount'));
            var type = rowLineType(tr);
            if (type === 'material') {
              materials += amt;
            } else if (type !== 'installment') {
              taxableExtras += amt;
            }
          });
          taxableExtras = roundCad(taxableExtras);
          materials = roundCad(materials);
          var preTax = roundCad(installment + taxableExtras);
          var pctInput = document.getElementById('cp-invoice-discount-pct');
          var amtInput = document.getElementById('cp-invoice-discount-amt');
          var pct = pctInput ? parsePlainDecimal(pctInput) : 0;
          var amtRaw = amtInput ? parseAmount(amtInput) : 0;
          var discount = 0;
          if (pct> 0.00001) {
            discount = roundCad(Math.min(preTax * pct / 100, preTax));
          } else if (amtRaw> 0.00001) {
            discount = roundCad(Math.min(amtRaw, preTax));
          }
          var net = roundCad(Math.max(0, preTax - discount));
          var installmentNet = preTax > 0.00001 ? roundCad(installment * (net / preTax)) : 0;
          var extrasNet = roundCad(net - installmentNet);
          var hstInst = 0;
          if (!exempt) {
            var share = (LOCKED_SUBTOTAL && LOCKED_HST !== null && LOCKED_SUBTOTAL > 0.00001)
              ? roundCad(LOCKED_HST * (installmentNet / LOCKED_SUBTOTAL))
              : roundCad(installmentNet * HST_RATE);
            hstInst = roundCad(share + roundCad(extrasNet * HST_RATE));
          }
          if (lineSubtotalEl) lineSubtotalEl.textContent = formatMoney(preTax);
          if (netSubtotalEl) netSubtotalEl.textContent = formatMoney(net);
          if (hstEl) hstEl.textContent = formatMoney(hstInst);
          if (materialsIncludedEl) materialsIncludedEl.textContent = formatMoney(materials);
          if (materialsIncludedRow) materialsIncludedRow.classList.toggle('is-hidden', Math.abs(materials) < 0.005);
          if (hstLabelEl && !exempt) {
            hstLabelEl.textContent = Math.abs(taxableExtras) > 0.005
              ? 'HST (quotation share + extras)'
              : 'HST (from quotation share)';
          }
          if (grandEl) grandEl.textContent = formatMoney(roundCad(net + hstInst + materials));
          return;
        }

        var preTaxManual = 0;
        var materialsManual = 0;
        tbody.querySelectorAll('tr.cp-quotation-row').forEach(function (tr) {
          var amt = parseAmount(tr.querySelector('.cp-quotation-row-amount'));
          if (rowLineType(tr) === 'material') materialsManual += amt;
          else preTaxManual += amt;
        });
        preTaxManual = roundCad(preTaxManual);
        materialsManual = roundCad(materialsManual);
        var hst = exempt ? 0 : roundCad(preTaxManual * HST_RATE);
        if (subtotalEl) subtotalEl.textContent = formatMoney(preTaxManual);
        if (hstEl) hstEl.textContent = formatMoney(hst);
        if (materialsIncludedEl) materialsIncludedEl.textContent = formatMoney(materialsManual);
        if (materialsIncludedRow) materialsIncludedRow.classList.toggle('is-hidden', Math.abs(materialsManual) < 0.005);
        if (grandEl) grandEl.textContent = formatMoney(roundCad(preTaxManual + hst + materialsManual));
      }

      function reindex() {
        tbody.querySelectorAll('tr.cp-quotation-row').forEach(function (tr, idx) {
          tr.querySelectorAll('[name]').forEach(function (el) {
            el.name = el.name.replace(/items\[(\d+|__INDEX__)\]/, 'items[' + idx + ']');
          });
        });
      }

      function addInvoiceRow(lineKindPreset) {
        var idx = tbody.querySelectorAll('tr.cp-quotation-row').length;
        var html = template.innerHTML.replace(/__INDEX__/g, String(idx));
        var wrapper = document.createElement('tbody');
        wrapper.innerHTML = html.trim();
        var newRow = wrapper.firstChild;
        tbody.appendChild(newRow);
        reindex();
        if (window.cpMoneyMask && typeof window.cpMoneyMask.wire === 'function') {
          window.cpMoneyMask.wire(newRow.querySelectorAll('.cp-money-input'));
        }
        var sel = newRow.querySelector('select.cp-invoice-line-kind');
        if (sel && lineKindPreset) {
          sel.value = lineKindPreset;
        }
        syncRowMoneySign(newRow);
        syncExpensePicker(newRow);
        var desc = newRow.querySelector('.cp-quotation-row-desc');
        if (desc) {
          if (lineKindPreset === 'labour_credit') {
            desc.placeholder = 'e.g. Deposit / prepaid toward estimate (30% of labour)';
          }
          desc.focus();
        }
        recalc();
      }

      addBtn.addEventListener('click', function () {
        addInvoiceRow(null);
      });
      if (addLabourCreditBtn) {
        addLabourCreditBtn.addEventListener('click', function () {
          addInvoiceRow('labour_credit');
        });
      }

      tbody.addEventListener('click', function (e) {
        var btn = e.target.closest('.cp-quotation-remove-row');
        if (!btn) return;
        var rows = tbody.querySelectorAll('tr.cp-quotation-row');
        if (rows.length <= 1) {
          var tr = btn.closest('tr');
          var d = tr.querySelector('.cp-quotation-row-desc');
          var a = tr.querySelector('.cp-quotation-row-amount');
          if (d) d.value = '';
          if (a) a.value = '';
          var kindSel = tr.querySelector('select.cp-invoice-line-kind');
          if (kindSel) kindSel.value = 'labour';
        } else {
          btn.closest('tr').remove();
        }
        reindex();
        recalc();
      });

      tbody.addEventListener('input', function (e) {
        if (e.target.classList.contains('cp-quotation-row-amount')) recalc();
      });

      tbody.addEventListener('change', function (e) {
        var tr = e.target.closest('tr');
        if (e.target.classList.contains('cp-invoice-line-kind')) {
          syncRowMoneySign(tr);
          recalc();
        }
        if (e.target.classList.contains('cp-invoice-line-type')) {
          syncExpensePicker(tr);
          recalc();
        }
        if (e.target.classList.contains('cp-invoice-expense-check')) {
          if (e.target.checked) {
            var expenseId = e.target.value;
            var already = false;
            tbody.querySelectorAll('.cp-invoice-expense-check:checked').forEach(function (box) {
              if (box !== e.target && box.value === expenseId) already = true;
            });
            if (already) e.target.checked = false;
          }
          applyExpenseSelection(tr);
          recalc();
        }
      });

      tbody.addEventListener('click', function (e) {
        var unlink = e.target.closest('.cp-invoice-unlink-expenses');
        if (!unlink) return;
        var tr = unlink.closest('tr');
        tr.querySelectorAll('.cp-invoice-expense-check').forEach(function (box) {
          box.checked = false;
        });
        var desc = tr.querySelector('.cp-quotation-row-desc');
        if (desc) desc.removeAttribute('data-auto-desc');
        setAmountLocked(tr, false);
        recalc();
      });

      var discountPctEl = document.getElementById('cp-invoice-discount-pct');
      var discountAmtEl = document.getElementById('cp-invoice-discount-amt');
      if (discountAmtEl && window.cpMoneyMask && typeof window.cpMoneyMask.wire === 'function') {
        window.cpMoneyMask.wire(discountAmtEl);
      }
      if (discountPctEl) discountPctEl.addEventListener('input', recalc);
      if (discountAmtEl) discountAmtEl.addEventListener('input', recalc);
      if (discountAmtEl) discountAmtEl.addEventListener('blur', recalc);

      if (includeHstCb) includeHstCb.addEventListener('change', function () {
        syncHstExemptHidden();
        recalc();
        syncLockedPanel();
      });

      syncHstExemptHidden();
      syncLockedPanel();

      var intentField = document.getElementById('cp-invoice-intent');
      document.querySelectorAll('[data-cp-invoice-intent]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          intentField.value = btn.getAttribute('data-cp-invoice-intent') || 'draft';
        });
      });

      tbody.querySelectorAll('tr.cp-quotation-row').forEach(function (tr) {
        syncRowMoneySign(tr);
        if (!HOURLY_MANUAL) syncExpensePicker(tr);
      });
      recalc();

      document.addEventListener('DOMContentLoaded', function () {
        if (INSTALLMENT_EDITOR) recalc();
      });
    })();
  </script>
@endsection
