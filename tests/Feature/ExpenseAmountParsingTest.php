<?php

namespace Tests\Feature;

use App\Models\ClientProject;
use App\Models\ClientProjectExpense;
use App\Models\User;
use Tests\IntegrationTestCase;
use Tests\Support\ActsAsAdmin;

class ExpenseAmountParsingTest extends IntegrationTestCase
{
    use ActsAsAdmin;

    public function test_global_expense_store_parses_grouped_amount(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_PROPOSAL_ACCEPTED,
        ]);

        $response = $this->post(route('admin.financials.expenses.store'), [
            'client_project_id' => $project->id,
            'occurred_on' => now()->toDateString(),
            'description' => 'Test expense with grouped amount',
            'amount' => '1,234.56',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'client_project_id' => $project->id,
            'description' => 'Test expense with grouped amount',
            'amount' => 1234.56,
        ]);
    }

    public function test_project_expense_store_parses_grouped_amount(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_PROPOSAL_ACCEPTED,
        ]);

        $response = $this->post(route('admin.client-projects.expenses.store', $project), [
            'occurred_on' => now()->toDateString(),
            'description' => 'Test project expense with grouped amount',
            'amount' => '1,234.56',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'client_project_id' => $project->id,
            'description' => 'Test project expense with grouped amount',
            'amount' => 1234.56,
        ]);
    }

    public function test_expense_store_accepts_plain_decimal(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_PROPOSAL_ACCEPTED,
        ]);

        $response = $this->post(route('admin.financials.expenses.store'), [
            'client_project_id' => $project->id,
            'occurred_on' => now()->toDateString(),
            'description' => 'Test expense plain decimal',
            'amount' => '567.89',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'client_project_id' => $project->id,
            'description' => 'Test expense plain decimal',
            'amount' => 567.89,
        ]);
    }

    public function test_expense_forms_render_before_tax_checkbox_unchecked_by_default(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_PROPOSAL_ACCEPTED,
        ]);
        $expense = ClientProjectExpense::factory()->create([
            'client_project_id' => $project->id,
            'amount' => 113.00,
        ]);

        $projectHtml = $this->get(route('admin.client-projects.show', $project))
            ->assertOk()
            ->assertSee('aria-label="About Before tax (+13%)"', false)
            ->getContent();

        $this->assertSame(
            1,
            preg_match('/<input\b[^>]*id="cp-expense-before-tax"[^>]*>/i', $projectHtml, $addMatch),
            'Project add expense form missing before_tax checkbox'
        );
        $this->assertStringContainsString('admin-checkbox__input', $addMatch[0]);
        $this->assertDoesNotMatchRegularExpression('/\bchecked\b/i', $addMatch[0]);

        $editId = 'cp-expense-edit-before-tax-'.$expense->id;
        $this->assertSame(
            1,
            preg_match('/<input\b[^>]*id="'.preg_quote($editId, '/').'"[^>]*>/i', $projectHtml, $editMatch),
            'Project edit expense form missing before_tax checkbox'
        );
        $this->assertStringContainsString('admin-checkbox__input', $editMatch[0]);
        $this->assertDoesNotMatchRegularExpression('/\bchecked\b/i', $editMatch[0]);

        $globalHtml = $this->get(route('admin.financials.expenses'))
            ->assertOk()
            ->assertSee('aria-label="About Before tax (+13%)"', false)
            ->getContent();

        $this->assertSame(
            1,
            preg_match('/<input\b[^>]*id="gf-expense-before-tax"[^>]*>/i', $globalHtml, $globalMatch),
            'Global quick expense form missing before_tax checkbox'
        );
        $this->assertStringContainsString('admin-checkbox__input', $globalMatch[0]);
        $this->assertDoesNotMatchRegularExpression('/\bchecked\b/i', $globalMatch[0]);
    }

    public function test_project_expense_store_applies_13_percent_only_when_before_tax_checked(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_PROPOSAL_ACCEPTED,
        ]);

        $this->post(route('admin.client-projects.expenses.store', $project), [
            'occurred_on' => now()->toDateString(),
            'description' => 'Tax included expense',
            'amount' => '100.00',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'client_project_id' => $project->id,
            'description' => 'Tax included expense',
            'amount' => 100.00,
        ]);

        $this->post(route('admin.client-projects.expenses.store', $project), [
            'occurred_on' => now()->toDateString(),
            'description' => 'Before tax expense',
            'amount' => '100.00',
            'before_tax' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'client_project_id' => $project->id,
            'description' => 'Before tax expense',
            'amount' => 113.00,
        ]);

        $this->post(route('admin.client-projects.expenses.store', $project), [
            'occurred_on' => now()->toDateString(),
            'description' => 'Grouped before tax expense',
            'amount' => '1,234.56',
            'before_tax' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'client_project_id' => $project->id,
            'description' => 'Grouped before tax expense',
            'amount' => 1395.05,
        ]);
    }

    public function test_project_expense_update_applies_13_percent_only_when_before_tax_checked(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_PROPOSAL_ACCEPTED,
        ]);
        $expense = ClientProjectExpense::factory()->create([
            'client_project_id' => $project->id,
            'description' => 'Initial expense',
            'amount' => 113.00,
        ]);

        $this->put(route('admin.client-projects.expenses.update', [$project, $expense]), [
            'occurred_on' => now()->toDateString(),
            'description' => 'Updated without tax toggle',
            'amount' => '120.00',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'id' => $expense->id,
            'description' => 'Updated without tax toggle',
            'amount' => 120.00,
        ]);

        $this->put(route('admin.client-projects.expenses.update', [$project, $expense]), [
            'occurred_on' => now()->toDateString(),
            'description' => 'Updated with before tax toggle',
            'amount' => '1,000.00',
            'before_tax' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'id' => $expense->id,
            'description' => 'Updated with before tax toggle',
            'amount' => 1130.00,
        ]);
    }

    public function test_global_expense_store_applies_13_percent_when_before_tax_checked(): void
    {
        $this->actingAsAdmin();

        $project = ClientProject::factory()->create([
            'status' => ClientProject::STATUS_PROPOSAL_ACCEPTED,
        ]);

        $this->post(route('admin.financials.expenses.store'), [
            'client_project_id' => $project->id,
            'occurred_on' => now()->toDateString(),
            'description' => 'Global before tax expense',
            'amount' => '50.00',
            'before_tax' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_project_expenses', [
            'client_project_id' => $project->id,
            'description' => 'Global before tax expense',
            'amount' => 56.50,
        ]);
    }
}
