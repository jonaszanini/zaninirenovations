<?php

namespace Tests\Feature\Invoices;

use App\Models\ClientProject;
use App\Models\ClientProjectInstallment;
use App\Models\ClientProjectInvoice;
use App\Models\EtransferNotice;
use Illuminate\Support\Facades\Storage;
use Tests\IntegrationTestCase;
use Tests\Support\ActsAsAdmin;

class DraftInvoiceMarkPaidTest extends IntegrationTestCase
{
    use ActsAsAdmin;

    public function test_draft_invoice_cannot_be_marked_paid(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        $project = $this->project();
        $invoice = $this->invoice($project, [
            'invoice_number' => 'INV-2026-0266',
            'status' => ClientProjectInvoice::STATUS_DRAFT,
            'sent_at' => null,
        ]);

        $this->assertFalse($invoice->hasBeenIssued());

        $this->from(route('admin.client-projects.show', $project).'#invoice')
            ->post(route('admin.client-projects.invoices.mark-paid', [$project, $invoice]), $this->paidPayload($invoice))
            ->assertRedirect()
            ->assertSessionHas('error', 'Send the invoice first. Draft invoices cannot be marked paid.');

        $invoice->refresh();
        $this->assertTrue($invoice->isDraft());
        $this->assertNull($invoice->paid_at);
        $this->assertNull($invoice->paid_amount);
        $this->assertNull($invoice->payment_method);
        $this->assertNull($invoice->payment_reference);
        $this->assertNull($invoice->receipt_pdf_path);
    }

    public function test_sent_invoice_can_still_be_marked_paid(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        $project = $this->project();
        $invoice = $this->invoice($project, [
            'invoice_number' => 'INV-2026-0265',
            'status' => ClientProjectInvoice::STATUS_SENT,
            'sent_at' => now(),
        ]);

        $this->post(route('admin.client-projects.invoices.mark-paid', [$project, $invoice]), $this->paidPayload($invoice))
            ->assertRedirect()
            ->assertSessionHas('success');

        $invoice->refresh();
        $this->assertTrue($invoice->isPaid());
        $this->assertSame(ClientProjectInvoice::PAYMENT_METHOD_CASH, $invoice->payment_method);
        $this->assertNotNull($invoice->receipt_pdf_path);
        Storage::disk('local')->assertExists($invoice->receipt_pdf_path);
    }

    public function test_mark_as_sent_without_email_can_be_marked_paid(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        $project = $this->project();
        $invoice = $this->invoice($project, [
            'invoice_number' => 'INV-2026-0270',
            'status' => ClientProjectInvoice::STATUS_SENT,
            'sent_at' => null,
        ]);

        $this->assertTrue($invoice->hasBeenIssued());
        $this->assertNull($invoice->sent_at);

        $this->post(route('admin.client-projects.invoices.mark-paid', [$project, $invoice]), $this->paidPayload($invoice))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue($invoice->fresh()->isPaid());
    }

    public function test_draft_with_sent_at_can_be_marked_paid(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        $project = $this->project();
        $invoice = $this->invoice($project, [
            'invoice_number' => 'INV-2026-0271',
            'status' => ClientProjectInvoice::STATUS_DRAFT,
            'sent_at' => now(),
        ]);

        $this->assertTrue($invoice->hasBeenIssued());

        $this->post(route('admin.client-projects.invoices.mark-paid', [$project, $invoice]), $this->paidPayload($invoice))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue($invoice->fresh()->isPaid());
    }

    public function test_invoice_tab_disables_mark_paid_until_the_invoice_is_issued(): void
    {
        $this->actingAsAdmin();
        $project = $this->project();

        ClientProjectInstallment::query()->create([
            'client_project_id' => $project->id,
            'sort_order' => 0,
            'label' => 'On signing',
            'percentage' => 50,
            'amount' => 1000,
            'is_paid' => false,
        ]);
        $second = ClientProjectInstallment::query()->create([
            'client_project_id' => $project->id,
            'sort_order' => 1,
            'label' => 'Day before work begins',
            'percentage' => 50,
            'amount' => 1000,
            'is_paid' => false,
        ]);

        $sent = $this->invoice($project, [
            'installment_number' => 1,
            'installment_description' => 'On signing',
            'invoice_number' => 'INV-2026-0265',
            'status' => ClientProjectInvoice::STATUS_SENT,
            'sent_at' => now(),
        ]);
        $draft = $this->invoice($project, [
            'installment_number' => 2,
            'installment_description' => 'Day before work begins',
            'invoice_number' => 'INV-2026-0266',
            'status' => ClientProjectInvoice::STATUS_DRAFT,
            'sent_at' => null,
        ]);
        $manual = $this->invoice($project, [
            'installment_number' => null,
            'installment_description' => 'Extra materials',
            'invoice_number' => 'INV-2026-0267',
            'status' => ClientProjectInvoice::STATUS_DRAFT,
            'sent_at' => null,
        ]);

        $html = $this->get(route('admin.client-projects.show', $project))
            ->assertOk()
            ->assertSee('INV-2026-0266', false)
            ->assertSee('INV-2026-0265', false)
            ->assertSee('Day before work begins', false)
            ->assertSee('Send the invoice first', false)
            ->getContent();

        $draftUrl = route('admin.client-projects.invoices.mark-paid', [$project, $draft]);
        $manualUrl = route('admin.client-projects.invoices.mark-paid', [$project, $manual]);
        $sentUrl = route('admin.client-projects.invoices.mark-paid', [$project, $sent]);

        $this->assertStringNotContainsString($draftUrl, $html);
        $this->assertStringNotContainsString($manualUrl, $html);
        $this->assertStringContainsString('aria-disabled="true"', $html);
        $this->assertStringContainsString('title="Send the invoice first"', $html);

        $this->assertMatchesRegularExpression(
            '/<button(?![^>]*\bdisabled\b)[^>]*data-cp-markpaid-url="'.preg_quote($sentUrl, '/').'"/',
            $html
        );
        $this->assertStringContainsString('data-cp-markpaid-fragment="financials"', $html);

        foreach ([$draft, $manual] as $invoice) {
            $this->assertStringContainsString(route('admin.client-projects.invoices.edit', [$project, $invoice]), $html);
            $this->assertStringContainsString(route('admin.client-projects.invoices.pdf', [$project, $invoice]), $html);
            $this->assertStringContainsString(route('admin.client-projects.invoices.send', [$project, $invoice]), $html);
            $this->assertStringContainsString(route('admin.client-projects.invoices.destroy', [$project, $invoice]), $html);
        }

        $this->from(route('admin.client-projects.show', $project))
            ->post(route('admin.client-projects.installments.toggle-paid', [$project, $second]), [
                'is_paid' => '1',
                'paid_on' => now()->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Send the invoice first. Draft invoices cannot be marked paid.');

        $this->assertTrue($draft->fresh()->isDraft());
        $this->assertFalse((bool) $second->fresh()->is_paid);
    }

    public function test_cancelled_project_invoice_actions_stay_without_mark_paid(): void
    {
        $this->actingAsAdmin();
        $project = $this->project(['status' => ClientProject::STATUS_CANCELLED]);
        $draft = $this->invoice($project, [
            'invoice_number' => 'INV-2026-0290',
            'status' => ClientProjectInvoice::STATUS_DRAFT,
            'sent_at' => null,
        ]);

        $html = $this->get(route('admin.client-projects.show', $project))->assertOk()->getContent();

        $this->assertStringNotContainsString(
            route('admin.client-projects.invoices.mark-paid', [$project, $draft]),
            $html
        );
        $this->assertStringNotContainsString('Send the invoice first', $html);
        $this->assertStringContainsString(route('admin.client-projects.invoices.pdf', [$project, $draft]), $html);
        $this->assertStringContainsString(route('admin.client-projects.invoices.destroy', [$project, $draft]), $html);
    }

    public function test_etransfer_cannot_record_payment_on_a_draft_invoice(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        $project = $this->project();
        $draft = $this->invoice($project, [
            'invoice_number' => 'INV-2026-0266',
            'status' => ClientProjectInvoice::STATUS_DRAFT,
            'sent_at' => null,
        ]);
        $other = $this->project([
            'client_name' => 'Other Person',
            'client_email' => 'other@example.test',
            'client_phone' => '4165550199',
        ]);
        $sent = $this->invoice($other, [
            'invoice_number' => 'INV-2026-0265',
            'installment_description' => 'Sent invoice',
            'status' => ClientProjectInvoice::STATUS_SENT,
            'sent_at' => now(),
            'subtotal' => 40,
            'hst' => 5.20,
            'total' => 45.20,
            'items' => [
                ['description' => 'Sent invoice', 'amount' => 40.00, 'line_kind' => ClientProjectInvoice::LINE_KIND_LABOUR],
            ],
        ]);
        $notice = EtransferNotice::factory()->create([
            'sender_name' => 'Alex Rivera',
            'sender_email' => 'alex@example.com',
            'amount' => $draft->total,
            'message' => 'INV-2026-0266',
            'reference_number' => 'CADRAFT0266',
        ]);

        $this->from(route('admin.financials.etransfers'))
            ->post(route('admin.financials.etransfers.record', $notice), [
                'invoice_id' => $draft->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Send the invoice first. Draft invoices cannot be marked paid.');

        $this->assertTrue($draft->fresh()->isDraft());
        $this->assertNull($draft->fresh()->paid_at);
        $this->assertTrue($notice->fresh()->isPending());
        $this->assertNull($notice->fresh()->invoice_id);

        $html = $this->get(route('admin.financials.etransfers'))
            ->assertOk()
            ->assertSee('INV-2026-0266', false)
            ->assertSee('Draft invoice', false)
            ->assertSee('Send the invoice first', false)
            ->assertSee('aria-label="About Send the invoice first"', false)
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/<button[^>]*\bdisabled\b[^>]*aria-disabled="true"[^>]*>\s*Record payment/s',
            $html
        );
        $this->assertStringContainsString('title="Send the invoice first"', $html);

        $draftSearch = $this->get(route('admin.financials.etransfers.invoices.search', ['q' => 'INV-2026-0266']))
            ->assertOk()
            ->json();
        $this->assertSame([], $draftSearch);

        $sentSearch = $this->get(route('admin.financials.etransfers.invoices.search', ['q' => 'INV-2026-0265']))
            ->assertOk()
            ->json();
        $this->assertNotEmpty($sentSearch);
        $this->assertSame($sent->id, $sentSearch[0]['id']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function project(array $overrides = []): ClientProject
    {
        return ClientProject::factory()->create(array_merge([
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_FIXED,
            'client_name' => 'Alex Rivera',
            'client_email' => 'alex@example.com',
            'client_phone' => '4165550100',
            'payment_plan' => 2,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(ClientProject $project, array $overrides): ClientProjectInvoice
    {
        return ClientProjectInvoice::factory()->for($project, 'project')->create(array_merge([
            'installment_number' => null,
            'installment_description' => 'Day before work begins',
            'items' => [
                ['description' => 'Day before work begins', 'amount' => 1000.00, 'line_kind' => ClientProjectInvoice::LINE_KIND_LABOUR],
            ],
            'subtotal' => 1000,
            'hst' => 130,
            'total' => 1130,
            'due_on' => now()->addDays(7)->toDateString(),
            'status' => ClientProjectInvoice::STATUS_DRAFT,
            'sent_at' => null,
        ], $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private function paidPayload(ClientProjectInvoice $invoice): array
    {
        return [
            'paid_on' => '2026-11-25',
            'paid_amount' => $invoice->total,
            'payment_method' => ClientProjectInvoice::PAYMENT_METHOD_CASH,
            'payment_reference' => 'CASH1',
            'also_email_receipt' => '0',
            'also_sms_receipt' => '0',
        ];
    }
}
