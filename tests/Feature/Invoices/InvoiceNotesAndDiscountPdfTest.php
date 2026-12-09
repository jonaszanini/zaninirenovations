<?php

namespace Tests\Feature\Invoices;

use App\Mail\ClientProjectInvoiceClient;
use App\Models\ClientProject;
use App\Models\ClientProjectInstallment;
use App\Models\ClientProjectInvoice;
use App\Models\ClientProjectQuotation;
use App\Services\Invoice\InvoicePdfService;
use App\Support\Quotations\PdfFoldVersion;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\IntegrationTestCase;
use Tests\Support\ActsAsAdmin;

class InvoiceNotesAndDiscountPdfTest extends IntegrationTestCase
{
    use ActsAsAdmin;

    public function test_client_note_saves_round_trips_and_clears_across_invoice_modes(): void
    {
        $this->actingAsAdmin();

        [$project, , $installmentInvoice] = $this->makeInstallmentInvoice();

        $installmentEditHtml = $this->get(route('admin.client-projects.invoices.edit', [$project, $installmentInvoice]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('id="cp-invoice-client-note"', $installmentEditHtml);
        $this->assertStringContainsString('aria-label="About Note"', $installmentEditHtml);
        $this->assertStringContainsString('aria-label="About Discount note"', $installmentEditHtml);
        $this->assertStringNotContainsString('(optional, PDF)', $installmentEditHtml);

        $this->put(route('admin.client-projects.invoices.update', [$project, $installmentInvoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'client_note' => "  Please leave key under mat.\r\nCall on arrival.  ",
            'items' => [
                ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300.00'],
            ],
        ])->assertRedirect(route('admin.client-projects.invoices.edit', [$project, $installmentInvoice]))
            ->assertSessionHasNoErrors();

        $installmentInvoice->refresh();
        $this->assertSame("Please leave key under mat.\nCall on arrival.", $installmentInvoice->client_note);

        $this->get(route('admin.client-projects.invoices.edit', [$project, $installmentInvoice]))
            ->assertOk()
            ->assertSee('Please leave key under mat.', false);

        // Omitting client_note preserves the stored note.
        $this->put(route('admin.client-projects.invoices.update', [$project, $installmentInvoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'items' => [
                ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300.00'],
            ],
        ])->assertSessionHasNoErrors();
        $this->assertSame("Please leave key under mat.\nCall on arrival.", $installmentInvoice->fresh()->client_note);

        // Clearing client_note stores null.
        $this->put(route('admin.client-projects.invoices.update', [$project, $installmentInvoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'client_note' => '   ',
            'items' => [
                ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300.00'],
            ],
        ])->assertSessionHasNoErrors();
        $this->assertNull($installmentInvoice->fresh()->client_note);

        // Manual fixed-price invoice.
        $manualInvoice = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'installment_number' => null,
            'installment_description' => 'Manual invoice',
            'subtotal' => 200.00,
            'hst' => 26.00,
            'total' => 226.00,
        ]);
        $manualEditHtml = $this->get(route('admin.client-projects.invoices.edit', [$project, $manualInvoice]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('id="cp-invoice-client-note"', $manualEditHtml);
        $this->assertStringContainsString('aria-label="About Note"', $manualEditHtml);

        $this->put(route('admin.client-projects.invoices.update', [$project, $manualInvoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'manual_description' => 'Extra carpentry',
            'manual_total' => '200.00',
            'client_note' => 'Manual invoice note',
            'items' => [
                ['description' => 'Extra carpentry', 'amount' => '200.00'],
            ],
        ])->assertSessionHasNoErrors();
        $this->assertSame('Manual invoice note', $manualInvoice->fresh()->client_note);

        // Hourly invoice.
        $hourlyProject = ClientProject::factory()->create([
            'name' => 'Hourly note test',
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_HOURLY,
            'hourly_rate' => 60,
        ]);
        $hourlyInvoice = ClientProjectInvoice::factory()->for($hourlyProject, 'project')->create([
            'installment_number' => null,
            'installment_description' => 'Hourly work',
            'subtotal' => 120.00,
            'hst' => 15.60,
            'total' => 135.60,
        ]);
        $hourlyEditHtml = $this->get(route('admin.client-projects.invoices.edit', [$hourlyProject, $hourlyInvoice]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('id="cp-invoice-client-note"', $hourlyEditHtml);
        $this->assertStringContainsString('aria-label="About Note"', $hourlyEditHtml);

        $this->put(route('admin.client-projects.invoices.update', [$hourlyProject, $hourlyInvoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'manual_description' => 'Hourly work',
            'client_note' => 'Hourly invoice note',
            'items' => [
                ['description' => 'Work hours', 'amount' => '120.00', 'line_kind' => 'labour'],
            ],
        ])->assertSessionHasNoErrors();
        $this->assertSame('Hourly invoice note', $hourlyInvoice->fresh()->client_note);
    }

    public function test_invoice_email_renders_note_escaped_with_line_breaks_and_keeps_off_pdf(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'name' => 'Deck repair',
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_FIXED,
            'client_name' => 'Alex Client',
            'client_email' => 'alex@example.test',
        ]);
        $invoice = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'installment_number' => null,
            'installment_description' => 'Manual invoice',
            'due_on' => '2026-12-20',
            'client_note' => "Please use <side> gate.\nSecond line.",
            'items' => [
                ['description' => 'Carpentry repair', 'amount' => 100.00],
            ],
            'subtotal' => 100.00,
            'hst' => 13.00,
            'total' => 113.00,
        ]);

        $this->mockPdf('%PDF-note');
        $this->post(route('admin.client-projects.invoices.send', [$project, $invoice]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $matches = Mail::sent(ClientProjectInvoiceClient::class);
        $this->assertCount(1, $matches);
        /** @var ClientProjectInvoiceClient $mail */
        $mail = $matches->first();
        $mail->build();
        $emailHtml = view($mail->view, $mail->viewData)->render();

        $this->assertStringContainsString('<p><strong>Note:</strong> Please use &lt;side&gt; gate.<br>', $emailHtml);
        $this->assertStringContainsString('Second line.</p>', $emailHtml);
        $plain = html_entity_decode(strip_tags($emailHtml), ENT_QUOTES, 'UTF-8');
        $this->assertStringContainsString('Note: Please use <side> gate.', $plain);

        $pdfHtml = view('admin.client_projects.invoice.pdf', [
            'project' => $project->fresh(),
            'invoice' => $invoice->fresh(),
        ])->render();
        $this->assertStringNotContainsString('Please use', $pdfHtml);
        $this->assertStringNotContainsString('&lt;side&gt;', $pdfHtml);
        $this->assertStringNotContainsString('Second line.', $pdfHtml);
    }

    public function test_invoice_email_omits_note_when_blank(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'name' => 'Porch trim',
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_FIXED,
            'client_name' => 'Alex Client',
            'client_email' => 'alex@example.test',
        ]);
        $invoice = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'installment_number' => null,
            'installment_description' => 'Manual invoice',
            'due_on' => '2026-12-20',
            'client_note' => '   ',
            'items' => [
                ['description' => 'Trim repair', 'amount' => 100.00],
            ],
            'subtotal' => 100.00,
            'hst' => 13.00,
            'total' => 113.00,
        ]);

        $this->mockPdf('%PDF-blank-note');
        $this->post(route('admin.client-projects.invoices.send', [$project, $invoice]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $matches = Mail::sent(ClientProjectInvoiceClient::class);
        $this->assertCount(1, $matches);
        /** @var ClientProjectInvoiceClient $mail */
        $mail = $matches->first();
        $mail->build();
        $emailHtml = view($mail->view, $mail->viewData)->render();

        $this->assertStringNotContainsString('<strong>Note:</strong>', $emailHtml);
        $this->assertStringNotContainsString('Note:', $emailHtml);
    }

    public function test_discount_note_renders_on_invoice_and_receipt_pdfs_with_discount_and_never_says_discount(): void
    {
        $this->actingAsAdmin();
        [$project, , $invoice] = $this->makeInstallmentInvoice();

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'discount_percent' => '10',
            'discount_comment' => 'Early booking',
            'items' => [
                ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300.00'],
            ],
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $project = $project->fresh();

        $pdfHtml = view('admin.client_projects.invoice.pdf', [
            'project' => $project,
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('Special terms (Early booking)', $pdfHtml);
        $this->assertStringContainsString('−CA$30.00', $pdfHtml);
        $this->assertStringNotContainsString('Discount', $pdfHtml);

        $receiptHtml = view('admin.client_projects.invoice.receipt', [
            'project' => $project,
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('Subtotal (pre-tax)', $receiptHtml);
        $this->assertStringContainsString('Special terms (Early booking)', $receiptHtml);
        $this->assertStringContainsString('−CA$30.00', $receiptHtml);
        $this->assertStringContainsString('Net subtotal (pre-tax)', $receiptHtml);
        $this->assertStringNotContainsString('Discount', $receiptHtml);
    }

    public function test_discount_note_without_discount_amount_still_renders_on_invoice_and_receipt_pdfs(): void
    {
        $this->actingAsAdmin();
        [$project, , $invoice] = $this->makeInstallmentInvoice();

        $this->put(route('admin.client-projects.invoices.update', [$project, $invoice]), [
            'intent' => 'draft',
            'hst_exempt' => '0',
            'discount_percent' => '',
            'discount_amount' => '',
            'discount_comment' => 'Included trim adjustment',
            'items' => [
                ['type' => 'installment', 'description' => 'Day before work begins', 'amount' => '300.00'],
            ],
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $project = $project->fresh();

        $pdfHtml = view('admin.client_projects.invoice.pdf', [
            'project' => $project,
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('Special terms:', $pdfHtml);
        $this->assertStringContainsString('Included trim adjustment', $pdfHtml);
        $this->assertStringNotContainsString('Discount', $pdfHtml);

        $receiptHtml = view('admin.client_projects.invoice.receipt', [
            'project' => $project,
            'invoice' => $invoice,
        ])->render();
        $this->assertStringContainsString('Special terms', $receiptHtml);
        $this->assertStringContainsString('Included trim adjustment', $receiptHtml);
        $this->assertStringNotContainsString('Discount', $receiptHtml);
    }

    /**
     * @return array{0: ClientProject, 1: ClientProjectInstallment, 2: ClientProjectInvoice}
     */
    private function makeInstallmentInvoice(): array
    {
        $project = ClientProject::factory()->create([
            'name' => 'Kitchen refresh',
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_FIXED,
            'payment_plan' => 3,
            'total_amount' => 1000,
            'client_email' => 'client@example.test',
            'client_name' => 'Alex Client',
        ]);

        ClientProjectQuotation::query()->create([
            'client_project_id' => $project->id,
            'title' => 'Standard quote',
            'status' => ClientProjectQuotation::STATUS_ACCEPTED,
            'type' => ClientProjectQuotation::TYPE_QUOTATION,
            'labour' => true,
            'material' => true,
            'pdf_fold_version' => PdfFoldVersion::CURRENT,
            'quotation_number' => 'QUO-NOTE-'.str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT),
            'items' => [
                ['description' => 'Renovation work', 'amount' => 1000, 'apply_hst' => true],
            ],
        ]);

        $installment = $project->installments()->create([
            'sort_order' => 1,
            'label' => 'Day before work begins',
            'percentage' => 30,
            'amount' => 300,
            'is_paid' => false,
        ]);

        $invoice = ClientProjectInvoice::factory()->for($project, 'project')->create([
            'installment_number' => 1,
            'installment_description' => 'Day before work begins',
            'items' => [
                ['description' => 'Day before work begins', 'amount' => 300, 'type' => ClientProjectInvoice::LINE_TYPE_INSTALLMENT],
            ],
            'subtotal' => 300,
            'hst' => 39,
            'total' => 339,
            'due_on' => '2026-12-15',
        ]);

        return [$project, $installment, $invoice];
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
}
