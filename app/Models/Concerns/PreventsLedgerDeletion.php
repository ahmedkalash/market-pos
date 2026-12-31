<?php

namespace App\Models\Concerns;

use App\Contracts\ImmutableLedgerRecord;
use App\Exceptions\DeletionException;

/**
 * Automatically blocks Eloquent deletion on permanent ledger models.
 *
 * @require-implements ImmutableLedgerRecord
 */
trait PreventsLedgerDeletion
{
    protected static function bootPreventsLedgerDeletion(): void
    {
        static::deleting(
            /**@throws DeletionException */
            static function (): void {
                throw DeletionException::immutableLedgerRecord();
            });
    }
}
