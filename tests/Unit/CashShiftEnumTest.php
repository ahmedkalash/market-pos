<?php

namespace Tests\Unit;

use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use Tests\TestCase;

class CashShiftEnumTest extends TestCase
{
    public function test_cash_shift_status_labels_and_colors_in_english_and_arabic(): void
    {
        app()->setLocale('en');
        $this->assertSame('Open', CashShiftStatus::Open->getLabel());
        $this->assertSame('Closed', CashShiftStatus::Closed->getLabel());
        $this->assertSame('success', CashShiftStatus::Open->getColor());
        $this->assertSame('gray', CashShiftStatus::Closed->getColor());

        app()->setLocale('ar');
        $this->assertSame('مفتوحة', CashShiftStatus::Open->getLabel());
        $this->assertSame('مغلقة', CashShiftStatus::Closed->getLabel());
    }

    public function test_cash_movement_type_directions_inflow_flags_colors_and_translations(): void
    {
        $this->assertSame(1, CashMovementType::CashIn->direction());
        $this->assertTrue(CashMovementType::CashIn->isInflow());
        $this->assertSame('success', CashMovementType::CashIn->getColor());

        foreach ([CashMovementType::CashDrop, CashMovementType::PettyCashOut, CashMovementType::CashRefund] as $outflowType) {
            $this->assertSame(-1, $outflowType->direction());
            $this->assertFalse($outflowType->isInflow());
        }

        $this->assertSame('warning', CashMovementType::CashDrop->getColor());
        $this->assertSame('danger', CashMovementType::PettyCashOut->getColor());
        $this->assertSame('danger', CashMovementType::CashRefund->getColor());

        app()->setLocale('en');
        foreach (CashMovementType::cases() as $case) {
            $this->assertNotEmpty($case->getLabel());
            $this->assertNotEmpty($case->getDescription());
        }

        app()->setLocale('ar');
        foreach (CashMovementType::cases() as $case) {
            $this->assertNotEmpty($case->getLabel());
            $this->assertNotEmpty($case->getDescription());
        }
    }
}
