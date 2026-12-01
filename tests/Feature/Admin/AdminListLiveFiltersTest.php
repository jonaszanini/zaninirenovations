<?php

namespace Tests\Feature\Admin;

use Tests\IntegrationTestCase;
use Tests\Support\ActsAsAdmin;

class AdminListLiveFiltersTest extends IntegrationTestCase
{
    use ActsAsAdmin;

    /**
     * @return array<string, string>
     */
    public static function listPages(): array
    {
        return [
            'projects' => ['admin.client-projects.index'],
            'portfolio' => ['admin.portfolio.index'],
            'communications' => ['admin.communications.index'],
            'expenses' => ['admin.financials.expenses'],
            'invoices' => ['admin.financials.invoices'],
            'blog comments' => ['admin.blog.comments.index'],
            'blog posts' => ['admin.blog.posts.index'],
        ];
    }

    /**
     * @dataProvider listPages
     */
    public function test_list_filters_apply_without_a_visible_apply_button(string $routeName): void
    {
        $this->actingAsAdmin();

        $response = $this->get(route($routeName));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-admin-filters-accordion', $html);
        $this->assertStringContainsString('data-admin-list-filters', $html);
        $this->assertStringContainsString('data-admin-list-results', $html);
        $this->assertStringContainsString('data-admin-list-reset-form', $html);
        $this->assertStringContainsString('admin-list-filters.js', $html);
        $this->assertStringContainsString('class="admin-list-filters__submit"', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*>\s*Reset\s*<\/button>/', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/<a[^>]*class="[^"]*admin-btn[^"]*"[^>]*>\s*Reset\s*<\/a>/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<button(?![^>]*admin-list-filters__submit)[^>]*>\s*Apply\s*<\/button>/',
            $html
        );
    }
}
