<?php

namespace Tests\Feature\Admin;

use App\Mail\ClientProjectInvoiceClient;
use App\Mail\ClientProjectInvoiceReceiptClient;
use App\Mail\ClientProjectInvoiceRefundClient;
use App\Mail\ClientProjectInvoiceReminderClient;
use App\Mail\ClientProjectScheduleDatesClient;
use App\Models\Client;
use App\Models\ClientCommunicationLog;
use App\Models\ClientProject;
use App\Models\ClientProjectInvoice;
use App\Models\EtransferNotice;
use App\Services\ClientProjectStatusService;
use App\Services\Etransfer\EtransferInvoiceMatcher;
use App\Services\Invoice\InvoicePdfService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\IntegrationTestCase;
use Tests\Support\ActsAsAdmin;

class ClientProjectContactAndBillingEmailTest extends IntegrationTestCase
{
    use ActsAsAdmin;

    public function test_client_directory_saves_displays_and_searches_contact_person_and_billing_email(): void
    {
        $this->actingAsAdmin();

        $this->get(route('admin.clients.create'))
            ->assertOk()
            ->assertSee('name="contact_name"', false)
            ->assertSee('name="billing_email"', false)
            ->assertSee('aria-label="About Contact person"', false)
            ->assertSee('aria-label="About Billing email"', false);

        $this->post(route('admin.clients.store'), [
            'name' => 'CCC491',
            'contact_name' => 'Maria Silva',
            'email' => 'building@ccc491.ca',
            'email_secondary' => 'super@ccc491.ca',
            'billing_email' => 'ap@ccc491.ca',
            'phone' => '(613) 555-0191',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $client = Client::query()->where('name', 'CCC491')->firstOrFail();
        $this->assertSame('Maria Silva', $client->contact_name);
        $this->assertSame('ap@ccc491.ca', $client->billing_email);

        $this->get(route('admin.clients.edit', $client))
            ->assertOk()
            ->assertSee('name="contact_name"', false)
            ->assertSee('name="billing_email"', false)
            ->assertSee('aria-label="About Contact person"', false)
            ->assertSee('aria-label="About Billing email"', false);

        $this->get(route('admin.clients.show', $client))
            ->assertOk()
            ->assertSee('Contact person')
            ->assertSee('Maria Silva')
            ->assertSee('Billing email')
            ->assertSee('ap@ccc491.ca')
            ->assertSee('aria-label="Copy billing email"', false);

        $this->get(route('admin.clients.index', ['q' => 'Maria Silva']))
            ->assertOk()
            ->assertSee('CCC491')
            ->assertSee('Contact: Maria Silva')
            ->assertSee('aria-label="Copy billing email"', false);

        $this->get(route('admin.clients.index', ['q' => 'ap@ccc491.ca']))
            ->assertOk()
            ->assertSee('CCC491');

        $this->getJson(route('admin.clients.search', ['id' => $client->id]))
            ->assertOk()
            ->assertJsonFragment([
                'name' => 'CCC491',
                'contact_name' => 'Maria Silva',
                'billing_email' => 'ap@ccc491.ca',
            ]);

        $this->getJson(route('admin.clients.search', ['q' => 'Maria']))
            ->assertOk()
            ->assertJsonFragment([
                'name' => 'CCC491',
                'contact_name' => 'Maria Silva',
                'billing_email' => 'ap@ccc491.ca',
            ]);
    }

    public function test_project_directory_hydration_sync_clear_partial_update_and_completed_snapshot(): void
    {
        Mail::fake();
        $this->actingAsAdmin();

        $client = Client::query()->create([
            'name' => 'CCC491',
            'contact_name' => 'Maria Silva',
            'email' => 'building@ccc491.ca',
            'email_secondary' => 'super@ccc491.ca',
            'billing_email' => 'ap@ccc491.ca',
            'phone' => '6135550191',
        ]);

        $this->get(route('admin.client-projects.create'))
            ->assertOk()
            ->assertSee('name="client_contact_name"', false)
            ->assertSee('name="client_billing_email"', false)
            ->assertSee('aria-label="About Contact person"', false)
            ->assertSee('aria-label="About Billing email"', false);

        $this->post(route('admin.client-projects.store'), [
            'name' => 'Lobby Tile Repair',
            'contacted_via' => ClientProject::CONTACTED_VIA_EMAIL,
            'client_id' => $client->id,
            'client_name' => '',
            'client_contact_name' => '',
            'client_email' => '',
            'client_billing_email' => '',
            'billing_type' => ClientProject::BILLING_FIXED,
            'send_client_email' => '0',
            'sync_client_directory' => '1',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $project = ClientProject::query()->latest('id')->firstOrFail();
        $this->assertSame('Maria Silva', $project->client_contact_name);
        $this->assertSame('ap@ccc491.ca', $project->client_billing_email);

        $this->get(route('admin.client-projects.edit', $project))
            ->assertOk()
            ->assertSee('name="client_contact_name"', false)
            ->assertSee('name="client_billing_email"', false)
            ->assertSee('aria-label="About Contact person"', false)
            ->assertSee('aria-label="About Billing email"', false);

        $this->get(route('admin.client-projects.show', $project))
            ->assertOk()
            ->assertSee('Maria Silva')
            ->assertSee('ap@ccc491.ca')
            ->assertSee('<dt>Contact</dt><dd>Maria Silva</dd>', false)
            ->assertSee('<dt>Billing email</dt><dd>ap@ccc491.ca</dd>', false);

        // Update with sync_client_directory=0 keeps change project-only.
        $this->put(route('admin.client-projects.update', $project), [
            'name' => 'Lobby Tile Repair',
            'contacted_via' => ClientProject::CONTACTED_VIA_EMAIL,
            'client_id' => $client->id,
            'client_name' => 'CCC491',
            'client_contact_name' => 'Site Lead',
            'client_email' => 'building@ccc491.ca',
            'client_billing_email' => 'project-billing@ccc491.ca',
            'billing_type' => ClientProject::BILLING_FIXED,
            'sync_client_directory' => '0',
        ])->assertSessionHasNoErrors();

        $project->refresh();
        $client->refresh();
        $this->assertSame('Site Lead', $project->client_contact_name);
        $this->assertSame('project-billing@ccc491.ca', $project->client_billing_email);
        $this->assertSame('Maria Silva', $client->contact_name);
        $this->assertSame('ap@ccc491.ca', $client->billing_email);

        // Partial inline update (notes only, omitting client_id and optional fields) preserves contact & billing email.
        $this->put(route('admin.client-projects.update', $project), [
            'name' => 'Lobby Tile Repair',
            'client_name' => 'CCC491',
            'notes' => 'Gate code 1234',
        ])->assertSessionHasNoErrors();

        $project->refresh();
        $this->assertSame('Site Lead', $project->client_contact_name);
        $this->assertSame('project-billing@ccc491.ca', $project->client_billing_email);

        // Update with sync_client_directory=1 writes contact & billing email back to Client directory.
        $this->put(route('admin.client-projects.update', $project), [
            'name' => 'Lobby Tile Repair',
            'contacted_via' => ClientProject::CONTACTED_VIA_EMAIL,
            'client_id' => $client->id,
            'client_name' => 'CCC491',
            'client_contact_name' => 'Updated Contact',
            'client_email' => 'building@ccc491.ca',
            'client_billing_email' => 'finance@ccc491.ca',
            'billing_type' => ClientProject::BILLING_FIXED,
            'sync_client_directory' => '1',
        ])->assertSessionHasNoErrors();

        $project->refresh();
        $client->refresh();
        $this->assertSame('Updated Contact', $client->contact_name);
        $this->assertSame('finance@ccc491.ca', $client->billing_email);

        // Completing captures frozen snapshot so later directory edits do not change completed project.
        $completed = app(ClientProjectStatusService::class)->transition(
            $project,
            ClientProject::STATUS_COMPLETED
        );
        $this->assertSame('Updated Contact', $completed->client_snapshot['client_contact_name'] ?? null);
        $this->assertSame('finance@ccc491.ca', $completed->client_snapshot['client_billing_email'] ?? null);

        $client->update([
            'contact_name' => 'New Manager',
            'billing_email' => 'new-ap@ccc491.ca',
        ]);
        $completed->refresh();
        $this->assertSame('Updated Contact', $completed->client_contact_name);
        $this->assertSame('finance@ccc491.ca', $completed->client_billing_email);

        // Clearing optional contact & billing email on an active project stores null instead of re-hydrating.
        $activeProject = ClientProject::factory()->create([
            'client_id' => $client->id,
            'client_name' => 'CCC491',
            'client_contact_name' => 'New Manager',
            'client_billing_email' => 'new-ap@ccc491.ca',
            'status' => ClientProject::STATUS_QUOTE_PENDING,
        ]);

        $this->put(route('admin.client-projects.update', $activeProject), [
            'name' => $activeProject->name,
            'contacted_via' => ClientProject::CONTACTED_VIA_EMAIL,
            'client_id' => $client->id,
            'client_name' => 'CCC491',
            'client_contact_name' => '',
            'client_billing_email' => '',
            'billing_type' => ClientProject::BILLING_FIXED,
            'sync_client_directory' => '0',
        ])->assertSessionHasNoErrors();

        $activeProject->refresh();
        $this->assertNull($activeProject->getRawOriginal('client_contact_name'));
        $this->assertNull($activeProject->getRawOriginal('client_billing_email'));

        $this->get(route('admin.client-projects.show', $activeProject))
            ->assertOk()
            ->assertDontSee('<dt>Contact</dt>', false)
            ->assertDontSee('<dt>Billing email</dt>', false);
    }

    public function test_project_list_global_search_and_etransfer_matcher_use_contact_person_and_billing_email(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'name' => 'Garage Ramp Concrete',
            'client_name' => 'CCC491',
            'client_contact_name' => 'Superintendent Carlos',
            'client_email' => 'board@ccc491.ca',
            'client_billing_email' => 'payables@ccc491.ca',
            'status' => ClientProject::STATUS_IN_PROGRESS,
        ]);

        $invoice = ClientProjectInvoice::factory()->for($project, 'project')->sent()->create([
            'invoice_number' => 'INV-2026-4910',
            'subtotal' => 500.00,
            'hst' => 65.00,
            'total' => 565.00,
        ]);

        $this->get(route('admin.client-projects.index', ['q' => 'Carlos']))
            ->assertOk()
            ->assertSee('Garage Ramp Concrete');

        $this->get(route('admin.client-projects.index', ['q' => 'payables@ccc491.ca']))
            ->assertOk()
            ->assertSee('Garage Ramp Concrete');

        $this->getJson(route('admin.search.api', ['q' => 'Carlos']))
            ->assertOk()
            ->assertJsonFragment(['title' => 'Garage Ramp Concrete']);

        $this->getJson(route('admin.search.api', ['q' => 'payables@ccc491.ca']))
            ->assertOk()
            ->assertJsonFragment(['title' => 'Garage Ramp Concrete']);

        $notice = EtransferNotice::factory()->create([
            'sender_name' => 'Superintendent Carlos',
            'sender_email' => 'payables@ccc491.ca',
            'amount' => 565.00,
            'message' => 'Payment',
        ]);

        $suggestion = app(EtransferInvoiceMatcher::class)->suggest($notice);
        $this->assertNotNull($suggestion['best']);
        $this->assertSame($invoice->id, $suggestion['best']['invoice_id']);
        $this->assertContains('Sender email', $suggestion['best']['reasons']);
        $this->assertContains('Name similar', $suggestion['best']['reasons']);
    }

    public function test_billing_email_exclusively_receives_invoices_receipts_refunds_and_reminders_while_operational_emails_use_primary_and_cc(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAsAdmin();
        $this->mockPdf('%PDF-billing-route');

        Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'America/Toronto'));

        try {
            $project = ClientProject::factory()->create([
                'name' => 'CCC491 Roof Door',
                'client_name' => 'CCC491',
                'client_contact_name' => 'Maria Silva',
                'client_email' => 'building@ccc491.ca',
                'client_email_secondary' => 'super@ccc491.ca',
                'client_billing_email' => 'ap@ccc491.ca',
                'client_phone' => '6135550191',
                'client_address' => '491 Main St, Ottawa, ON',
                'status' => ClientProject::STATUS_IN_PROGRESS,
                'start_date' => '2026-12-15',
                'end_date' => '2026-12-18',
            ]);

            $invoice = ClientProjectInvoice::factory()->for($project, 'project')->create([
                'invoice_number' => 'INV-2026-8801',
                'due_on' => '2026-12-01',
                'items' => [
                    ['description' => 'Door repair', 'amount' => 1000.00],
                ],
                'subtotal' => 1000.00,
                'hst' => 130.00,
                'total' => 1130.00,
            ]);

            // 1. Send invoice -> ONLY billing_email, NO cc.
            $this->post(route('admin.client-projects.invoices.send', [$project, $invoice]))
                ->assertRedirect()
                ->assertSessionHas('success');

            Mail::assertSent(ClientProjectInvoiceClient::class, function (ClientProjectInvoiceClient $mail) {
                $mail->build();
                $html = view($mail->view, $mail->viewData)->render();

                return $mail->hasTo('ap@ccc491.ca')
                    && ! $mail->hasTo('building@ccc491.ca')
                    && empty($mail->cc)
                    && str_contains($html, 'Hi CCC491,');
            });

            $this->assertDatabaseHas('client_communication_logs', [
                'client_project_id' => $project->id,
                'reason' => ClientCommunicationLog::REASON_INVOICE_SENT,
                'recipient' => 'ap@ccc491.ca',
                'cc' => null,
            ]);

            // 2. Manual reminder & daily past-due reminder -> ONLY billing_email, NO cc.
            $invoice->refresh();
            Storage::disk('local')->put($invoice->invoice_pdf_path, '%PDF-stored');

            $this->post(route('admin.client-projects.invoices.reminder', [$project, $invoice]))
                ->assertRedirect()
                ->assertSessionHas('success');

            $this->artisan('client-projects:send-past-due-invoice-reminders')->assertSuccessful();

            Mail::assertSent(ClientProjectInvoiceReminderClient::class, 2);
            Mail::assertSent(ClientProjectInvoiceReminderClient::class, function (ClientProjectInvoiceReminderClient $mail) {
                return $mail->hasTo('ap@ccc491.ca')
                    && ! $mail->hasTo('building@ccc491.ca')
                    && empty($mail->cc);
            });

            // 3. Mark paid receipt -> ONLY billing_email, NO cc.
            $this->post(route('admin.client-projects.invoices.mark-paid', [$project, $invoice]), [
                'paid_on' => '2026-12-12',
                'paid_amount' => '1130.00',
                'payment_method' => ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER,
                'also_email_receipt' => '1',
                'also_sms_receipt' => '0',
            ])->assertRedirect();

            Mail::assertSent(ClientProjectInvoiceReceiptClient::class, function (ClientProjectInvoiceReceiptClient $mail) {
                return $mail->hasTo('ap@ccc491.ca')
                    && ! $mail->hasTo('building@ccc491.ca')
                    && empty($mail->cc);
            });

            // 4. Refund receipt -> ONLY billing_email, NO cc.
            $this->post(route('admin.client-projects.invoices.refund', [$project, $invoice->fresh()]), [
                'refunded_on' => '2026-12-12',
                'refund_amount' => '100.00',
                'refund_method' => ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER,
                'also_email_refund' => '1',
            ])->assertRedirect();

            Mail::assertSent(ClientProjectInvoiceRefundClient::class, function (ClientProjectInvoiceRefundClient $mail) {
                return $mail->hasTo('ap@ccc491.ca')
                    && ! $mail->hasTo('building@ccc491.ca')
                    && empty($mail->cc);
            });

            // 5. Operational email (schedule dates) STILL goes to client_email + CC secondary, NOT billing_email.
            $this->post(route('admin.client-projects.schedule-dates.send', $project))
                ->assertRedirect();

            Mail::assertSent(ClientProjectScheduleDatesClient::class, function (ClientProjectScheduleDatesClient $mail) {
                return $mail->hasTo('building@ccc491.ca')
                    && $mail->hasCc('super@ccc491.ca')
                    && ! $mail->hasTo('ap@ccc491.ca');
            });

            // 6. PDFs show billing email when set.
            $freshProject = $project->fresh();
            $freshInvoice = $invoice->fresh();
            $this->assertStringContainsString(
                'ap@ccc491.ca',
                view('admin.client_projects.invoice.pdf', ['project' => $freshProject, 'invoice' => $freshInvoice])->render()
            );
            $this->assertStringContainsString(
                'ap@ccc491.ca',
                view('admin.client_projects.invoice.receipt', ['project' => $freshProject, 'invoice' => $freshInvoice])->render()
            );
            $this->assertStringContainsString(
                'ap@ccc491.ca',
                view('admin.client_projects.invoice.refund', ['project' => $freshProject, 'invoice' => $freshInvoice])->render()
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_project_with_only_billing_email_can_send_invoices_and_receipts_and_blank_billing_falls_back_to_primary_plus_cc(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->actingAsAdmin();
        $this->mockPdf('%PDF-billing-fallback');

        // Case A: Only billing_email is set (client_email is null).
        $billingOnly = ClientProject::factory()->create([
            'name' => 'Billing Email Only Job',
            'client_name' => 'Condo Corp 99',
            'client_email' => null,
            'client_email_secondary' => null,
            'client_billing_email' => 'accounts@condo99.ca',
            'status' => ClientProject::STATUS_IN_PROGRESS,
        ]);
        $billingInvoice = ClientProjectInvoice::factory()->for($billingOnly, 'project')->create([
            'invoice_number' => 'INV-2026-9901',
            'due_on' => '2026-12-20',
            'items' => [['description' => 'Repair', 'amount' => 200.00]],
            'subtotal' => 200.00,
            'hst' => 26.00,
            'total' => 226.00,
        ]);

        $showHtml = $this->get(route('admin.client-projects.show', $billingOnly))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('accounts@condo99.ca', $showHtml);
        $this->assertStringContainsString('Email receipt to accounts@condo99.ca now', $showHtml);

        $this->post(route('admin.client-projects.invoices.send', [$billingOnly, $billingInvoice]))
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(ClientProjectInvoiceClient::class, function (ClientProjectInvoiceClient $mail) {
            return $mail->hasTo('accounts@condo99.ca') && empty($mail->cc);
        });

        // Case B: billing_email is blank -> falls back to client_email + CC client_email_secondary.
        $fallbackProject = ClientProject::factory()->create([
            'name' => 'Fallback Email Job',
            'client_name' => 'Alex Homeowner',
            'client_email' => 'alex@home.ca',
            'client_email_secondary' => 'spouse@home.ca',
            'client_billing_email' => null,
            'status' => ClientProject::STATUS_IN_PROGRESS,
        ]);
        $fallbackInvoice = ClientProjectInvoice::factory()->for($fallbackProject, 'project')->create([
            'invoice_number' => 'INV-2026-9902',
            'due_on' => '2026-12-01',
            'items' => [['description' => 'Trim work', 'amount' => 300.00]],
            'subtotal' => 300.00,
            'hst' => 39.00,
            'total' => 339.00,
        ]);

        $this->post(route('admin.client-projects.invoices.send', [$fallbackProject, $fallbackInvoice]))
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(ClientProjectInvoiceClient::class, function (ClientProjectInvoiceClient $mail) {
            return $mail->hasTo('alex@home.ca') && $mail->hasCc('spouse@home.ca');
        });

        $fallbackInvoice->refresh();
        Storage::disk('local')->put($fallbackInvoice->invoice_pdf_path, '%PDF-fallback-stored');

        $this->post(route('admin.client-projects.invoices.reminder', [$fallbackProject, $fallbackInvoice]))
            ->assertRedirect();
        Mail::assertSent(ClientProjectInvoiceReminderClient::class, function (ClientProjectInvoiceReminderClient $mail) {
            return $mail->hasTo('alex@home.ca') && $mail->hasCc('spouse@home.ca');
        });

        $this->post(route('admin.client-projects.invoices.mark-paid', [$fallbackProject, $fallbackInvoice]), [
            'paid_on' => '2026-12-12',
            'paid_amount' => '339.00',
            'payment_method' => ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER,
            'also_email_receipt' => '1',
            'also_sms_receipt' => '0',
        ])->assertRedirect();

        Mail::assertSent(ClientProjectInvoiceReceiptClient::class, function (ClientProjectInvoiceReceiptClient $mail) {
            return $mail->hasTo('alex@home.ca') && $mail->hasCc('spouse@home.ca');
        });

        $this->post(route('admin.client-projects.invoices.refund', [$fallbackProject, $fallbackInvoice->fresh()]), [
            'refunded_on' => '2026-12-12',
            'refund_amount' => '50.00',
            'refund_method' => ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER,
            'also_email_refund' => '1',
        ])->assertRedirect();

        Mail::assertSent(ClientProjectInvoiceRefundClient::class, function (ClientProjectInvoiceRefundClient $mail) {
            return $mail->hasTo('alex@home.ca') && $mail->hasCc('spouse@home.ca');
        });

        $this->assertStringContainsString(
            'alex@home.ca',
            view('admin.client_projects.invoice.pdf', ['project' => $fallbackProject->fresh(), 'invoice' => $fallbackInvoice->fresh()])->render()
        );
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
            $mock->shouldReceive('invoicePdfFilename')->andReturn('Invoice-Test.pdf');
            $mock->shouldReceive('renderReceiptPdf')->andReturn($pdf);
            $mock->shouldReceive('receiptPdfStoragePath')->andReturn('receipts/test-receipt.pdf');
            $mock->shouldReceive('receiptPdfFilename')->andReturn('Receipt-Test.pdf');
            $mock->shouldReceive('renderRefundPdf')->andReturn($pdf);
            $mock->shouldReceive('refundPdfStoragePath')->andReturn('refunds/test-refund.pdf');
            $mock->shouldReceive('refundPdfFilename')->andReturn('Refund-Test.pdf');
        });
    }
}
