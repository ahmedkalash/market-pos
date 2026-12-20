<?php

namespace Tests\Unit;

use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\CashSource;
use App\Enums\SaleChannel;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashShiftEnumTest extends TestCase
{
    use RefreshDatabase;

    public function test_enum_backing_value_contracts_match_database_storage_keys(): void
    {
        $this->assertSame('open', CashShiftStatus::Open->value);
        $this->assertSame('closed', CashShiftStatus::Closed->value);

        $this->assertSame('cash_in', CashMovementType::CashIn->value);
        $this->assertSame('cash_drop', CashMovementType::CashDrop->value);
        $this->assertSame('petty_cash_out', CashMovementType::PettyCashOut->value);
        $this->assertSame('cash_refund', CashMovementType::CashRefund->value);

        $this->assertSame('drawer', CashSource::Drawer->value);
        $this->assertSame('store_safe', CashSource::StoreSafe->value);

        $this->assertSame('pos', SaleChannel::Pos->value);
        $this->assertSame('back_office', SaleChannel::BackOffice->value);
    }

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

    public function test_cash_source_labels_and_colors_in_english_and_arabic(): void
    {
        $this->assertSame('warning', CashSource::Drawer->getColor());
        $this->assertSame('info', CashSource::StoreSafe->getColor());

        app()->setLocale('en');
        $this->assertSame('Shift Drawer', CashSource::Drawer->getLabel());
        $this->assertSame('Store Safe', CashSource::StoreSafe->getLabel());

        app()->setLocale('ar');
        $this->assertSame('درج الوردية', CashSource::Drawer->getLabel());
        $this->assertSame('خزينة الفرع', CashSource::StoreSafe->getLabel());
    }

    public function test_store_open_shift_setting_helpers_default_to_false_and_reflect_columns(): void
    {
        $store = Store::factory()->create();

        $this->assertFalse($store->requiresPosOpenShift());
        $this->assertFalse($store->requiresBackOfficeOpenShift());

        $store->update(['pos_require_open_shift' => true]);
        $store->refresh();
        $this->assertTrue($store->requiresPosOpenShift());
        $this->assertFalse($store->requiresBackOfficeOpenShift());

        $store->update([
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => true,
        ]);
        $store->refresh();
        $this->assertFalse($store->requiresPosOpenShift());
        $this->assertTrue($store->requiresBackOfficeOpenShift());
    }
}
