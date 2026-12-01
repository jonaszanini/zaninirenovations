<?php

namespace Tests\Unit\Services;

use App\Services\SupplierWebsite\SupplierWebsiteDataExtractor;
use Tests\TestCase;

class SupplierWebsiteDataExtractorComfortProTest extends TestCase
{
    public function test_comfortpro_fixture_uses_menu_categories_clean_address_and_colored_logo(): void
    {
        $html = file_get_contents(__DIR__.'/../../fixtures/supplier-websites/comfortpro-home.html');
        $this->assertIsString($html);

        $extractor = new SupplierWebsiteDataExtractor;
        $result = $extractor->extract([
            ['url' => 'https://comfortpro.ca/', 'html' => $html],
        ]);

        $this->assertSame([
            'Heat Pumps',
            'Heating',
            'Air Conditioning',
            'Ventilation',
            'Gas Furnaces',
            'Heat Recovery Ventilators - HRV',
            'Geothermal',
            'Gas Inserts',
            'Energy Recovery Ventilators - ERV',
            'Boilers',
        ], $result['tags']);

        $joined = mb_strtolower(implode(' | ', $result['tags']));
        foreach (['google', '613-253-4277', 'book an appointment', 'about', 'blog', 'contact', 'comfort pro', 'canadian made'] as $noise) {
            $this->assertStringNotContainsString($noise, $joined);
        }

        $this->assertSame(
            ['50 Bennett St Unit 5, Carleton Place, ON K7C 4J9'],
            $result['addresses']
        );

        $this->assertSame(
            'https://comfortpro.ca/wp-content/uploads/comforpro-logo-2024.png',
            $result['logo_url']
        );
        $this->assertStringNotContainsString('white-line', (string) $result['logo_url']);
    }
}
