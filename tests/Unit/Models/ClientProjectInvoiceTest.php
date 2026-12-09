<?php

namespace Tests\Unit\Models;

use App\Models\ClientProjectInvoice;
use PHPUnit\Framework\TestCase;

class ClientProjectInvoiceTest extends TestCase
{
    public function test_clean_items_drops_blank_rows_and_preserves_line_kind(): void
    {
        $invoice = new ClientProjectInvoice([
            'items' => [
                ['description' => 'Labour', 'amount' => 500, 'line_kind' => ClientProjectInvoice::LINE_KIND_LABOUR],
                ['description' => '', 'amount' => 0],
                ['description' => 'Materials', 'amount' => 113, 'line_kind' => ClientProjectInvoice::LINE_KIND_MATERIALS],
            ],
        ]);

        $clean = $invoice->cleanItems();

        $this->assertCount(2, $clean);
        $this->assertSame(ClientProjectInvoice::LINE_KIND_MATERIALS, $clean[1]['line_kind']);
    }

    public function test_hourly_labour_total_subtracts_labour_credit(): void
    {
        $invoice = new ClientProjectInvoice([
            'items' => [
                ['description' => 'Hours', 'amount' => 800, 'line_kind' => ClientProjectInvoice::LINE_KIND_LABOUR],
                ['description' => 'Prepaid', 'amount' => 200, 'line_kind' => ClientProjectInvoice::LINE_KIND_LABOUR_CREDIT],
                ['description' => 'Screws', 'amount' => 50, 'line_kind' => ClientProjectInvoice::LINE_KIND_MATERIALS],
            ],
        ]);

        $this->assertSame(600.0, $invoice->hourlyLabourTotalFromItems());
        $this->assertSame(50.0, $invoice->hourlyMaterialsTotalFromItems());
    }

    public function test_effective_discount_caps_at_gross_subtotal(): void
    {
        $invoice = new ClientProjectInvoice([
            'installment_number' => 1,
            'items' => [
                ['description' => 'Deposit', 'amount' => 100],
            ],
            'discount_amount' => 500,
        ]);

        $this->assertSame(100.0, $invoice->effectiveDiscountAmount());
    }

    public function test_client_note_text_trims_normalises_newlines_and_returns_null_when_blank(): void
    {
        $this->assertNull((new ClientProjectInvoice(['client_note' => null]))->clientNoteText());
        $this->assertNull((new ClientProjectInvoice(['client_note' => "   \r\n\t  "]))->clientNoteText());

        $invoice = new ClientProjectInvoice([
            'client_note' => "  First line.\r\nSecond line.\rThird line.  ",
        ]);
        $this->assertSame("First line.\nSecond line.\nThird line.", $invoice->clientNoteText());
    }

    public function test_discount_pdf_label_keeps_special_terms_wording_and_includes_discount_note(): void
    {
        $blank = new ClientProjectInvoice(['discount_comment' => null]);
        $this->assertSame('Special terms', $blank->discountPdfLabel());

        $spaces = new ClientProjectInvoice(['discount_comment' => '   ']);
        $this->assertSame('Special terms', $spaces->discountPdfLabel());

        $comment = new ClientProjectInvoice(['discount_comment' => '  Early booking  ']);
        $this->assertSame('Special terms (Early booking)', $comment->discountPdfLabel());
        $this->assertStringNotContainsString('Discount', $comment->discountPdfLabel());

        $prefixed = new ClientProjectInvoice(['discount_comment' => 'Special terms, cash']);
        $this->assertSame('Special terms, cash', $prefixed->discountPdfLabel());
        $this->assertStringNotContainsString('Discount', $prefixed->discountPdfLabel());
    }

    /**
     * @dataProvider paymentMethodLabelProvider
     */
    public function test_payment_method_labels(?string $method, ?string $expected): void
    {
        $invoice = new ClientProjectInvoice(['payment_method' => $method]);

        $this->assertSame($expected, $invoice->paymentMethodLabel());
    }

    public static function paymentMethodLabelProvider(): array
    {
        return [
            'cash' => [ClientProjectInvoice::PAYMENT_METHOD_CASH, 'Cash'],
            'check' => [ClientProjectInvoice::PAYMENT_METHOD_CHECK, 'Cheque'],
            'etransfer' => [ClientProjectInvoice::PAYMENT_METHOD_ETRANSFER, 'E-transfer'],
            'credit_card' => [ClientProjectInvoice::PAYMENT_METHOD_CREDIT_CARD, 'Credit card'],
            'debit' => [ClientProjectInvoice::PAYMENT_METHOD_DEBIT, 'Debit'],
            'other' => [ClientProjectInvoice::PAYMENT_METHOD_OTHER, 'Other'],
            'missing' => [null, null],
        ];
    }
}
