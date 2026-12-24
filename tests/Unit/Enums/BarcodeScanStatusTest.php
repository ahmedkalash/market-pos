<?php

namespace Tests\Unit\Enums;

use App\Enums\BarcodeScanStatus;
use Tests\TestCase;

class BarcodeScanStatusTest extends TestCase
{
    public function test_backing_values_match_immutable_contract(): void
    {
        $this->assertSame('found', BarcodeScanStatus::Found->value);
        $this->assertSame('not_found', BarcodeScanStatus::NotFound->value);
        $this->assertSame('inactive', BarcodeScanStatus::Inactive->value);
        $this->assertSame('out_of_stock', BarcodeScanStatus::OutOfStock->value);
    }

    public function test_values_returns_exact_ordered_list_and_count(): void
    {
        $values = BarcodeScanStatus::values();

        $this->assertCount(4, $values);
        $this->assertSame([
            'found',
            'not_found',
            'inactive',
            'out_of_stock',
        ], $values);
    }

    public function test_try_from_resolves_valid_and_rejects_invalid_values(): void
    {
        $this->assertSame(BarcodeScanStatus::Found, BarcodeScanStatus::tryFrom('found'));
        $this->assertSame(BarcodeScanStatus::NotFound, BarcodeScanStatus::tryFrom('not_found'));
        $this->assertSame(BarcodeScanStatus::Inactive, BarcodeScanStatus::tryFrom('inactive'));
        $this->assertSame(BarcodeScanStatus::OutOfStock, BarcodeScanStatus::tryFrom('out_of_stock'));

        $this->assertNull(BarcodeScanStatus::tryFrom('store_required'));
        $this->assertNull(BarcodeScanStatus::tryFrom('unauthorized'));
        $this->assertNull(BarcodeScanStatus::tryFrom('invalid_input'));
        $this->assertNull(BarcodeScanStatus::tryFrom('unknown_status'));
        $this->assertNull(BarcodeScanStatus::tryFrom('FOUND'));
        $this->assertNull(BarcodeScanStatus::tryFrom(''));
    }
}
