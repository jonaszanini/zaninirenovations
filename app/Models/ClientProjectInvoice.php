<?php

namespace App\Models;

use App\Http\Controllers\Admin\ClientProjectFinanceController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * ClientProjectInvoice — structured invoice attached to a ClientProject.
 *
 * Mirrors ClientProjectQuotation: structured line items stored as JSON,
 * auto-numbered (INV-YYYY-NNNN), PDF generated on demand. The big
 * difference is that multiple invoices are allowed per project — one
 * per installment in the Financials payment plan, plus an arbitrary
 * number of manual (non-installment) invoices.
 *
 * When marked as paid, a separate Receipt PDF is generated and emailed
 * to the client; the linked installment (if any) is updated to the
 * invoice’s billed pre-tax subtotal and marked paid on the Financials
 * payment plan.
 */
class ClientProjectInvoice extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SENT = 'sent';
    public const STATUS_PAID = 'paid';
    public const STATUS_REFUNDED = 'refunded';

    public const HST_RATE = 0.13;

    /** Payment methods captured when the invoice is marked paid. */
    public const PAYMENT_METHOD_CASH = 'cash';
    public const PAYMENT_METHOD_CHECK = 'check';
    public const PAYMENT_METHOD_ETRANSFER = 'etransfer';
    public const PAYMENT_METHOD_CREDIT_CARD = 'credit_card';
    public const PAYMENT_METHOD_DEBIT = 'debit';
    public const PAYMENT_METHOD_OTHER = 'other';

    /** Display labels for the receipt PDF + admin UI. */
    public const PAYMENT_METHOD_LABELS = [
        self::PAYMENT_METHOD_ETRANSFER => 'E-transfer',
        self::PAYMENT_METHOD_CASH => 'Cash',
        self::PAYMENT_METHOD_CHECK => 'Cheque',
        self::PAYMENT_METHOD_CREDIT_CARD => 'Credit card',
        self::PAYMENT_METHOD_DEBIT => 'Debit',
        self::PAYMENT_METHOD_OTHER => 'Other',
    ];

    /**
     * Shown wherever a missing due date is displayed. The column stays null.
     * Dates are not invented from the send date.
     */
    public const DUE_UNSET_LABEL = 'Upon completion';

    /** Kept for older callers. Blank due dates are not filled with this offset. */
    public const DEFAULT_DUE_DAYS = 10;

    /** Invoice line maps to hourly labour — HST applies. */
    public const LINE_KIND_LABOUR = 'labour';

    /** Invoice line maps to materials; amount is stored tax-included; no extra HST. */
    public const LINE_KIND_MATERIALS = 'materials';

    /** Pre-tax labour deduction (e.g. prepaid toward estimate). Amount stored positive; subtracts from labour for HST. */
    public const LINE_KIND_LABOUR_CREDIT = 'labour_credit';

    /** Gas expense. Amount is stored tax-included; no extra HST. */
    public const LINE_KIND_GAS = 'gas';

    /** Locked payment-plan line. Amount stays the installment; HST is the quotation share. */
    public const LINE_TYPE_INSTALLMENT = 'installment';

    /** Extra material. Amount is the tax-included receipt total; no further HST. */
    public const LINE_TYPE_MATERIAL = 'material';

    /** Extra labour. Pre-tax; HST is added at 13%. */
    public const LINE_TYPE_LABOUR = 'labour';

    /** Extra line that is not labour or material. Pre-tax; HST is added at 13%. */
    public const LINE_TYPE_OTHER = 'other';

    public const LINE_TYPES = [
        self::LINE_TYPE_INSTALLMENT,
        self::LINE_TYPE_MATERIAL,
        self::LINE_TYPE_LABOUR,
        self::LINE_TYPE_OTHER,
    ];

    protected $fillable = [
        'client_project_id',
        'installment_number',
        'installment_description',
        'invoice_number',
        'items',
        'subtotal',
        'hst',
        'hst_exempt',
        'total',
        'discount_percent',
        'discount_amount',
        'discount_comment',
        'client_note',
        'status',
        'sent_at',
        'due_on',
        'reminders_paused_at',
        'paid_at',
        'paid_amount',
        'payment_method',
        'payment_reference',
        'refunded_at',
        'refund_amount',
        'refund_method',
        'refund_note',
        'invoice_pdf_path',
        'receipt_pdf_path',
        'refund_pdf_path',
        'version',
        'included_project_quotation_ids',
        'included_quotations_snapshot',
    ];

    protected $casts = [
        'installment_number' => 'integer',
        'items' => 'array',
        'subtotal' => 'decimal:2',
        'hst' => 'decimal:2',
        'hst_exempt' => 'boolean',
        'total' => 'decimal:2',
        'discount_percent' => 'decimal:4',
        'discount_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'sent_at' => 'datetime',
        'due_on' => 'date',
        'reminders_paused_at' => 'datetime',
        'paid_at' => 'datetime',
        'refunded_at' => 'datetime',
        'version' => 'integer',
        'included_project_quotation_ids' => 'array',
        'included_quotations_snapshot' => 'array',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(ClientProject::class, 'client_project_id');
    }

    /**
     * Sent/unpaid invoices on cancelled or rejected projects are not
     * collectible — exclude them from overdue lists, receivables, and
     * reminder jobs. Completed projects stay included.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCollectible(Builder $query): Builder
    {
        return $query->whereHas('project', function (Builder $projectQuery) {
            $projectQuery->whereNotIn('status', ClientProject::statusesExcludedFromReceivables());
        });
    }

    /** In-memory counterpart to {@see scopeCollectible()}. */
    public function isCollectible(): bool
    {
        $project = $this->relationLoaded('project') ? $this->project : $this->project()->first();

        return $project !== null && ! $project->excludesInvoicesFromReceivables();
    }

    /**
     * Time entries snapshotted onto this invoice. Only populated for
     * "hourly" invoices (hourly-billed projects where the admin clicks
     * "Create invoice from hours"). Empty for installment / manual
     * invoices.
     */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(ClientProjectTimeEntry::class, 'client_project_invoice_id')
            ->orderBy('occurred_on');
    }

    /**
     * Expense rows pulled onto an hourly invoice as materials lines (snapshot).
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(ClientProjectExpense::class, 'client_project_invoice_id');
    }

    /**
     * True if this invoice was built from time entries (regardless of
     * whether the user has since edited the line items).
     */
    public function isFromTimeEntries(): bool
    {
        // relationLoaded first to avoid an extra query when the caller
        // has eager-loaded the relation (most view paths do).
        if ($this->relationLoaded('timeEntries')) {
            return $this->timeEntries->isNotEmpty();
        }

        return $this->timeEntries()->exists();
    }

    /**
     * Defensive cleanup when an invoice row is deleted directly. The
     * parent ClientProject's deleting hook sweeps the whole
     * storage/app/invoices (and /receipts) folder for this project, so
     * this is only needed to avoid orphaning the currently-stored PDFs
     * when a single invoice is deleted on its own.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $invoice): void {
            if (filled($invoice->invoice_pdf_path)) {
                Storage::disk('local')->delete($invoice->invoice_pdf_path);
            }
            if (filled($invoice->receipt_pdf_path)) {
                Storage::disk('local')->delete($invoice->receipt_pdf_path);
            }
            if (filled($invoice->refund_pdf_path)) {
                Storage::disk('local')->delete($invoice->refund_pdf_path);
            }
        });
    }

    // --- Status helpers ---------------------------------------------------

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isSent(): bool
    {
        return $this->status === self::STATUS_SENT;
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isRefunded(): bool
    {
        return $this->status === self::STATUS_REFUNDED;
    }

    /** Paid or fully refunded — line items and send actions stay locked. */
    public function isSettled(): bool
    {
        return $this->isPaid() || $this->isRefunded();
    }

    /** Cash the client paid. Falls back to the invoice total for older rows. */
    public function paidCash(): float
    {
        $paid = round((float) ($this->paid_amount ?? 0), 2);
        if ($paid <= 0) {
            $paid = round((float) $this->total, 2);
        }

        return $paid;
    }

    public function refundCash(): float
    {
        return round(max(0, (float) ($this->refund_amount ?? 0)), 2);
    }

    public function hasRefund(): bool
    {
        return $this->refundCash() > 0.009;
    }

    /** Cash still returnable on this invoice. */
    public function refundableBalance(): float
    {
        return round(max(0, $this->paidCash() - $this->refundCash()), 2);
    }

    /**
     * Pre-tax portion of the refund. Used so project profit drops by the
     * same kind of amount installments store (subtotal, not the HST total).
     */
    public function preTaxShareOfRefund(): float
    {
        $refund = $this->refundCash();
        if ($refund <= 0) {
            return 0.0;
        }

        $total = round((float) $this->total, 2);
        $subtotal = round((float) $this->subtotal, 2);

        if ($this->isHstExempt() || $total < 0.01 || abs($total - $subtotal) < 0.01) {
            return round(min($refund, $subtotal > 0 ? $subtotal : $refund), 2);
        }

        return round(min($subtotal, $refund * ($subtotal / $total)), 2);
    }

    /** Cash still counted as collected on a paid invoice (paid minus refunded). */
    public static function netCollectedCashSql(): string
    {
        return 'GREATEST(0, COALESCE(paid_amount, 0) - COALESCE(refund_amount, 0))';
    }

    public function refundMethodLabel(): ?string
    {
        if (! $this->refund_method) {
            return null;
        }

        return self::PAYMENT_METHOD_LABELS[$this->refund_method]
            ?? ucfirst((string) $this->refund_method);
    }

    /** Has the invoice been emailed to the client at least once? */
    public function wasEverSent(): bool
    {
        return $this->sent_at !== null;
    }

    /**
     * True once the invoice has been issued.
     *
     * Status "sent" counts even when no email went out (a manual mark-as-sent).
     * A sent_at timestamp also counts, including a draft whose email was recorded
     * without the status column moving.
     */
    public function hasBeenIssued(): bool
    {
        if (in_array($this->status, [self::STATUS_SENT, self::STATUS_PAID, self::STATUS_REFUNDED], true)) {
            return true;
        }

        return $this->sent_at !== null;
    }

    /** True when the daily past-due reminder job should skip this invoice. */
    public function dailyRemindersPaused(): bool
    {
        return $this->reminders_paused_at !== null;
    }

    /** Not tied to any Financials installment — user-supplied amount. */
    public function isManual(): bool
    {
        return $this->installment_number === null;
    }

    /**
     * True when the admin has flagged this invoice as HST-exempt (typically
     * for cash payments). Side effects: HST is forced to $0 and the total
     * collapses to the subtotal at save time, the PDF / receipt hide the
     * HST row, and the editor swaps the breakdown to a "no HST" line.
     */
    public function isHstExempt(): bool
    {
        return (bool) $this->hst_exempt;
    }

    /**
     * Friendly label for the payment method ("Cash", "E-transfer", …).
     * Returns null if the invoice was paid before this field existed or
     * the method wasn't captured at mark-paid time.
     */
    public function paymentMethodLabel(): ?string
    {
        if (!$this->payment_method) {
            return null;
        }

        return self::PAYMENT_METHOD_LABELS[$this->payment_method]
            ?? ucfirst((string) $this->payment_method);
    }

    /**
     * Method and optional reference for admin rows and receipts.
     * Blank when neither was recorded (older paid invoices).
     */
    public function paymentDetailsLabel(): ?string
    {
        $parts = [];
        if ($label = $this->paymentMethodLabel()) {
            $parts[] = $label;
        }
        $reference = trim((string) $this->payment_reference);
        if ($reference !== '') {
            $parts[] = 'Ref '.$reference;
        }

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * Installment row this invoice was created for, by 1-based position
     * in the payment plan (not a foreign key).
     */
    public function linkedInstallment(): ?ClientProjectInstallment
    {
        $number = (int) $this->installment_number;
        if ($number < 1) {
            return null;
        }

        $project = $this->relationLoaded('project') ? $this->project : $this->project()->first();
        if (! $project) {
            return null;
        }

        $rows = $project->relationLoaded('installments')
            ? $project->installments
                ->sortBy(fn (ClientProjectInstallment $row) => sprintf('%010d-%010d', (int) $row->sort_order, (int) $row->id))
                ->values()
            : $project->installments()->orderBy('sort_order')->orderBy('id')->get()->values();

        $match = $rows->get($number - 1);

        return $match instanceof ClientProjectInstallment ? $match : null;
    }

    public function linkedInstallmentIsPaid(): bool
    {
        return (bool) $this->linkedInstallment()?->is_paid;
    }

    /**
     * True when daily reminders may be paused. Accepts any invoice that
     * has been issued, not only status exactly "sent": emailed (sent_at),
     * sent, paid, refunded, overdue, or an installment already marked paid.
     */
    public function hasBeenSentForReminders(): bool
    {
        $status = strtolower(trim((string) $this->status));
        if (in_array($status, [self::STATUS_SENT, self::STATUS_PAID, self::STATUS_REFUNDED], true)) {
            return true;
        }

        if ($this->wasEverSent()) {
            return true;
        }

        if ($this->linkedInstallmentIsPaid()) {
            return true;
        }

        if ($this->due_on !== null) {
            $due = $this->due_on instanceof \Carbon\CarbonInterface
                ? $this->due_on->copy()->startOfDay()
                : \Carbon\Carbon::parse($this->due_on)->startOfDay();
            if ($due->lt(\Carbon\Carbon::today('America/Toronto'))) {
                return true;
            }
        }

        return false;
    }

    // --- Item helpers -----------------------------------------------------

    /** Sanitised line items: drops blank rows; preserves `line_kind`, `type`, and expense links. */
    public function cleanItems(): array
    {
        $items = is_array($this->items) ? $this->items : [];

        $clean = [];
        $index = 0;
        foreach ($items as $row) {
            if (! is_array($row)) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            $amount = (float) ($row['amount'] ?? 0);
            if ($description === '' && $amount == 0.0) {
                continue;
            }

            $lineKind = strtolower((string) ($row['line_kind'] ?? self::LINE_KIND_LABOUR));
            if ($lineKind === self::LINE_KIND_LABOUR_CREDIT) {
                $lineKind = self::LINE_KIND_LABOUR_CREDIT;
            } elseif ($lineKind === self::LINE_KIND_MATERIALS) {
                $lineKind = self::LINE_KIND_MATERIALS;
            } elseif ($lineKind === self::LINE_KIND_GAS) {
                $lineKind = self::LINE_KIND_GAS;
            } else {
                $lineKind = self::LINE_KIND_LABOUR;
            }

            $type = $this->resolvedLineType($row, $index);
            if ($type === self::LINE_TYPE_MATERIAL) {
                $lineKind = self::LINE_KIND_MATERIALS;
            }

            $out = [
                'description' => $description,
                'amount' => round($amount, 2),
                'line_kind' => $lineKind,
                'type' => $type,
            ];
            if ($lineKind === self::LINE_KIND_MATERIALS && ! empty($row['expense_id'])) {
                $out['expense_id'] = (int) $row['expense_id'];
            }
            $expenseIds = self::expenseIdsFromRow($row);
            if ($type === self::LINE_TYPE_MATERIAL && $expenseIds !== []) {
                $out['expense_ids'] = $expenseIds;
            }
            $clean[] = $out;
            $index++;
        }

        return $clean;
    }

    /**
     * Stored type, or a backwards-compatible default.
     * The first line of an installment invoice is the auto payment-plan line.
     * Every other untyped line is Other.
     */
    public function resolvedLineType(array $row, int $index): string
    {
        $type = strtolower(trim((string) ($row['type'] ?? '')));
        if (in_array($type, self::LINE_TYPES, true)) {
            return $type;
        }

        if (! $this->isManual() && $index === 0) {
            return self::LINE_TYPE_INSTALLMENT;
        }

        return self::LINE_TYPE_OTHER;
    }

    public function lineTypeIsExplicit(array $row): bool
    {
        $type = strtolower(trim((string) ($row['type'] ?? '')));

        return in_array($type, self::LINE_TYPES, true);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<int>
     */
    public static function expenseIdsFromRow(array $row): array
    {
        $raw = $row['expense_ids'] ?? [];
        if (! is_array($raw)) {
            $raw = $raw === null || $raw === '' ? [] : [$raw];
        }
        $ids = [];
        foreach ($raw as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** Tax-included material extras. Untyped legacy lines are not materials. */
    public function materialIncludedTotal(): float
    {
        $sum = 0.0;
        foreach ($this->cleanItems() as $row) {
            if (($row['type'] ?? '') === self::LINE_TYPE_MATERIAL) {
                $sum += (float) ($row['amount'] ?? 0);
            }
        }

        return round($sum, 2);
    }

    /**
     * Pre-tax amount a special-terms reduction applies to.
     * Material lines are tax-included receipts and stay at face value.
     */
    public function discountablePreTaxGross(): float
    {
        $sum = 0.0;
        foreach ($this->cleanItems() as $row) {
            if (($row['type'] ?? '') === self::LINE_TYPE_MATERIAL) {
                continue;
            }
            $sum += (float) ($row['amount'] ?? 0);
        }

        return round($sum, 2);
    }

    /**
     * Installment pre-tax that should be written back to the payment plan.
     * Legacy items with no stored type keep today's behaviour (the billed subtotal).
     * Typed extras are left off the scheduled installment amount.
     */
    public function billedInstallmentPreTax(): float
    {
        $raw = is_array($this->items) ? $this->items : [];
        $explicit = false;
        foreach ($raw as $row) {
            if (is_array($row) && $this->lineTypeIsExplicit($row)) {
                $explicit = true;
                break;
            }
        }
        if (! $explicit) {
            return round(max(0.0, (float) $this->subtotal), 2);
        }

        $installment = 0.0;
        $taxableExtras = 0.0;
        foreach ($this->cleanItems() as $row) {
            $amount = (float) ($row['amount'] ?? 0);
            $type = $row['type'] ?? self::LINE_TYPE_OTHER;
            if ($type === self::LINE_TYPE_INSTALLMENT) {
                $installment += $amount;
            } elseif ($type === self::LINE_TYPE_MATERIAL) {
                continue;
            } else {
                $taxableExtras += $amount;
            }
        }
        $gross = round($installment + $taxableExtras, 2);
        if ($gross <= 0.00001) {
            return 0.0;
        }
        $net = round(max(0.0, $gross - $this->effectiveDiscountAmount()), 2);

        return round(max(0.0, $installment * ($net / $gross)), 2);
    }

    /**
     * Expense ids linked from material lines (installment extras or hourly snapshots).
     *
     * @return list<int>
     */
    public function linkedMaterialExpenseIds(): array
    {
        $ids = [];
        foreach ($this->cleanItems() as $row) {
            $type = $row['type'] ?? '';
            $kind = $row['line_kind'] ?? '';
            $isMaterial = $type === self::LINE_TYPE_MATERIAL || $kind === self::LINE_KIND_MATERIALS;
            if (! $isMaterial) {
                continue;
            }
            foreach ($row['expense_ids'] ?? [] as $id) {
                $ids[] = (int) $id;
            }
            if (! empty($row['expense_id'])) {
                $ids[] = (int) $row['expense_id'];
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /** True when a saved line is an explicit extra (material, labour, or other). */
    public function showsClientExtraBreakdown(): bool
    {
        $raw = is_array($this->items) ? $this->items : [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $type = strtolower(trim((string) ($row['type'] ?? '')));
            if (in_array($type, [self::LINE_TYPE_MATERIAL, self::LINE_TYPE_LABOUR, self::LINE_TYPE_OTHER], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Client PDF lines. A group heading is added only for an explicitly stored
     * material or labour type, so older invoices stay a plain description list.
     *
     * @return list<array{heading: ?string, description: string, amount: float, hst_included: bool}>
     */
    public function clientPdfLines(): array
    {
        $items = is_array($this->items) ? $this->items : [];
        $lines = [];
        $index = 0;
        foreach ($items as $row) {
            if (! is_array($row)) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            $amount = (float) ($row['amount'] ?? 0);
            if ($description === '' && $amount == 0.0) {
                continue;
            }
            $explicit = $this->lineTypeIsExplicit($row);
            $type = $this->resolvedLineType($row, $index);
            $index++;
            $heading = null;
            $hstIncluded = false;
            if ($explicit && $type === self::LINE_TYPE_MATERIAL) {
                $heading = 'Extra materials';
                $hstIncluded = true;
            } elseif ($explicit && $type === self::LINE_TYPE_LABOUR) {
                $heading = 'Extra labour';
            }
            $lines[] = [
                'heading' => $heading,
                'description' => $description,
                'amount' => round($amount, 2),
                'hst_included' => $hstIncluded,
            ];
        }

        return $lines;
    }

    public function hasContent(): bool
    {
        return count($this->cleanItems()) > 0;
    }

    /** Pre-HST labour subtotal from line items (hourly split). */
    public function hourlyLabourTotalFromItems(): float
    {
        $sum = 0.0;
        foreach ($this->cleanItems() as $row) {
            $kind = $row['line_kind'] ?? self::LINE_KIND_LABOUR;
            if ($kind === self::LINE_KIND_MATERIALS || $kind === self::LINE_KIND_GAS) {
                continue;
            }
            $amt = (float) ($row['amount'] ?? 0);
            if ($kind === self::LINE_KIND_LABOUR_CREDIT) {
                $sum -= abs($amt);
            } else {
                $sum += $amt;
            }
        }

        return round($sum, 2);
    }

    /** Materials bucket: amounts are tax-included (hourly). */
    public function hourlyMaterialsTotalFromItems(): float
    {
        $sum = 0.0;
        foreach ($this->cleanItems() as $row) {
            $kind = $row['line_kind'] ?? self::LINE_KIND_LABOUR;
            if ($kind === self::LINE_KIND_MATERIALS || $kind === self::LINE_KIND_GAS) {
                $sum += (float) ($row['amount'] ?? 0);
            }
        }

        return round($sum, 2);
    }

    /**
     * @deprecated Use persisted subtotal/hst/total; kept for simple non-hourly checks.
     */
    public function computedSubtotal(): float
    {
        return round(array_sum(array_column($this->cleanItems(), 'amount')), 2);
    }

    /** Sum of line-item amounts (pre-discount). */
    public function grossLineSubtotal(): float
    {
        return $this->computedSubtotal();
    }

    /**
     * Pre-tax discount for installment-linked invoices (percentage or fixed amount).
     */
    public function effectiveDiscountAmount(): float
    {
        if ($this->isManual() || $this->installment_number === null) {
            return 0.0;
        }

        $gross = $this->discountablePreTaxGross();
        $pct = (float) ($this->discount_percent ?? 0);

        if ($pct > 0.00001) {
            return round(min($gross * $pct / 100, $gross), 2);
        }

        $amt = (float) ($this->discount_amount ?? 0);

        return round(min($amt, $gross), 2);
    }

    /**
     * Optional client-facing note shown in the invoice email ("Note: …").
     */
    public function clientNoteText(): ?string
    {
        $note = trim(str_replace(["\r\n", "\r"], "\n", (string) ($this->client_note ?? '')));

        return $note !== '' ? $note : null;
    }

    /**
     * Trimmed discount note for installment invoices, or null when blank.
     */
    public function discountNoteText(): ?string
    {
        $c = trim((string) ($this->discount_comment ?? ''));

        return $c !== '' ? $c : null;
    }

    /**
     * Client PDF label for the pre-tax reduction. Keeps "Special terms" so
     * client documents never say Discount, and appends any saved discount note.
     */
    public function discountPdfLabel(): string
    {
        $c = $this->discountNoteText();
        if ($c === null) {
            return 'Special terms';
        }
        if (stripos($c, 'special terms') === 0) {
            return $c;
        }

        return 'Special terms ('.$c.')';
    }

    /**
     * Label for the HST row on invoice / receipt PDFs.
     * Manual invoices use flat 13% on the subtotal; installment invoices use
     * the accepted quotation’s tax mix (scaled), which is not always 13% × the
     * amount shown — so we avoid implying "13% of subtotal" on those PDFs.
     */
    public function hstPdfRowLabel(): string
    {
        if ($this->isManual()) {
            return 'HST (13%)';
        }

        if ($this->hasExplicitTaxableExtras()) {
            return 'HST';
        }

        return 'HST (from accepted quotation)';
    }

    /** Labour or other extras stored with an explicit type. Their HST is 13%, separate from materials. */
    public function hasExplicitTaxableExtras(): bool
    {
        $raw = is_array($this->items) ? $this->items : [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $type = strtolower(trim((string) ($row['type'] ?? '')));
            if (in_array($type, [self::LINE_TYPE_LABOUR, self::LINE_TYPE_OTHER], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @deprecated Applies 13% to full line sum — wrong for hourly materials split.
     */
    public function computedHst(): float
    {
        return round($this->computedSubtotal() * self::HST_RATE, 2);
    }

    public function computedTotal(): float
    {
        return round($this->computedSubtotal() + $this->computedHst(), 2);
    }

    /**
     * Friendly title used in UI + PDF, e.g.
     *   "1st Installment, On signing (holds the schedule)"
     *   "Manual invoice"
     */
    public function installmentTitle(): string
    {
        if ($this->isManual()) {
            return $this->installment_description ?: 'Manual invoice';
        }

        $ordinals = [1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th'];
        $ord = $ordinals[$this->installment_number] ?? ($this->installment_number.'th');
        $desc = $this->installment_description ?: '';

        return $desc
            ? "{$ord} Installment, {$desc}"
            : "{$ord} Installment";
    }

    /**
     * Calendar label for due_on. Null stays "Upon completion" (never 1970
     * and never a date counted forward from send).
     */
    public function dueOnLabel(bool $long = false): string
    {
        if (! $this->due_on) {
            return self::DUE_UNSET_LABEL;
        }

        return $long
            ? \App\Support\EasternStandardTimeDisplay::formatCalendarLongDate($this->due_on)
            : ClientProject::formatDate($this->due_on);
    }

    /** Status badge copy for the UI ("No invoice" / "Draft" / "Sent" / "Paid"). */
    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_SENT => 'Sent',
            self::STATUS_PAID => 'Paid',
            self::STATUS_REFUNDED => 'Refunded',
            default => 'No Invoice',
        };
    }

    /** Status badge color hex. */
    public static function statusColor(?string $status): string
    {
        return match ($status) {
            self::STATUS_DRAFT => '#f59e0b',    // amber
            self::STATUS_SENT => '#3b82f6',     // blue
            self::STATUS_PAID => '#22c55e',     // green
            self::STATUS_REFUNDED => '#dc2626', // red
            default => '#9ca3af',               // slate
        };
    }

    // --- Numbering --------------------------------------------------------

    /**
     * Generate a unique invoice number like "INV-2026-0001". Sequential
     * per year, independent of any other document type. First number of
     * a brand-new year starts at a small random offset so the very first
     * client doesn't see "#0001".
     */
    public static function generateNumber(): string
    {
        $year = (int) date('Y');

        $latest = self::query()
            ->where('invoice_number', 'like', "INV-{$year}-%")
            ->orderByDesc('invoice_number')
            ->first();

        if ($latest) {
            $parts = explode('-', $latest->invoice_number);
            $next = (int) end($parts) + 1;
        } else {
            $next = random_int(100, 400);
        }

        return sprintf('INV-%d-%04d', $year, $next);
    }

    /**
     * Canonical description for the N-th installment of a given payment
     * plan. Proxies to the Financials controller so there is a single
     * source of truth — changing plan wording only happens in one place.
     */
    public static function installmentDescriptionFor(int $plan, int $installmentNumber): string
    {
        // installment_number is 1-based in the UI, but the controller
        // helper expects a 0-based sort_order index.
        return ClientProjectFinanceController::installmentLabel($plan, $installmentNumber - 1);
    }
}
