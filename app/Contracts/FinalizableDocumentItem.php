<?php

namespace App\Contracts;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Contract for line items and extra items belonging to a FinalizableDocument.
 */
interface FinalizableDocumentItem
{
    /**
     * Return the BelongsTo relationship pointing to the owning FinalizableDocument.
     */
    public function parentDocument(): BelongsTo;
}
