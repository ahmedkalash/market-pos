<?php

namespace App\Models\Concerns;

use App\Contracts\FinalizableDocument;
use App\Exceptions\DeletionException;

/**
 * Automatically blocks Eloquent deletion of finalized documents while allowing drafts to be deleted.
 *
 * @require-implements FinalizableDocument
 */
trait ProtectsFinalizedDocument
{
    protected static function bootProtectsFinalizedDocument(): void
    {
        static::deleting(
            /** @throws DeletionException */
            static function (FinalizableDocument $document): void {
                if ($document->isFinalized()) {
                    throw DeletionException::cannotDeleteFinalizedDocument();
                }
            });
    }
}
