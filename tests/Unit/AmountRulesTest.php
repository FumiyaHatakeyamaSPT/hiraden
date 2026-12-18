<?php

namespace Tests\Unit;

use App\Models\ReportForm;
use PHPUnit\Framework\TestCase;

class AmountRulesTest extends TestCase
{
    public function test_decimal_invoice_and_receipt_totals_match_the_entry_screen(): void
    {
        $lines = [['name' => '点検', 'quantity' => '1.25', 'price' => '100.1']];
        $this->assertSame(['subtotal' => '113.75', 'tax' => '11.375', 'total' => '125.125'], ReportForm::totals('invoice', $lines));
        $this->assertSame(['subtotal' => '125.125', 'tax' => '13', 'total' => '139'], ReportForm::totals('receipt', $lines));
    }
}
