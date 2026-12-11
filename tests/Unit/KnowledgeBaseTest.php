<?php

namespace Tests\Unit;

use App\Services\WhatsApp\KnowledgeBase;
use PHPUnit\Framework\TestCase;

class KnowledgeBaseTest extends TestCase
{
    private const FILE = <<<'MD'
    # Rules
    <!-- owner note: never sent -->
    | কোড | প্যাকেজ |
    |---|---|
    | PHR-P | Pharmacy Pro |
    | POS-B | POS Basic |
    | ADD-SETUP | Setup |
    <!-- ai: PHR -->
    ## Pharmacy
    Strips and boxes.
    <!-- /ai -->
    <!-- ai: POS STK -->
    ## Shops
    Barcodes.
    <!-- /ai -->
    MD;

    public function test_it_finds_the_tagged_business_types(): void
    {
        $this->assertSame(['PHR', 'POS', 'STK'], (new KnowledgeBase(self::FILE))->types());
        $this->assertSame(['PHR' => 'Pharmacy', 'POS' => 'Shops', 'STK' => 'Shops'], (new KnowledgeBase(self::FILE))->labels());
    }

    public function test_a_customer_gets_only_their_parts_and_price_rows_and_no_owner_notes(): void
    {
        $pharmacy = (new KnowledgeBase(self::FILE))->for(['PHR']);

        $this->assertStringContainsString('Strips and boxes.', $pharmacy);
        $this->assertStringContainsString('| PHR-P |', $pharmacy);
        $this->assertStringContainsString('| ADD-SETUP |', $pharmacy); // not a business type: always kept
        $this->assertStringNotContainsString('Barcodes.', $pharmacy);
        $this->assertStringNotContainsString('| POS-B |', $pharmacy);
        $this->assertStringNotContainsString('owner note', $pharmacy);
        $this->assertStringNotContainsString('<!--', $pharmacy);
    }

    public function test_an_unknown_business_gets_only_the_general_parts(): void
    {
        $general = (new KnowledgeBase(self::FILE))->for([]);

        $this->assertStringContainsString('# Rules', $general);
        $this->assertStringNotContainsString('Strips and boxes.', $general);
        $this->assertStringNotContainsString('| PHR-P |', $general);
    }
}
