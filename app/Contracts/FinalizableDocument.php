<?php

namespace App\Contracts;

/**
 * Contract for draft/finalizable back-office documents (invoices and returns).
 */
interface FinalizableDocument
{
    public function isDraft(): bool;

    public function isFinalized(): bool;
}
