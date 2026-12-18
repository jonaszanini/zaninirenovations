<?php

namespace Tests\Feature\Admin;

use App\Models\ClientProject;
use App\Models\ClientProjectInvoice;
use App\Models\FenceQuotation;
use App\Services\AdminDashboardService;
use Tests\IntegrationTestCase;
use Tests\Support\ActsAsAdmin;

class DashboardActionFirstLayoutTest extends IntegrationTestCase
{
    use ActsAsAdmin;

    public function test_dashboard_uses_action_first_structure(): void
    {
        $this->actingAsAdmin();

        $overdueProject = ClientProject::factory()->create([
            'name' => 'Overdue Kitchen Reno',
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'total_amount' => 8000,
            'end_date' => now()->subDays(3)->toDateString(),
        ]);
        $overdueInvoice = ClientProjectInvoice::factory()->sent()->create([
            'client_project_id' => $overdueProject->id,
            'invoice_number' => 'INV-OVERDUE-001',
            'due_on' => now()->subDays(5)->toDateString(),
            'subtotal' => 1000.00,
            'hst' => 130.00,
            'total' => 1130.00,
        ]);

        ClientProject::factory()->create([
            'name' => 'Chase Deck Quote',
            'client_name' => 'Pat Followup',
            'status' => ClientProject::STATUS_QUOTE_SENT,
            'total_amount' => 4000,
        ]);

        ClientProject::factory()->create([
            'name' => 'Soon Start Patio',
            'status' => ClientProject::STATUS_SCHEDULED,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(20)->toDateString(),
        ]);

        FenceQuotation::query()->create([
            'quote_number' => 'FQ-CHASE-1',
            'client_name' => 'Fence Lead',
            'sides' => [['length_ft' => 20]],
            'calculation' => ['materials' => []],
            'grand_total' => 3210.50,
        ]);

        $response = $this->get(route('admin.dashboard', ['refresh' => 1]));

        $response->assertOk();
        $response->assertSeeInOrder([
            'Outstanding receivables',
            'Cash this month',
            'Overdue',
            'Active projects',
            'Do today',
            'Overdue invoices',
            'Attention',
            'Pipeline / follow-up',
            'Who to chase',
            'Upcoming (30 days)',
            'Finance glance',
            'Profit projection, next 6 months',
            'Gross margin (YTD)',
            'Quick actions',
            'Project status overview',
            'Recent activity',
        ]);
        $response->assertDontSee('Avg project value');
        $response->assertSee('INV-OVERDUE-001');
        $response->assertSee('Remind');
        $response->assertSee('CA$1,130.00');
        $response->assertSee('Overdue Kitchen Reno');
        $response->assertSee('Chase Deck Quote');
        $response->assertSee('Pat Followup');
        $response->assertSee('Soon Start Patio');
        $response->assertSee('FQ-CHASE-1');
        $response->assertSee('Fence Lead');
        $response->assertSee('id="dash-finance-glance"', false);
        $response->assertSee('id="dash-chart-projection"', false);
        $response->assertSee('id="dash-chart-ytd"', false);
        $response->assertDontSee('<details class="dash-panel dash-finance-glance" id="dash-finance-glance" open', false);
        $response->assertSee('data-dash-dismiss-alert', false);
        $html = $response->getContent();
        $this->assertStringContainsString('fa-tachometer dash-title-icon', $html);
        $this->assertStringContainsString('fa-credit-card dash-title-icon', $html);
        $this->assertStringContainsString('fa-usd dash-title-icon', $html);
        $this->assertStringContainsString('fa-exclamation-circle dash-title-icon', $html);
        $this->assertStringContainsString('fa-briefcase dash-title-icon', $html);
        $this->assertStringContainsString('fa-check-square-o dash-title-icon', $html);
        $this->assertStringContainsString('fa-file-text-o dash-title-icon', $html);
        $this->assertStringContainsString('fa-exclamation-triangle dash-title-icon', $html);
        $this->assertStringContainsString('fa-line-chart dash-title-icon', $html);
        $this->assertStringContainsString('fa-filter dash-title-icon', $html);
        $this->assertStringContainsString('fa-phone dash-title-icon', $html);
        $this->assertStringContainsString('fa-file-text dash-title-icon', $html);
        $this->assertStringContainsString('fa-calendar dash-title-icon', $html);
        $this->assertStringContainsString('dash-stat-label__copy', $html);
        $this->assertStringContainsString('dash-compact-row', $html);
        $this->assertStringContainsString('dash-row-pill', $html);
        $this->assertStringContainsString('dash-compact-row__client', $html);
        $this->assertStringContainsString('Quote Sent', $html);
        $this->assertStringNotContainsString('dash-attention-meta">—', $html);
        preg_match_all('/<li class="dash-compact-row">[\s\S]*?<\/li>/', $html, $compactRows);
        $this->assertNotEmpty($compactRows[0], 'Rendered dashboard must include compact rows');
        foreach ($compactRows[0] as $rowHtml) {
            $this->assertStringNotContainsString('—', $rowHtml);
            $this->assertStringNotContainsString(' – ', $rowHtml);
        }
        $this->assertStringContainsString('dash-overdue-item__actions', $html);
        $this->assertStringContainsString('dash-remind-pause', $html);
        $this->assertStringContainsString('aria-label="Pause daily reminders"', $html);
        $this->assertStringContainsString('fa-pause', $html);
        $this->assertStringContainsString(
            route('admin.client-projects.invoices.reminders.toggle', [$overdueProject, $overdueInvoice]),
            $html
        );
        $this->assertSame(1, preg_match('/<button[^>]*class="[^"]*dash-remind-pause[^"]*"[^>]*>([\s\S]*?)<\/button>/', $html, $pauseBtnMatch));
        $this->assertSame('', trim(strip_tags($pauseBtnMatch[1])));
        $this->assertLessThan(
            strpos($html, 'class="dash-remind"'),
            strpos($html, 'dash-remind-pause')
        );
        $this->assertStringContainsString('Refresh data', $html);
        $this->assertMatchesRegularExpression('/href="[^"]*refresh=1[^"]*"/', $html);
    }

    public function test_dashboard_overdue_invoice_can_pause_and_resume_daily_reminders(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'name' => 'Dashboard Pause Project',
            'status' => ClientProject::STATUS_IN_PROGRESS,
        ]);
        $invoice = ClientProjectInvoice::factory()->sent()->create([
            'client_project_id' => $project->id,
            'invoice_number' => 'INV-DASH-PAUSE-1',
            'due_on' => now()->subDays(4)->toDateString(),
            'subtotal' => 1000.00,
            'hst' => 130.00,
            'total' => 1130.00,
        ]);

        // Warm the dashboard cache first to confirm toggling invalidates/bypasses stale state.
        $this->get(route('admin.dashboard', ['refresh' => 1]))->assertOk();

        $this->from(route('admin.dashboard'))
            ->post(route('admin.client-projects.invoices.reminders.toggle', [$project, $invoice]), [
                'return_to' => 'dashboard',
            ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('success')
            ->assertSessionMissing('error');

        $this->assertTrue($invoice->fresh()->dailyRemindersPaused());

        $pausedHtml = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('dash-remind-pause--paused', $pausedHtml);
        $this->assertStringContainsString('fa-play', $pausedHtml);
        $this->assertStringContainsString('aria-label="Resume daily reminders"', $pausedHtml);

        $this->from(route('admin.dashboard'))
            ->post(route('admin.client-projects.invoices.reminders.toggle', [$project, $invoice]), [
                'return_to' => 'dashboard',
            ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('success')
            ->assertSessionMissing('error');

        $this->assertFalse($invoice->fresh()->dailyRemindersPaused());

        $resumedHtml = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('fa-pause', $resumedHtml);
        $this->assertStringContainsString('aria-label="Pause daily reminders"', $resumedHtml);
        $this->assertStringNotContainsString('dash-remind-pause--paused', $resumedHtml);
    }

    public function test_dashboard_payload_includes_overdue_total_and_chase_rows(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'name' => 'Late Invoice Job',
            'status' => ClientProject::STATUS_IN_PROGRESS,
        ]);
        ClientProjectInvoice::factory()->sent()->create([
            'client_project_id' => $project->id,
            'due_on' => now()->subDays(2)->toDateString(),
            'total' => 2260.00,
        ]);
        ClientProject::factory()->create([
            'name' => 'Open Quote Job',
            'status' => ClientProject::STATUS_QUOTE_PENDING,
        ]);

        $payload = app(AdminDashboardService::class)->build(true);

        $this->assertSame(1, $payload['cards']['overdue_invoice_count']);
        $this->assertEquals(2260.00, $payload['cards']['overdue_invoice_total']);
        $this->assertArrayHasKey('average_project_value', $payload['cards']);
        $this->assertArrayHasKey('gross_margin_ytd_pct', $payload['cards']);
        $this->assertNotEmpty($payload['pipeline']['open_quotation_rows']);
        $this->assertSame('Open Quote Job', $payload['pipeline']['open_quotation_rows'][0]['name']);
        $this->assertSame(
            'Based on scheduled payment plans and invoice due dates, actuals may vary.',
            $payload['projection']['disclaimer']
        );
        $this->assertStringNotContainsString('—', $payload['projection']['disclaimer']);
        $this->assertStringNotContainsString('–', $payload['projection']['disclaimer']);
    }

    public function test_upcoming_next_payment_uses_commas(): void
    {
        $hourly = ClientProject::factory()->create([
            'name' => 'Hourly Next Payment',
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'billing_type' => ClientProject::BILLING_HOURLY,
            'start_date' => now()->addDays(4)->toDateString(),
        ]);
        $invoice = ClientProjectInvoice::factory()->sent()->create([
            'client_project_id' => $hourly->id,
            'invoice_number' => 'INV-NEXT-100',
            'due_on' => now()->addDays(10)->toDateString(),
            'subtotal' => 200.00,
            'hst' => 26.00,
            'total' => 226.00,
        ]);

        $fixed = ClientProject::factory()->create([
            'name' => 'Fixed Next Payment',
            'status' => ClientProject::STATUS_IN_PROGRESS,
            'start_date' => now()->addDays(5)->toDateString(),
        ]);
        $installment = $fixed->installments()->create([
            'sort_order' => 0,
            'label' => 'On completion',
            'percentage' => 100,
            'amount' => 500,
            'is_paid' => false,
        ]);

        $payload = app(AdminDashboardService::class)->build(true);
        $byProject = collect($payload['upcoming'])->keyBy('project_id');

        $hourlySummary = $byProject[$hourly->id]['next_payment'];
        $this->assertSame(
            'Invoice '.$invoice->invoice_number.', '.ClientProject::formatMoney(226.00).' due '.$invoice->fresh()->dueOnLabel(),
            $hourlySummary
        );
        $this->assertStringNotContainsString('—', $hourlySummary);
        $this->assertStringNotContainsString(' - ', $hourlySummary);

        $fixedSummary = $byProject[$fixed->id]['next_payment'];
        $this->assertSame(
            ClientProject::formatMoney($installment->effectiveTotal()).', On completion',
            $fixedSummary
        );
        $this->assertStringNotContainsString('—', $fixedSummary);
        $this->assertStringNotContainsString(' - ', $fixedSummary);
    }
}
