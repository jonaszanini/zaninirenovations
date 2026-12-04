<?php

namespace Tests\Feature\Invoices;

use App\Http\Controllers\Admin\ClientProjectFinanceController;
use App\Mail\ClientProjectInvoiceClient;
use App\Models\ClientProject;
use App\Models\ClientProjectExpense;
use App\Models\ClientProjectInstallment;
use App\Models\ClientProjectInvoice;
use App\Models\ClientProjectQuotation;
use App\Services\Invoice\InvoicePdfService;
use App\Services\Invoice\PrepareBillingService;
use App\Support\Quotations\PdfFoldVersion;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\IntegrationTestCase;
use Tests\Support\ActsAsAdmin;

class InvoiceLineTypeExtrasTest extends IntegrationTestCase
{
    use ActsAsAdmin;

    public function test_material_lines_are_added_at_face_value_and_hst_is_not_charged_again(): void
    {
        $this->actingAsAdmin();
        [$project, $installment, $invoice, $expense] = $this->mixedHstInstallment();

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => [
                [
                    'description' => 'ignored',
                    'amount' => '999.00',
                    'type' => ClientProjectInvoice::LINE_TYPE_INSTALLMENT,
                ],
                [
                    'description' => 'Materials: Home Depot 2026-11-28',
                    'amount' => '1.00',
                    'type' => ClientProjectInvoice::LINE_TYPE_MATERIAL,
                    'expense_ids' => [$expense->id],
                ],
                [
                    'description' => 'Extra site labour',
                    'amount' => '100.00',
                    'type' => ClientProjectInvoice::LINE_TYPE_LABOUR,
                ],
            ],
        ])->assertRedirect(route('admin.client-projects.invoices.edit', [$project, $invoice]))
            ->assertSessionHasNoErrors();

        $invoice->refresh();
        $installment->refresh();
        $expense->refresh();

        $items = $invoice->items;
        $this->assertSame(ClientProjectInvoice::LINE_TYPE_INSTALLMENT, $items[0]['type']);
        $this->assertSame('30%, Day before work begins', $items[0]['description']);
        $this->assertEqualsWithDelta(300.0, (float) $items[0]['amount'], 0.001);
        $this->assertSame(ClientProjectInvoice::LINE_TYPE_MATERIAL, $items[1]['type']);
        $this->assertEqualsWithDelta(113.0, (float) $items[1]['amount'], 0.001);
        $this->assertSame([$expense->id], array_map('intval', $items[1]['expense_ids']));
        $this->assertSame(ClientProjectInvoice::LINE_TYPE_LABOUR, $items[2]['type']);
        $this->assertSame('Day before work begins', $invoice->installment_description);

        // Quotation share on the locked 300 (19.50) plus 13% on labour 100 (13.00).
        // Material 113 is already tax-included and is not part of either base.
        $this->assertEqualsWithDelta(400.0, (float) $invoice->subtotal, 0.001);
        $this->assertEqualsWithDelta(32.50, (float) $invoice->hst, 0.001);
        $this->assertEqualsWithDelta(545.50, (float) $invoice->total, 0.001);
        $this->assertEqualsWithDelta(113.0, $invoice->materialIncludedTotal(), 0.001);
        $this->assertEqualsWithDelta(300.0, (float) $installment->amount, 0.001);
        $this->assertSame($invoice->id, (int) $expense->client_project_invoice_id);

        $project->unsetRelation('invoices');
        $project->unsetRelation('installments');
        $totals = app(PrepareBillingService::class)->totals($project->fresh());
        $this->assertEqualsWithDelta(319.50, $totals['scheduled'], 0.001);
        $this->assertEqualsWithDelta(545.50, $totals['draft'], 0.001);
        $this->assertEqualsWithDelta(0.0, $totals['outstanding'], 0.001);

        $invoice->forceFill(['status' => ClientProjectInvoice::STATUS_SENT, 'sent_at' => now()])->save();
        $project->unsetRelation('invoices');
        $issued = app(PrepareBillingService::class)->totals($project->fresh());
        $this->assertEqualsWithDelta(319.50, $issued['scheduled'], 0.001);
        $this->assertEqualsWithDelta(545.50, $issued['outstanding'], 0.001);
        $this->assertEqualsWithDelta(545.50, $issued['issued'], 0.001);
    }

    public function test_pdf_and_email_show_material_as_hst_included_and_do_not_double_count_tax(): void
    {
        $this->actingAsAdmin();
        [$project, $installment, $invoice, $expense] = $this->mixedHstInstallment();
        $this->saveExtras($project, $invoice, $expense);

        $invoice->refresh();
        $project = $project->fresh();

        $pdf = view('admin.client_projects.invoice.pdf', [
            'project' => $project,
            'invoice' => $invoice,
        ])->render();

        $this->assertStringContainsString('30%, Day before work begins', $pdf);
        $this->assertStringContainsString('Extra materials', $pdf);
        $this->assertStringContainsString('Extra labour', $pdf);
        $this->assertStringContainsString('(HST included)', $pdf);
        $this->assertStringContainsString('Extra materials (HST included)', $pdf);
        $this->assertStringContainsString('CA$32.50', $pdf);
        $this->assertStringContainsString('CA$113.00', $pdf);
        $this->assertStringContainsString('CA$545.50', $pdf);
        $this->assertStringContainsString('Subtotal (pre-tax)', $pdf);
        $this->assertStringNotContainsString('Discount', $pdf);
        $this->assertStringNotContainsString('CA$66.69', $pdf);
        $this->assertStringNotContainsString('CA$47.19', $pdf);

        $email = view('emails.client_projects.client_invoice', [
            'project' => $project,
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('Pre-tax subtotal: CA$400.00', $email);
        $this->assertStringContainsString('HST: CA$32.50', $email);
        $this->assertStringContainsString('Extra materials (HST included): CA$113.00', $email);
        $this->assertStringContainsString('Total due:', $email);
        $this->assertStringContainsString('CA$545.50', $email);
        $this->assertStringNotContainsString('Discount', $email);
        $this->assertStringNotContainsString('1st Installment, 30%', $email);

        $receipt = view('admin.client_projects.invoice.receipt', [
            'project' => $project,
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('Extra materials (HST included)', $receipt);
        $this->assertStringContainsString('CA$113.00', $receipt);
        $this->assertStringContainsString('CA$32.50', $receipt);
        $this->assertStringContainsString('CA$545.50', $receipt);

        $this->assertSame($installment->id, $project->installments()->first()->id);
    }

    public function test_special_terms_reduce_pre_tax_only_and_leave_material_face_value(): void
    {
        $this->actingAsAdmin();
        [$project, , $invoice, $expense] = $this->mixedHstInstallment();

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'discount_percent' => '10',
            'items' => $this->extraItems($expense),
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertEqualsWithDelta(360.0, (float) $invoice->subtotal, 0.001);
        $this->assertEqualsWithDelta(29.25, (float) $invoice->hst, 0.001);
        $this->assertEqualsWithDelta(113.0, $invoice->materialIncludedTotal(), 0.001);
        $this->assertEqualsWithDelta(502.25, (float) $invoice->total, 0.001);
        $this->assertEqualsWithDelta(270.0, $invoice->billedInstallmentPreTax(), 0.001);

        $pdf = view('admin.client_projects.invoice.pdf', [
            'project' => $project->fresh(),
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('Special terms', $pdf);
        $this->assertStringContainsString('CA$40.00', $pdf);
        $this->assertStringContainsString('CA$113.00', $pdf);
        $this->assertStringContainsString('CA$502.25', $pdf);
        $this->assertStringNotContainsString('Discount', $pdf);

        $email = view('emails.client_projects.client_invoice', [
            'project' => $project->fresh(),
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('Pre-tax subtotal: CA$400.00', $email);
        $this->assertStringContainsString('Special terms: −CA$40.00', $email);
        $this->assertStringContainsString('HST: CA$29.25', $email);
        $this->assertStringContainsString('Extra materials (HST included): CA$113.00', $email);
        $this->assertStringContainsString('CA$502.25', $email);
    }

    public function test_hst_exempt_invoice_still_keeps_material_receipts_at_face_value(): void
    {
        $this->actingAsAdmin();
        [$project, , $invoice, $expense] = $this->mixedHstInstallment();

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '1',
            'items' => $this->extraItems($expense),
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertTrue($invoice->isHstExempt());
        $this->assertEqualsWithDelta(0.0, (float) $invoice->hst, 0.001);
        $this->assertEqualsWithDelta(113.0, $invoice->materialIncludedTotal(), 0.001);
        $this->assertEqualsWithDelta(513.0, (float) $invoice->total, 0.001);

        $pdf = view('admin.client_projects.invoice.pdf', [
            'project' => $project->fresh(),
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('No HST charged on this invoice (cash payment).', $pdf);
        $this->assertStringContainsString('Extra materials (HST included)', $pdf);
        $this->assertStringContainsString('CA$113.00', $pdf);
        $this->assertStringContainsString('CA$513.00', $pdf);
    }

    public function test_untyped_lines_default_and_explicit_types_round_trip(): void
    {
        $this->actingAsAdmin();
        [$project, , $invoice] = $this->mixedHstInstallment();

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => [
                ['description' => 'Deposit', 'amount' => '999.00'],
                ['description' => 'Site visit', 'amount' => '40.00'],
            ],
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame(ClientProjectInvoice::LINE_TYPE_INSTALLMENT, $invoice->items[0]['type']);
        $this->assertSame('30%, Day before work begins', $invoice->items[0]['description']);
        $this->assertEqualsWithDelta(300.0, (float) $invoice->items[0]['amount'], 0.001);
        $this->assertSame(ClientProjectInvoice::LINE_TYPE_OTHER, $invoice->items[1]['type']);
        $this->assertEqualsWithDelta(40.0, (float) $invoice->items[1]['amount'], 0.001);
        $this->assertEqualsWithDelta(24.70, (float) $invoice->hst, 0.001);
        $this->assertEqualsWithDelta(364.70, (float) $invoice->total, 0.001);
        $this->assertTrue($invoice->showsClientExtraBreakdown());
    }

    public function test_percent_label_uses_plan_percent_derives_fixed_amount_and_omits_when_unknown(): void
    {
        $this->actingAsAdmin();
        [$project, $installment, $invoice] = $this->mixedHstInstallment();

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => [
                ['type' => 'installment', 'description' => 'custom', 'amount' => '1'],
            ],
        ])->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame('30%, Day before work begins', $invoice->items[0]['description']);

        $installment->forceFill(['percentage' => 0])->save();
        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => [
                ['type' => 'installment', 'description' => 'custom', 'amount' => '1'],
            ],
        ])->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame('30%, Day before work begins', $invoice->items[0]['description']);

        $bare = $this->installmentWithoutAgreedTotal();
        $this->put(route('admin.client-projects.invoices.update', [$bare['project'], $bare['invoice']]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => [
                ['type' => 'installment', 'description' => 'custom', 'amount' => '1'],
            ],
        ])->assertSessionHasNoErrors();
        $bare['invoice']->refresh();
        $this->assertSame('Custom milestone', $bare['invoice']->items[0]['description']);
        $this->assertStringNotContainsString('%', $bare['invoice']->items[0]['description']);
    }

    public function test_expense_link_is_exclusive_and_releases_on_unlink_delete_and_full_refund(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAsAdmin();
        [$project, , $invoice, $expense] = $this->mixedHstInstallment();
        $this->saveExtras($project, $invoice, $expense);
        $expense->refresh();
        $this->assertSame($invoice->id, (int) $expense->client_project_invoice_id);

        $other = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'installment_number' => null,
            'installment_description' => 'Manual invoice',
            'due_on' => '2026-12-20',
        ]);
        $this->from(route('admin.client-projects.invoices.edit', [$project, $other]))
            ->put(route('admin.client-projects.invoices.update', [$project, $other]), [
                'intent' => 'draft',
                'hst_exempt' => '0',
                'manual_description' => 'Manual invoice',
                'manual_total' => '113.00',
                'items' => [
                    [
                        'description' => 'Materials',
                        'amount' => '113.00',
                        'type' => ClientProjectInvoice::LINE_TYPE_MATERIAL,
                        'expense_ids' => [$expense->id],
                    ],
                ],
            ])->assertRedirect()
            ->assertSessionHasErrors('items');
        $this->assertSame($invoice->id, (int) $expense->fresh()->client_project_invoice_id);

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => [
                ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300'],
                ['type' => 'material', 'description' => 'Materials typed by hand', 'amount' => '113.00'],
                ['type' => 'labour', 'description' => 'Extra site labour', 'amount' => '100.00'],
            ],
        ])->assertSessionHasNoErrors();
        $this->assertNull($expense->fresh()->client_project_invoice_id);
        $invoice->refresh();
        $this->assertEqualsWithDelta(113.0, (float) $invoice->items[1]['amount'], 0.001);
        $this->assertArrayNotHasKey('expense_ids', $invoice->items[1]);

        $this->saveExtras($project, $invoice, $expense);
        $this->assertSame($invoice->id, (int) $expense->fresh()->client_project_invoice_id);

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => [
                ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300'],
            ],
        ])->assertSessionHasNoErrors();
        $this->assertNull($expense->fresh()->client_project_invoice_id);

        $this->saveExtras($project, $invoice, $expense);
        $this->delete(route('admin.client-projects.invoices.destroy', [$project, $invoice]))
            ->assertRedirect();
        $this->assertNull($expense->fresh()->client_project_invoice_id);
        $this->assertDatabaseMissing('client_project_invoices', ['id' => $invoice->id]);

        [$project, , $invoice, $expense] = $this->mixedHstInstallment();
        $this->saveExtras($project, $invoice, $expense);
        $invoice->refresh();
        $invoice->forceFill([
            'status' => ClientProjectInvoice::STATUS_PAID,
            'paid_at' => now(),
            'paid_amount' => $invoice->total,
            'payment_method' => ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER,
        ])->save();

        $this->post(route('admin.client-projects.invoices.refund', [$project, $invoice]), [
            'refunded_on' => '2026-12-02',
            'refund_amount' => '10.00',
            'refund_method' => ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER,
            'also_email_refund' => '0',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertSame($invoice->id, (int) $expense->fresh()->client_project_invoice_id);

        $invoice->refresh();
        $this->post(route('admin.client-projects.invoices.refund', [$project, $invoice]), [
            'refunded_on' => '2026-12-03',
            'refund_amount' => $invoice->refundableBalance(),
            'refund_method' => ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER,
            'also_email_refund' => '0',
        ])->assertRedirect()->assertSessionHas('success');
        $invoice->refresh();
        $this->assertTrue($invoice->isRefunded());
        $this->assertNull($expense->fresh()->client_project_invoice_id);
    }

    public function test_negative_material_and_duplicate_expense_on_one_invoice_are_rejected(): void
    {
        $this->actingAsAdmin();
        [$project, , $invoice, $expense] = $this->mixedHstInstallment();

        $this->from(route('admin.client-projects.invoices.edit', [$project, $invoice]))
            ->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
                'intent' => 'draft',
                'hst_exempt' => '0',
                'items' => [
                    ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300'],
                    ['type' => 'material', 'description' => 'Return', 'amount' => '-5.00'],
                ],
            ])->assertSessionHasErrors('items');

        $this->from(route('admin.client-projects.invoices.edit', [$project, $invoice]))
            ->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
                'intent' => 'draft',
                'hst_exempt' => '0',
                'items' => [
                    ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300'],
                    [
                        'type' => 'material',
                        'description' => 'A',
                        'amount' => '113',
                        'expense_ids' => [$expense->id],
                    ],
                    [
                        'type' => 'material',
                        'description' => 'B',
                        'amount' => '113',
                        'expense_ids' => [$expense->id],
                    ],
                ],
            ])->assertSessionHasErrors('items');
        $this->assertNull($expense->fresh()->client_project_invoice_id);
    }

    public function test_manual_material_lines_are_not_taxed_on_top_of_their_face_value(): void
    {
        $this->actingAsAdmin();
        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_FIXED,
            'client_email' => 'client@example.test',
        ]);
        $invoice = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'installment_number' => null,
            'installment_description' => 'Manual invoice',
        ]);

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'manual_description' => 'Manual invoice',
            'manual_total' => '999.00',
            'items' => [
                ['type' => 'other', 'description' => 'Extra labour', 'amount' => '100.00'],
                ['type' => 'material', 'description' => 'Home Depot', 'amount' => '113.00'],
            ],
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertEqualsWithDelta(100.0, (float) $invoice->subtotal, 0.001);
        $this->assertEqualsWithDelta(13.0, (float) $invoice->hst, 0.001);
        $this->assertEqualsWithDelta(226.0, (float) $invoice->total, 0.001);
        $this->assertNotEqualsWithDelta(240.69, (float) $invoice->total, 0.02);
    }

    public function test_mark_paid_keeps_the_scheduled_installment_and_counts_extras_as_paid(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAsAdmin();
        [$project, $installment, $invoice, $expense] = $this->mixedHstInstallment();
        $this->saveExtras($project, $invoice, $expense);
        $invoice->refresh();
        $invoice->forceFill([
            'status' => ClientProjectInvoice::STATUS_SENT,
            'sent_at' => now(),
        ])->save();

        $this->post(route('admin.client-projects.invoices.mark-paid', [$project, $invoice]), [
            'paid_on' => '2026-12-04',
            'paid_amount' => '545.50',
            'payment_method' => ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER,
            'also_email_receipt' => '0',
            'also_sms_receipt' => '0',
        ])->assertRedirect();

        $invoice->refresh();
        $installment->refresh();
        $this->assertTrue($invoice->isPaid());
        $this->assertEqualsWithDelta(545.50, (float) $invoice->paid_amount, 0.001);
        $this->assertEqualsWithDelta(300.0, (float) $installment->amount, 0.001);
        $this->assertTrue((bool) $installment->is_paid);

        $project->unsetRelation('invoices');
        $project->unsetRelation('installments');
        $totals = app(PrepareBillingService::class)->totals($project->fresh());
        $this->assertEqualsWithDelta(319.50, $totals['scheduled'], 0.001);
        $this->assertEqualsWithDelta(545.50, $totals['paid'], 0.001);
        $this->assertEqualsWithDelta(0.0, $totals['outstanding'], 0.001);
    }

    public function test_edit_page_shows_type_expense_picker_and_blocks_an_expense_on_another_invoice(): void
    {
        $this->actingAsAdmin();
        [$project, , $invoice, $expense] = $this->mixedHstInstallment();
        $this->saveExtras($project, $invoice, $expense);

        $blocked = ClientProjectExpense::factory()->create([
            'client_project_id' => $project->id,
            'occurred_on' => '2026-11-01',
            'description' => 'Already billed lumber',
            'amount' => 40,
            'expense_ref' => 9,
        ]);
        $holder = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'invoice_number' => 'INV-HOLD-9',
            'installment_number' => null,
            'status' => ClientProjectInvoice::STATUS_SENT,
        ]);
        $blocked->forceFill(['client_project_invoice_id' => $holder->id])->save();

        $html = $this->get(route('admin.client-projects.invoices.edit', [$project, $invoice]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Amount (CA$)', $html);
        $this->assertStringContainsString('30%, Day before work begins', $html);
        $this->assertStringContainsString('value="material"', $html);
        $this->assertStringContainsString('Project expenses', $html);
        $this->assertStringContainsString('Home Depot', $html);
        $this->assertStringContainsString('Receipt amounts already include HST.', $html);
        $this->assertStringContainsString('Already billed lumber', $html);
        $this->assertStringContainsString('On INV-HOLD-9', $html);
        $this->assertMatchesRegularExpression(
            '/name="items\[1\]\[expense_ids\]\[\]"[^>]*value="'.$expense->id.'"[^>]*checked/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/value="'.$blocked->id.'"[^>]*disabled/',
            $html
        );
    }

    public function test_email_without_material_links_still_attaches_every_project_receipt(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAsAdmin();
        [$project, , $invoice] = $this->mixedHstInstallment();
        $this->addReceipt($project, 1, 'webp');
        $this->addReceipt($project, 2, 'pdf');
        $invoice->forceFill(['due_on' => '2026-12-20'])->save();

        $this->mockPdf('%PDF-all');
        $this->post(route('admin.client-projects.invoices.send', [$project, $invoice]), [
            'attach_expense_receipts' => '1',
        ])->assertRedirect()->assertSessionHas('success');

        [$mail] = $this->builtMail();
        $this->assertSame([
            ['as' => 'Receipt-1.webp', 'mime' => 'image/webp'],
            ['as' => 'Receipt-2.pdf', 'mime' => 'application/pdf'],
        ], $this->receiptAttachments($mail));
    }

    public function test_email_with_material_links_attaches_only_those_receipts(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAsAdmin();
        [$project, , $invoice, $expense] = $this->mixedHstInstallment();
        $expense->forceFill([
            'receipt_path' => "expense-receipts/{$project->id}/Receipt-1.webp",
            'expense_ref' => 1,
        ])->save();
        Storage::disk('local')->put($expense->receipt_path, 'x');
        $this->addReceipt($project, 2, 'pdf');
        $this->saveExtras($project, $invoice, $expense);
        $invoice->forceFill(['due_on' => '2026-12-20'])->save();

        $this->mockPdf('%PDF-linked');
        $this->post(route('admin.client-projects.invoices.send', [$project, $invoice]), [
            'attach_expense_receipts' => '1',
        ])->assertRedirect()->assertSessionHas('success');

        [$mail, $body] = $this->builtMail();
        $this->assertSame([
            ['as' => 'Receipt-1.webp', 'mime' => 'image/webp'],
        ], $this->receiptAttachments($mail));
        $this->assertStringContainsString('1 receipt file is attached.', $body);
        $this->assertStringContainsString('Extra materials (HST included): CA$113.00', $body);
        $this->assertStringContainsString('HST: CA$32.50', $body);
        $this->assertStringNotContainsString('Receipt-2.pdf', $body);
    }

    public function test_payment_plan_save_keeps_material_extras_on_the_unpaid_invoice(): void
    {
        $this->actingAsAdmin();
        [$project, , $invoice, $expense] = $this->mixedHstInstallment();
        $this->saveExtras($project, $invoice, $expense);

        $this->post(route('admin.client-projects.installments.save', $project), [
            'payment_plan' => 1,
        ])->assertRedirect();

        $invoice->refresh();
        $expense->refresh();
        $this->assertSame(
            ClientProjectFinanceController::installmentLabel(1, 0),
            $invoice->installment_description
        );
        $this->assertSame(ClientProjectInvoice::LINE_TYPE_MATERIAL, $invoice->items[1]['type']);
        $this->assertEqualsWithDelta(113.0, (float) $invoice->items[1]['amount'], 0.001);
        $this->assertSame($invoice->id, (int) $expense->client_project_invoice_id);
        $this->assertEqualsWithDelta(1000.0, (float) $invoice->items[0]['amount'], 0.001);
        $this->assertEqualsWithDelta(1100.0, (float) $invoice->subtotal, 0.001);
        $this->assertEqualsWithDelta(78.0, (float) $invoice->hst, 0.001);
        $this->assertEqualsWithDelta(1291.0, (float) $invoice->total, 0.001);
        $this->assertSame('100%, Full payment on completion', $invoice->items[0]['description']);
    }

    /**
     * @return array{0: ClientProject, 1: ClientProjectInstallment, 2: ClientProjectInvoice, 3: ClientProjectExpense}
     */
    private function mixedHstInstallment(): array
    {
        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_FIXED,
            'payment_plan' => 3,
            'total_amount' => 1000,
            'client_email' => 'client@example.test',
            'client_name' => 'Alex Client',
            'name' => 'Kitchen refresh',
        ]);

        $quote = ClientProjectQuotation::query()->create([
            'client_project_id' => $project->id,
            'title' => 'Mixed HST quotation',
            'status' => ClientProjectQuotation::STATUS_ACCEPTED,
            'type' => ClientProjectQuotation::TYPE_QUOTATION,
            'labour' => true,
            'material' => true,
            'pdf_fold_version' => PdfFoldVersion::CURRENT,
            'quotation_number' => 'QUO-LINE-'.str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT),
            'items' => [
                ['description' => 'Taxable labour', 'amount' => 500, 'apply_hst' => true],
                ['description' => 'Exempt supply', 'amount' => 500, 'apply_hst' => false],
            ],
        ]);
        $this->assertEqualsWithDelta(1000.0, $quote->subtotal(), 0.001);
        $this->assertEqualsWithDelta(65.0, $quote->hst(), 0.001);

        $installment = $project->installments()->create([
            'sort_order' => 1,
            'label' => 'Day before work begins',
            'percentage' => 30,
            'amount' => 300,
            'is_paid' => false,
        ]);
        $this->assertEqualsWithDelta(19.50, $installment->effectiveHst(), 0.001);

        $invoice = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'installment_number' => 1,
            'installment_description' => 'Day before work begins',
            'items' => [
                ['description' => 'Day before work begins', 'amount' => 300],
            ],
            'subtotal' => 300,
            'hst' => 19.50,
            'total' => 319.50,
            'due_on' => '2026-12-15',
        ]);

        $expense = ClientProjectExpense::factory()->create([
            'client_project_id' => $project->id,
            'occurred_on' => '2026-11-28',
            'description' => 'Home Depot',
            'amount' => 113,
            'expense_ref' => 1,
        ]);

        return [$project, $installment, $invoice, $expense];
    }

    /**
     * @return array{project: ClientProject, invoice: ClientProjectInvoice}
     */
    private function installmentWithoutAgreedTotal(): array
    {
        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_FIXED,
            'payment_plan' => 1,
            'total_amount' => 0,
            'client_email' => 'client@example.test',
        ]);
        $project->installments()->create([
            'sort_order' => 1,
            'label' => 'Custom milestone',
            'percentage' => 0,
            'amount' => 250,
            'is_paid' => false,
        ]);
        $invoice = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'installment_number' => 1,
            'installment_description' => 'Custom milestone',
            'items' => [
                ['description' => 'Custom milestone', 'amount' => 250],
            ],
            'subtotal' => 250,
            'hst' => 32.50,
            'total' => 282.50,
        ]);

        return ['project' => $project, 'invoice' => $invoice];
    }

    private function saveExtras(ClientProject $project, ClientProjectInvoice $invoice, ClientProjectExpense $expense): void
    {
        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => $this->extraItems($expense),
        ])->assertSessionHasNoErrors();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extraItems(ClientProjectExpense $expense): array
    {
        return [
            [
                'description' => 'Day before work begins',
                'amount' => '300.00',
                'type' => ClientProjectInvoice::LINE_TYPE_INSTALLMENT,
            ],
            [
                'description' => 'Materials: Home Depot 2026-11-28',
                'amount' => '1.00',
                'type' => ClientProjectInvoice::LINE_TYPE_MATERIAL,
                'expense_ids' => [$expense->id],
            ],
            [
                'description' => 'Extra site labour',
                'amount' => '100.00',
                'type' => ClientProjectInvoice::LINE_TYPE_LABOUR,
            ],
        ];
    }

    private function addReceipt(ClientProject $project, int $ref, string $ext): ClientProjectExpense
    {
        $relative = "expense-receipts/{$project->id}/Receipt-{$ref}.{$ext}";
        $expense = ClientProjectExpense::factory()->create([
            'client_project_id' => $project->id,
            'expense_ref' => $ref,
            'occurred_on' => '2026-03-0'.$ref,
            'description' => 'Supplies '.$ref,
            'amount' => 12.50,
            'receipt_path' => $relative,
        ]);
        Storage::disk('local')->put($relative, 'x');

        return $expense;
    }

    private function mockPdf(string $bytes): void
    {
        $this->mock(InvoicePdfService::class, function ($mock) use ($bytes) {
            $pdf = new class($bytes)
            {
                public function __construct(private string $bytes)
                {
                }

                public function output(): string
                {
                    return $this->bytes;
                }
            };

            $mock->shouldReceive('renderInvoicePdf')->andReturn($pdf);
            $mock->shouldReceive('invoicePdfStoragePath')->andReturn('invoices/test-invoice.pdf');
            $mock->shouldReceive('invoicePdfFilename')->andReturn('Invoice-100.pdf');
        });
    }

    /**
     * @return array{0: ClientProjectInvoiceClient, 1: string}
     */
    private function builtMail(): array
    {
        $matches = Mail::sent(ClientProjectInvoiceClient::class);
        $this->assertCount(1, $matches);
        /** @var ClientProjectInvoiceClient $mail */
        $mail = $matches->first();
        $mail->build();
        $html = view($mail->view, $mail->viewData)->render();

        return [$mail, $html];
    }

    /**
     * @return list<array{as: string|null, mime: string|null}>
     */
    private function receiptAttachments(ClientProjectInvoiceClient $mail): array
    {
        return array_map(function (array $row) {
            return [
                'as' => $row['options']['as'] ?? null,
                'mime' => $row['options']['mime'] ?? null,
            ];
        }, $mail->attachments);
    }
}
