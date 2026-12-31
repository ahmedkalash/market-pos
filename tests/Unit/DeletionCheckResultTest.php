<?php

namespace Tests\Unit;

use App\Support\Deletion\DeletionCheckResult;
use InvalidArgumentException;
use Tests\TestCase;

class DeletionCheckResultTest extends TestCase
{
    public function test_allowed_factory_returns_deletable_result_with_empty_blockers(): void
    {
        $result = DeletionCheckResult::allowed('product', canDeactivate: true);

        $this->assertTrue($result->canDelete);
        $this->assertSame([], $result->blockers);
        $this->assertTrue($result->canDeactivate);
        $this->assertSame('product', $result->entityType);
        $this->assertFalse($result->hasBlocker('sale_invoice_items'));
        $this->assertSame('', $result->formattedBlockersMessage());
    }

    public function test_blocked_factory_returns_non_deletable_result_and_strips_non_positive_counts(): void
    {
        $result = DeletionCheckResult::blocked(
            entityType: 'store',
            blockers: [
                'users' => 0,
                'products' => 4,
                'sale_invoices' => -2,
                'cash_shifts' => 1,
            ],
            canDeactivate: true,
        );

        $this->assertFalse($result->canDelete);
        $this->assertSame(['products' => 4, 'cash_shifts' => 1], $result->blockers);
        $this->assertTrue($result->canDeactivate);
        $this->assertSame('store', $result->entityType);
        $this->assertTrue($result->hasBlocker('products'));
        $this->assertTrue($result->hasBlocker('cash_shifts'));
        $this->assertFalse($result->hasBlocker('users'));
        $this->assertFalse($result->hasBlocker('sale_invoices'));
    }

    public function test_blocked_factory_throws_when_given_empty_blockers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DeletionCheckResult::blocked('store', []);
    }

    public function test_blocked_factory_throws_when_all_blocker_counts_are_zero_or_negative(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DeletionCheckResult::blocked('store', [
            'users' => 0,
            'products' => -1,
        ]);
    }

    public function test_from_dependency_counts_delegates_to_allowed_when_empty_or_all_zero(): void
    {
        $emptyResult = DeletionCheckResult::fromDependencyCounts('customer', [], canDeactivate: true);
        $zeroResult = DeletionCheckResult::fromDependencyCounts(
            entityType: 'customer',
            dependencyCounts: [
                'sale_invoices' => 0,
                'sale_return_invoices' => 0,
            ],
            canDeactivate: true,
        );

        $this->assertTrue($emptyResult->canDelete);
        $this->assertSame([], $emptyResult->blockers);
        $this->assertTrue($emptyResult->canDeactivate);

        $this->assertTrue($zeroResult->canDelete);
        $this->assertSame([], $zeroResult->blockers);
        $this->assertTrue($zeroResult->canDeactivate);
    }

    public function test_from_dependency_counts_delegates_to_blocked_when_any_count_is_positive(): void
    {
        $result = DeletionCheckResult::fromDependencyCounts(
            entityType: 'vendor',
            dependencyCounts: [
                'purchase_invoices' => 3,
                'purchase_returns' => 0,
            ],
            canDeactivate: false,
        );

        $this->assertFalse($result->canDelete);
        $this->assertSame(['purchase_invoices' => 3], $result->blockers);
        $this->assertFalse($result->canDeactivate);
        $this->assertTrue($result->hasBlocker('purchase_invoices'));
        $this->assertFalse($result->hasBlocker('purchase_returns'));
    }

    public function test_formatted_blockers_message_respects_locale_and_deactivation_hint(): void
    {
        $originalLocale = app()->getLocale();

        try {
            app()->setLocale('en');

            $withHint = DeletionCheckResult::blocked(
                entityType: 'store',
                blockers: ['users' => 2, 'products' => 5],
                canDeactivate: true,
            );

            $withoutHint = DeletionCheckResult::blocked(
                entityType: 'unit_of_measure',
                blockers: ['product_variants' => 3],
                canDeactivate: false,
            );

            $this->assertStringContainsString(__('deletion.blockers.users', ['count' => 2]), $withHint->formattedBlockersMessage());
            $this->assertStringContainsString(__('deletion.blockers.products', ['count' => 5]), $withHint->formattedBlockersMessage());
            $this->assertStringContainsString(__('deletion.deactivate_instead_hint'), $withHint->formattedBlockersMessage());

            $this->assertStringContainsString(__('deletion.blockers.product_variants', ['count' => 3]), $withoutHint->formattedBlockersMessage());
            $this->assertStringNotContainsString(__('deletion.deactivate_instead_hint'), $withoutHint->formattedBlockersMessage());

            app()->setLocale('ar');

            $arabicMessage = $withHint->formattedBlockersMessage();
            $this->assertStringContainsString('، ', $arabicMessage);
            $this->assertStringContainsString(__('deletion.deactivate_instead_hint'), $arabicMessage);
        } finally {
            app()->setLocale($originalLocale);
        }
    }
}
