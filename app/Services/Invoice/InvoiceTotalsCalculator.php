<?php

namespace App\Services\Invoice;

use App\Models\ClientProject;
use App\Models\ClientProjectExpense;
use App\Models\ClientProjectInstallment;
use App\Models\ClientProjectInvoice;
use App\Support\CadMoney;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Pure invoice math: locked (installment-derived) subtotal/HST/total,
 * discount resolution, and line-item normalisation. Extracted from
 * ClientProjectInvoiceController — no persistence or I/O beyond a couple
 * of read/write queries needed to keep expense↔invoice links in sync.
 */
class InvoiceTotalsCalculator
{
    /**
     * The pre-HST amount the invoice's line items must sum to. For
     * installment-linked invoices this is the installment's pre-tax
     * amount (already persisted on the installment row as `amount`).
     * For manual invoices there is no lock — return whatever the user
     * passed (or the invoice's own subtotal as a fallback).
     */
    public function lockedSubtotal(ClientProject $project, ClientProjectInvoice $invoice, $manualOverride = null): float
    {
        if ($invoice->isManual()) {
            if ($manualOverride !== null && is_numeric($manualOverride)) {
                return round((float) $manualOverride, 2);
            }

            return round((float) $invoice->subtotal, 2);
        }

        $installment = $project->installments()
            ->orderBy('sort_order')
            ->get()
            ->values()
            ->get($invoice->installment_number - 1);

        return round((float) ($installment->amount ?? 0), 2);
    }

    /**
     * HST that the invoice should bill, given a subtotal.
     *
     * Installment-linked invoices: HST is sliced proportionally from the
     * quotation's actual HST (some quotation lines may have been HST-exempt,
     * so 13% × subtotal would over-charge). The split is anchored on the
     * locked installment subtotal. When the billed subtotal differs (discount),
     * HST scales by the same ratio so the quotation's tax mix is preserved.
     *
     * Manual / hourly invoices: standard 13% on the supplied subtotal.
     */
    public function computeInvoiceHst(ClientProject $project, ClientProjectInvoice $invoice, float $subtotal): float
    {
        // Cash-paid invoices: no HST charged regardless of installment vs manual.
        if ($invoice->isHstExempt()) {
            return 0.0;
        }

        if ($invoice->isManual()) {
            return round($subtotal * ClientProjectInvoice::HST_RATE, 2);
        }

        $installment = $project->installments()
            ->orderBy('sort_order')
            ->get()
            ->values()
            ->get($invoice->installment_number - 1);

        if (!$installment) {
            return round($subtotal * ClientProjectInvoice::HST_RATE, 2);
        }

        $lockedBase = round((float) ($installment->amount ?? 0), 2);
        $lockedHst = round((float) $installment->effectiveHst(), 2);

        if ($lockedBase <= 0.00001) {
            return round($subtotal * ClientProjectInvoice::HST_RATE, 2);
        }

        return round($lockedHst * ($subtotal / $lockedBase), 2);
    }

    /**
     * The HST amount the invoice will bill (matches whatever
     * computeInvoiceHst() resolves to at the locked subtotal). Used by
     * the editor to show the locked HST breakdown alongside the locked
     * subtotal/total without having to re-derive it on the front end.
     */
    public function lockedHst(ClientProject $project, ClientProjectInvoice $invoice): float
    {
        if ($invoice->isHstExempt()) {
            return 0.0;
        }

        if ($invoice->isManual()) {
            $sub = $this->lockedSubtotal($project, $invoice);

            return round($sub * ClientProjectInvoice::HST_RATE, 2);
        }

        return $this->computeInvoiceHst($project, $invoice, $this->lockedSubtotal($project, $invoice));
    }

    public function lockedTotalWithHst(ClientProject $project, ClientProjectInvoice $invoice): float
    {
        return round($this->lockedSubtotal($project, $invoice) + $this->lockedHst($project, $invoice), 2);
    }

    /**
     * Resolve installment invoice discount: percentage takes precedence over a fixed amount.
     *
     * @return array{0: float|null, 1: float|null, 2: float} Stored percent, stored amount column, dollars discounted.
     */
    public function resolveInstallmentDiscountFromRequest(Request $request, float $grossLineSubtotal): array
    {
        $rawPct = $request->input('discount_percent');
        $rawAmt = $request->input('discount_amount');
        $pct = is_numeric($rawPct) ? (float) $rawPct : 0.0;
        $amt = $this->parseHybridDiscountCadInput($rawAmt, $grossLineSubtotal);

        if ($pct > 0.00001) {
            $d = round(min($grossLineSubtotal * $pct / 100, $grossLineSubtotal), 2);

            return [round($pct, 4), null, $d];
        }

        if ($amt > 0.00001) {
            $d = round(min($amt, $grossLineSubtotal), 2);

            return [null, $d, $d];
        }

        return [null, null, 0.0];
    }

    /**
     * Discount CAD is typed as dollars (4.75 stays 4.75). Never treat
     * digit-only strings as minor units / 100.
     */
    public function parseHybridDiscountCadInput(mixed $raw, float $grossLineSubtotal): float
    {
        $parsed = CadMoney::parse($raw);
        if ($parsed === null || $parsed <= 0) {
            return 0.0;
        }

        return round(min($parsed, $grossLineSubtotal), 2);
    }

    public function normaliseItems(array $rows): array
    {
        $clean = [];
        foreach ($rows as $row) {
            $description = trim((string) ($row['description'] ?? ''));
            $amount = (float) ($row['amount'] ?? 0);
            if ($description === '' && $amount == 0.0) {
                continue;
            }
            $clean[] = [
                'description' => $description,
                'amount' => round($amount, 2),
            ];
        }

        return $clean;
    }

    /** @return array{0: float, 1: float} Labour (pre-HST) and materials (tax-included) totals. */
    public function partitionHourlyLineAmounts(array $items): array
    {
        $labour = 0.0;
        $materials = 0.0;
        foreach ($items as $row) {
            $amt = round((float) ($row['amount'] ?? 0), 2);
            $kind = $row['line_kind'] ?? ClientProjectInvoice::LINE_KIND_LABOUR;
            if ($kind === ClientProjectInvoice::LINE_KIND_MATERIALS || $kind === ClientProjectInvoice::LINE_KIND_GAS) {
                $materials += $amt;
            } elseif ($kind === ClientProjectInvoice::LINE_KIND_LABOUR_CREDIT) {
                $labour -= abs($amt);
            } else {
                $labour += $amt;
            }
        }

        return [round($labour, 2), round($materials, 2)];
    }

    /**
     * Normalise hourly invoice rows + validate materials lines that reference
     * a project expense snapshot.
     *
     * @return array<int, array{description: string, amount: float, line_kind: string, expense_id?: int}>
     */
    public function normaliseHourlyInvoiceItems(ClientProject $project, array $rows): array
    {
        $clean = [];
        foreach ($rows as $row) {
            $description = trim((string) ($row['description'] ?? ''));
            $amount = (float) ($row['amount'] ?? 0);
            $kind = strtolower(trim((string) ($row['line_kind'] ?? ClientProjectInvoice::LINE_KIND_LABOUR)));
            if ($kind === ClientProjectInvoice::LINE_KIND_MATERIALS || $kind === ClientProjectInvoice::LINE_KIND_GAS) {
                // keep
            } elseif ($kind === ClientProjectInvoice::LINE_KIND_LABOUR_CREDIT) {
                $kind = ClientProjectInvoice::LINE_KIND_LABOUR_CREDIT;
            } else {
                $kind = ClientProjectInvoice::LINE_KIND_LABOUR;
            }
            if ($description === '' && $amount == 0.0) {
                continue;
            }

            if ($kind === ClientProjectInvoice::LINE_KIND_LABOUR_CREDIT) {
                $amount = abs($amount);
                if ($amount < 0.0001) {
                    continue;
                }
            }
            if (($kind === ClientProjectInvoice::LINE_KIND_MATERIALS || $kind === ClientProjectInvoice::LINE_KIND_GAS) && $amount < 0) {
                throw ValidationException::withMessages([
                    'items' => 'Materials and gas amounts cannot be negative.',
                ]);
            }

            $out = [
                'description' => $description,
                'amount' => round($amount, 2),
                'line_kind' => $kind,
            ];

            $eid = isset($row['expense_id']) ? (int) $row['expense_id'] : null;
            if ($eid && $kind === ClientProjectInvoice::LINE_KIND_MATERIALS) {
                $owns = ClientProjectExpense::query()
                    ->where('client_project_id', $project->id)
                    ->where('id', $eid)
                    ->exists();
                if ($owns) {
                    $out['expense_id'] = $eid;
                }
            }

            $clean[] = $out;
        }

        return $clean;
    }

    /**
     * Keep client_project_expenses.client_project_invoice_id aligned with
     * materials lines that reference an expense snapshot.
     */
    public function syncHourlyExpenseLinks(ClientProject $project, ClientProjectInvoice $invoice, array $items): void
    {
        $wanted = [];
        foreach ($items as $row) {
            if (($row['line_kind'] ?? '') === ClientProjectInvoice::LINE_KIND_MATERIALS && ! empty($row['expense_id'])) {
                $wanted[] = (int) $row['expense_id'];
            }
        }
        $wanted = array_values(array_unique($wanted));

        $clear = ClientProjectExpense::query()
            ->where('client_project_id', $project->id)
            ->where('client_project_invoice_id', $invoice->id);

        if (count($wanted) > 0) {
            $clear->whereNotIn('id', $wanted);
        }

        $clear->update(['client_project_invoice_id' => null]);

        foreach ($wanted as $id) {
            ClientProjectExpense::query()
                ->where('client_project_id', $project->id)
                ->where('id', $id)
                ->update(['client_project_invoice_id' => $invoice->id]);
        }
    }

    /**
     * Whole-number percent of the agreed pre-tax total.
     * Uses the payment-plan percentage when it is set. A fixed amount with no
     * percent is derived from amount ÷ agreed total, or omitted when that
     * total cannot be derived.
     */
    public function installmentPercentWhole(?ClientProjectInstallment $installment, ClientProject $project): ?int
    {
        if (! $installment) {
            return null;
        }

        $stored = (float) $installment->percentage;
        if ($stored > 0.0001) {
            return (int) round($stored);
        }

        $agreed = (float) ($project->total_amount ?? 0);
        if ($agreed < 0.01) {
            $agreed = (float) ($project->quotationSubtotalForFinancials() ?? 0);
        }
        $amount = (float) $installment->amount;
        if ($agreed < 0.01 || $amount <= 0) {
            return null;
        }

        $derived = (int) round(($amount / $agreed) * 100);

        return $derived > 0 ? $derived : null;
    }

    /** Line description such as "30%, Day before work begins". */
    public function installmentLineDescription(ClientProject $project, ClientProjectInvoice $invoice, ?string $label = null): string
    {
        $installment = $invoice->linkedInstallment();
        $text = trim((string) ($label ?? $invoice->installment_description ?? $installment?->label ?? ''));
        if ($text === '') {
            $text = 'Installment '.(int) $invoice->installment_number;
        }
        if (preg_match('/^\d+\s*%/', $text)) {
            return $text;
        }
        $pct = $this->installmentPercentWhole($installment, $project);

        return $pct === null ? $text : $pct.'%, '.$text;
    }

    /**
     * Normalise installment or manual (non-hourly) rows, including type and
     * material expense links. The installment line amount is replaced with
     * the locked payment-plan amount.
     *
     * @return list<array<string, mixed>>
     */
    public function normaliseTypedInvoiceItems(
        ClientProject $project,
        ClientProjectInvoice $invoice,
        array $rows
    ): array {
        $clean = [];
        $seenExpenses = [];
        $hasInstallment = false;
        $index = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            $amount = round((float) ($row['amount'] ?? 0), 2);
            $type = $invoice->resolvedLineType($row, $index);
            if (! $invoice->isManual() && $type === ClientProjectInvoice::LINE_TYPE_INSTALLMENT) {
                if ($hasInstallment) {
                    $type = ClientProjectInvoice::LINE_TYPE_OTHER;
                } else {
                    $hasInstallment = true;
                }
            }
            if ($invoice->isManual() && $type === ClientProjectInvoice::LINE_TYPE_INSTALLMENT) {
                $type = ClientProjectInvoice::LINE_TYPE_OTHER;
            }
            $index++;

            if ($type === ClientProjectInvoice::LINE_TYPE_MATERIAL && $amount < 0) {
                throw ValidationException::withMessages([
                    'items' => 'Material amounts cannot be negative.',
                ]);
            }
            if ($description === '' && $amount == 0.0 && $type !== ClientProjectInvoice::LINE_TYPE_INSTALLMENT) {
                continue;
            }

            if ($type === ClientProjectInvoice::LINE_TYPE_INSTALLMENT) {
                $amount = $this->lockedSubtotal($project, $invoice);
                $description = $this->installmentLineDescription($project, $invoice);
            }

            $out = [
                'description' => $description,
                'amount' => $amount,
                'type' => $type,
                'line_kind' => $type === ClientProjectInvoice::LINE_TYPE_MATERIAL
                    ? ClientProjectInvoice::LINE_KIND_MATERIALS
                    : ClientProjectInvoice::LINE_KIND_LABOUR,
            ];

            if ($type === ClientProjectInvoice::LINE_TYPE_MATERIAL) {
                $ids = $this->validatedExpenseIds($project, $invoice, ClientProjectInvoice::expenseIdsFromRow($row), $seenExpenses);
                if ($ids !== []) {
                    $out['expense_ids'] = $ids;
                    $linkedSum = $this->sumExpenseAmounts($project, $ids);
                    $out['amount'] = $linkedSum;
                }
            }

            $clean[] = $out;
        }

        if (! $invoice->isManual() && ! $hasInstallment) {
            array_unshift($clean, [
                'description' => $this->installmentLineDescription($project, $invoice),
                'amount' => $this->lockedSubtotal($project, $invoice),
                'type' => ClientProjectInvoice::LINE_TYPE_INSTALLMENT,
                'line_kind' => ClientProjectInvoice::LINE_KIND_LABOUR,
            ]);
        }

        return $clean;
    }

    /**
     * Installment invoice totals.
     * Locked installment keeps its quotation-share HST. Labour and other extras
     * add 13% HST. Material lines are tax-included and added at face value.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{subtotal: float, hst: float, total: float, materials: float, installment_pretax: float}
     */
    public function installmentExtrasTotals(
        ClientProject $project,
        ClientProjectInvoice $invoice,
        array $items,
        float $discountDollars
    ): array {
        $installment = 0.0;
        $taxableExtras = 0.0;
        $materials = 0.0;
        foreach ($items as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            $type = $row['type'] ?? ClientProjectInvoice::LINE_TYPE_OTHER;
            if ($type === ClientProjectInvoice::LINE_TYPE_INSTALLMENT) {
                $installment += $amount;
            } elseif ($type === ClientProjectInvoice::LINE_TYPE_MATERIAL) {
                $materials += $amount;
            } else {
                $taxableExtras += $amount;
            }
        }
        $installment = round($installment, 2);
        $taxableExtras = round($taxableExtras, 2);
        $materials = round($materials, 2);
        $preTaxGross = round($installment + $taxableExtras, 2);
        $discount = round(min(max(0.0, $discountDollars), max(0.0, $preTaxGross)), 2);
        $net = round(max(0.0, $preTaxGross - $discount), 2);

        if ($preTaxGross > 0.00001) {
            $installmentNet = round($installment * ($net / $preTaxGross), 2);
            $extrasNet = round($net - $installmentNet, 2);
        } else {
            $installmentNet = 0.0;
            $extrasNet = 0.0;
        }

        if ($invoice->isHstExempt()) {
            $hst = 0.0;
        } else {
            $installmentHst = $this->computeInvoiceHst($project, $invoice, $installmentNet);
            $extrasHst = round($extrasNet * ClientProjectInvoice::HST_RATE, 2);
            $hst = round($installmentHst + $extrasHst, 2);
        }

        return [
            'subtotal' => $net,
            'hst' => $hst,
            'total' => round($net + $hst + $materials, 2),
            'materials' => $materials,
            'installment_pretax' => $installmentNet,
        ];
    }

    /**
     * Manual invoice that includes tax-included material lines.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{subtotal: float, hst: float, total: float}
     */
    public function manualMaterialSplitTotals(ClientProjectInvoice $invoice, array $items): array
    {
        $preTax = 0.0;
        $materials = 0.0;
        foreach ($items as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if (($row['type'] ?? '') === ClientProjectInvoice::LINE_TYPE_MATERIAL) {
                $materials += $amount;
            } else {
                $preTax += $amount;
            }
        }
        $preTax = round($preTax, 2);
        $materials = round($materials, 2);
        $hst = $invoice->isHstExempt() ? 0.0 : round($preTax * ClientProjectInvoice::HST_RATE, 2);

        return [
            'subtotal' => $preTax,
            'hst' => $hst,
            'total' => round($preTax + $hst + $materials, 2),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, true>  $seenExpenses
     * @return list<int>
     */
    private function validatedExpenseIds(
        ClientProject $project,
        ClientProjectInvoice $invoice,
        array $ids,
        array &$seenExpenses
    ): array {
        $kept = [];
        foreach ($ids as $id) {
            if (isset($seenExpenses[$id])) {
                throw ValidationException::withMessages([
                    'items' => 'Each expense can only be linked once on this invoice.',
                ]);
            }
            $expense = ClientProjectExpense::query()
                ->where('client_project_id', $project->id)
                ->where('id', $id)
                ->first();
            if (! $expense) {
                continue;
            }
            $otherId = $expense->client_project_invoice_id ? (int) $expense->client_project_invoice_id : null;
            if ($otherId && $otherId !== (int) $invoice->id) {
                $other = ClientProjectInvoice::query()->find($otherId);
                if ($other && ! $other->isRefunded()) {
                    throw ValidationException::withMessages([
                        'items' => 'That expense is already billed on '.$other->invoice_number.'.',
                    ]);
                }
            }
            $seenExpenses[$id] = true;
            $kept[] = $id;
        }

        return $kept;
    }

    /** @param  list<int>  $ids */
    private function sumExpenseAmounts(ClientProject $project, array $ids): float
    {
        $sum = (float) ClientProjectExpense::query()
            ->where('client_project_id', $project->id)
            ->whereIn('id', $ids)
            ->sum('amount');

        return round($sum, 2);
    }

    private function stripPercentPrefix(string $description): string
    {
        $stripped = preg_replace('/^\d+\s*%,\s*/', '', $description);

        return trim((string) ($stripped ?? $description));
    }

    /**
     * Point project expenses at this invoice for material lines, and release
     * any expense this invoice no longer lists. A refunded invoice is not a
     * hold, so those expenses can be linked again.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function syncMaterialExpenseLinks(ClientProject $project, ClientProjectInvoice $invoice, array $items): void
    {
        $wanted = [];
        foreach ($items as $row) {
            if (($row['type'] ?? '') !== ClientProjectInvoice::LINE_TYPE_MATERIAL) {
                continue;
            }
            foreach ($row['expense_ids'] ?? [] as $id) {
                $wanted[] = (int) $id;
            }
        }
        $wanted = array_values(array_unique(array_filter($wanted)));

        $clear = ClientProjectExpense::query()
            ->where('client_project_id', $project->id)
            ->where('client_project_invoice_id', $invoice->id);
        if ($wanted !== []) {
            $clear->whereNotIn('id', $wanted);
        }
        $clear->update(['client_project_invoice_id' => null]);

        foreach ($wanted as $id) {
            ClientProjectExpense::query()
                ->where('client_project_id', $project->id)
                ->where('id', $id)
                ->update(['client_project_invoice_id' => $invoice->id]);
        }
    }

    public function releaseExpenseLinks(ClientProjectInvoice $invoice): void
    {
        ClientProjectExpense::query()
            ->where('client_project_invoice_id', $invoice->id)
            ->update(['client_project_invoice_id' => null]);
    }

    /**
     * Refresh an unpaid installment invoice from the payment plan without
     * dropping extra lines or their expense links.
     */
    public function resyncInstallmentInvoiceFromPlan(
        ClientProject $project,
        ClientProjectInvoice $invoice,
        ClientProjectInstallment $installment,
        string $label
    ): void {
        $invoice->installment_description = $label;
        $items = $invoice->cleanItems();
        $extras = [];
        foreach ($items as $row) {
            if (($row['type'] ?? '') === ClientProjectInvoice::LINE_TYPE_INSTALLMENT) {
                continue;
            }
            $extras[] = $row;
        }
        $description = $this->installmentLineDescription($project, $invoice, $label);
        $locked = round((float) $installment->amount, 2);
        $next = array_merge([[
            'description' => $description,
            'amount' => $locked,
            'type' => ClientProjectInvoice::LINE_TYPE_INSTALLMENT,
            'line_kind' => ClientProjectInvoice::LINE_KIND_LABOUR,
        ]], $extras);

        $invoice->items = $next;
        $discount = $invoice->effectiveDiscountAmount();
        $totals = $this->installmentExtrasTotals($project, $invoice, $next, $discount);
        $invoice->subtotal = $totals['subtotal'];
        $invoice->hst = $totals['hst'];
        $invoice->total = $totals['total'];
    }

    /**
     * Expenses for the material picker. An expense on another non-refunded
     * invoice is blocked.
     *
     * @return list<array<string, mixed>>
     */
    public function expenseChoices(ClientProject $project, ClientProjectInvoice $invoice): array
    {
        $rows = $project->expenses()
            ->with('invoice:id,invoice_number,status')
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get();

        $choices = [];
        foreach ($rows as $expense) {
            $other = $expense->invoice;
            $blocked = $other
                && (int) $other->id !== (int) $invoice->id
                && ! $other->isRefunded();
            $choices[] = [
                'id' => (int) $expense->id,
                'description' => (string) $expense->description,
                'occurred_on' => $expense->occurred_on ? $expense->occurred_on->toDateString() : '',
                'amount' => round((float) $expense->amount, 2),
                'blocked' => $blocked,
                'invoice_number' => $blocked ? (string) $other->invoice_number : null,
            ];
        }

        return $choices;
    }
}
