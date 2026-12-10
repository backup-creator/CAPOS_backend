<?php

namespace Tests\Unit\Accounting;

use App\Services\Accounting\DiscountAllocator;
use App\Services\Accounting\TaxCalculator;
use App\Services\Accounting\ZSnapshotBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class GoldenVectorsParityTest extends TestCase
{
    private array $vectors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vectors = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/golden_vectors_v15.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        )['vector_groups'];
    }

    #[Test]
    public function vat_sc_pwd_vectors_match_exactly(): void
    {
        $tax = new TaxCalculator;
        foreach ($this->vectors['A_tax_sc_pwd'] as $vector) {
            $result = $tax->calculate(
                $vector['tax_regime'],
                (float) $vector['vat_rate'],
                $vector['lines'],
            );
            $expected = $vector['expected'];
            $this->assertSame($expected['taxable_sales_centavos'], $result['taxable_sales_centavos'], $vector['name']);
            $this->assertSame($expected['vat_exempt_sales_centavos'], $result['vat_exempt_sales_centavos'], $vector['name']);
            $this->assertSame($expected['zero_rated_sales_centavos'], $result['zero_rated_sales_centavos'], $vector['name']);
            $this->assertSame($expected['sc_pwd_discount_centavos'], $result['sc_pwd_discount_centavos'], $vector['name']);
            $this->assertSame($expected['vat_amount_centavos'], $result['vat_amount_centavos'], $vector['name']);
            $this->assertSame($expected['total_centavos'], $result['net_centavos'], $vector['name']);
            $this->assertSame($expected['accountant_review_required'], $result['accountant_review_required'], $vector['name']);
        }
    }

    #[Test]
    public function largest_remainder_allocations_match_fixture(): void
    {
        $allocator = new DiscountAllocator;
        foreach ($this->vectors['B_largest_remainder_cart_discount'] as $vector) {
            $lines = [];
            foreach ($vector['line_bases_centavos'] as $lineIndex => $base) {
                $lines[] = ['line_index' => $lineIndex, 'base_centavos' => $base];
            }
            $allocations = array_values($allocator->allocate($vector['discount_centavos'], $lines));
            $this->assertSame($vector['expected_allocations_centavos'], $allocations, $vector['name']);
            $this->assertSame($vector['expected_sum_centavos'], array_sum($allocations), $vector['name']);
        }
    }

    #[Test]
    public function z_snapshot_vector_has_exact_contract_keys(): void
    {
        $fixture = null;
        foreach ($this->vectors['D_z_snapshot_and_replay'] as $vector) {
            if ($vector['name'] === 'z_snapshot_exact_keys') {
                $fixture = $vector;
                break;
            }
        }
        $snapshot = $fixture['z_snapshot_json'];
        $this->assertSame(29, $fixture['expected_key_count']);
        $this->assertSame(29, count($snapshot));

        $builder = new ZSnapshotBuilder;
        $builder->validate($snapshot);
    }
}
