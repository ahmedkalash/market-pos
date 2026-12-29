<?php

namespace Tests\Unit\Enums;

use App\Enums\DocumentOperation;
use PHPUnit\Framework\TestCase;

class DocumentOperationTest extends TestCase
{
    public function test_document_operation_backing_values_contract(): void
    {
        $this->assertSame('recalculate', DocumentOperation::Recalculate->value);
        $this->assertSame('finalize', DocumentOperation::Finalize->value);
        $this->assertCount(
            2,
            DocumentOperation::cases(),
            'New DocumentOperation case detected: add an explicit backing-value contract assertion for it above.'
        );
    }
}
