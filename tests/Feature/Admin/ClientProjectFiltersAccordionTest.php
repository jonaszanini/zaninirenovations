<?php

namespace Tests\Feature\Admin;

use App\Models\ClientProject;
use Tests\IntegrationTestCase;
use Tests\Support\ActsAsAdmin;

class ClientProjectFiltersAccordionTest extends IntegrationTestCase
{
    use ActsAsAdmin;

    public function test_projects_index_renders_collapsed_filters_accordion(): void
    {
        $this->actingAsAdmin();

        $response = $this->get(route('admin.client-projects.index'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-admin-filters-accordion', $html);
        $this->assertStringContainsString('id="admin-filters-client-projects"', $html);
        $this->assertStringContainsString('id="admin-filters-client-projects-panel"', $html);
        $this->assertStringContainsString('aria-controls="admin-filters-client-projects-panel"', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/class="admin-filters-accordion__summary[^"]*"[^>]*aria-expanded/i',
            $html
        );
        $this->assertStringContainsString('admin-filters-accordion__title', $html);
        $this->assertStringContainsString('Filters', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/<details[^>]*id="admin-filters-client-projects"[^>]*\sopen/i',
            $html
        );
        $this->assertStringNotContainsString('admin-filters-accordion__badge', $html);
        $this->assertStringContainsString('data-admin-list-filters', $html);
        $this->assertStringContainsString('data-admin-list-results', $html);
        $this->assertStringContainsString('data-admin-list-reset-form', $html);
        $this->assertStringContainsString('admin-list-filters.js', $html);
        $this->assertStringContainsString('admin-list-filters__submit', $html);
        $this->assertStringNotContainsString('cp-filter-apply-btn', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*>\s*Reset\s*<\/button>/', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/<button(?![^>]*admin-list-filters__submit)[^>]*>\s*Apply\s*<\/button>/',
            $html
        );

        $response->assertSee('Ongoing pipeline');
        $response->assertSee('All projects');
        $response->assertSee('Quote Pending');
        $response->assertSee('By default Completed, Cancelled, and Rejected are hidden');
        $this->assertMatchesRegularExpression('/<option value=""[^>]*selected[^>]*>\s*Open statuses\s*<\/option>/', $html);
        $this->assertMatchesRegularExpression('/<option value="all"(?![^>]*selected)[^>]*>\s*All statuses\s*<\/option>/i', $html);
    }

    public function test_search_defaults_to_open_statuses_and_excludes_closed_projects_until_all_selected(): void
    {
        $this->actingAsAdmin();

        ClientProject::factory()->create([
            'name' => 'CCC491 Visit Required',
            'client_name' => 'CCC491',
            'status' => ClientProject::STATUS_VISIT_REQUIRED,
        ]);
        ClientProject::factory()->create([
            'name' => 'CCC491 Proposal Accepted',
            'client_name' => 'CCC491',
            'status' => ClientProject::STATUS_PROPOSAL_ACCEPTED,
        ]);
        ClientProject::factory()->create([
            'name' => 'CCC491 In Progress',
            'client_name' => 'CCC491',
            'status' => ClientProject::STATUS_IN_PROGRESS,
        ]);
        ClientProject::factory()->create([
            'name' => 'CCC491 Awaiting Final Payment',
            'client_name' => 'CCC491',
            'status' => ClientProject::STATUS_AWAITING_FINAL_PAYMENT,
        ]);
        ClientProject::factory()->create([
            'name' => 'CCC491 Closed Completed',
            'client_name' => 'CCC491',
            'status' => ClientProject::STATUS_COMPLETED,
        ]);
        ClientProject::factory()->create([
            'name' => 'CCC491 Closed Cancelled',
            'client_name' => 'CCC491',
            'status' => ClientProject::STATUS_CANCELLED,
        ]);
        ClientProject::factory()->create([
            'name' => 'CCC491 Closed Rejected',
            'client_name' => 'CCC491',
            'status' => ClientProject::STATUS_REJECTED,
        ]);

        $openSearch = $this->get(route('admin.client-projects.index', [
            'list' => 'ongoing',
            'per_page' => 25,
            'q' => 'CCC491',
        ]));

        $openSearch->assertOk();
        $openHtml = $openSearch->getContent();
        $this->assertStringContainsString('data-active-count="1"', $openHtml);
        $this->assertMatchesRegularExpression('/<option value=""[^>]*selected[^>]*>\s*Open statuses\s*<\/option>/', $openHtml);
        $openSearch->assertSee('CCC491 Visit Required');
        $openSearch->assertSee('CCC491 Proposal Accepted');
        $openSearch->assertSee('CCC491 In Progress');
        $openSearch->assertSee('CCC491 Awaiting Final Payment');
        $openSearch->assertDontSee('CCC491 Closed Completed');
        $openSearch->assertDontSee('CCC491 Closed Cancelled');
        $openSearch->assertDontSee('CCC491 Closed Rejected');

        $allSearch = $this->get(route('admin.client-projects.index', [
            'q' => 'CCC491',
            'status' => 'all',
        ]));

        $allSearch->assertOk();
        $allHtml = $allSearch->getContent();
        $this->assertStringContainsString('data-active-count="2"', $allHtml);
        $this->assertMatchesRegularExpression('/<option value="all"[^>]*selected[^>]*>\s*All statuses\s*<\/option>/', $allHtml);
        $allSearch->assertSee('CCC491 Visit Required');
        $allSearch->assertSee('CCC491 Closed Completed');
        $allSearch->assertSee('CCC491 Closed Cancelled');
        $allSearch->assertSee('CCC491 Closed Rejected');

        $legacyAllSearch = $this->get(route('admin.client-projects.index', [
            'list' => 'all',
            'q' => 'CCC491',
        ]));

        $legacyAllSearch->assertOk();
        $this->assertMatchesRegularExpression('/<option value="all"[^>]*selected[^>]*>\s*All statuses\s*<\/option>/', $legacyAllSearch->getContent());
        $legacyAllSearch->assertSee('CCC491 Closed Completed');
        $legacyAllSearch->assertSee('CCC491 Closed Cancelled');
        $legacyAllSearch->assertSee('CCC491 Closed Rejected');

        $completedOnly = $this->get(route('admin.client-projects.index', [
            'q' => 'CCC491',
            'status' => ClientProject::STATUS_COMPLETED,
        ]));

        $completedOnly->assertOk();
        $completedOnly->assertSee('CCC491 Closed Completed');
        $completedOnly->assertDontSee('CCC491 In Progress');
        $completedOnly->assertDontSee('CCC491 Closed Cancelled');
        $completedOnly->assertDontSee('CCC491 Closed Rejected');
    }

    public function test_projects_index_shows_active_count_badge_and_opens_when_filters_are_in_query(): void
    {
        $this->actingAsAdmin();

        ClientProject::factory()->create([
            'name' => 'Kitchen Reno',
            'status' => ClientProject::STATUS_QUOTE_PENDING,
        ]);

        $response = $this->get(route('admin.client-projects.index', [
            'q' => 'Kitchen',
            'status' => ClientProject::STATUS_QUOTE_PENDING,
        ]));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-admin-filters-accordion', $html);
        $this->assertStringContainsString('data-active-count="2"', $html);
        $this->assertStringContainsString('admin-filters-accordion__badge', $html);
        $this->assertStringContainsString('2 active', $html);
        $this->assertMatchesRegularExpression(
            '/<details[^>]*id="admin-filters-client-projects"[^>]*\sopen/i',
            $html
        );
        $response->assertSee('Kitchen Reno');
    }

    public function test_projects_index_does_not_count_per_page_as_an_active_filter(): void
    {
        $this->actingAsAdmin();

        $response = $this->get(route('admin.client-projects.index', [
            'per_page' => 50,
        ]));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-active-count="0"', $html);
        $this->assertStringNotContainsString('admin-filters-accordion__badge', $html);
    }

    public function test_projects_index_counts_from_and_to_as_one_active_filter(): void
    {
        $this->actingAsAdmin();

        $response = $this->get(route('admin.client-projects.index', [
            'from' => '2026-01-01',
            'to' => '2026-02-01',
        ]));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-active-count="1"', $html);
        $this->assertStringContainsString('1 active', $html);
    }
}
