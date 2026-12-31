<?php

namespace App\Models\Concerns;

use App\Contracts\FinalizableDocument;
use App\Contracts\FinalizableDocumentItem;
use App\Exceptions\DeletionException;

/**
 * Automatically blocks Eloquent deletion of line/extra items whose parent document is finalized.
 *
 * @require-implements FinalizableDocumentItem
 */
trait ProtectsFinalizedDocumentItem
{
    protected static function bootProtectsFinalizedDocumentItem(): void
    {
        static::deleting(
            /** @throws DeletionException */
            static function (FinalizableDocumentItem $item): void {
                /** @var FinalizableDocument|null $parent */
                $parent = $item->parentDocument()->first();

                if (! $parent) {
                    throw DeletionException::unauthorizedManagement();
                }

                if ($parent->isFinalized()) {
                    throw DeletionException::cannotDeleteFinalizedDocument();
                }
            });
    }
}
