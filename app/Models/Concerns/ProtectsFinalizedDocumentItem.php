<?php

namespace App\Models\Concerns;

use App\Contracts\FinalizableDocument;
use App\Contracts\FinalizableDocumentItem;
use App\Exceptions\DeletionException;
use App\Support\ActiveStoreGuard;
use Illuminate\Database\Eloquent\Model;

/**
 * Enforces immutability and frozen-store protection on child line/extra items of documents.
 *
 * Separate from {@see BelongsToStore} because document item tables have no `store_id` column
 * of their own; store ownership is inherited from their parent {@see FinalizableDocument}.
 *
 * Lifecycle hooks:
 * - `saving`: Delegates to {@see ActiveStoreGuard::guardChildModel()}, which queries the parent
 *   document respecting tenant/store global scopes, fails closed with `unauthorizedManagement`
 *   if the parent is missing or inaccessible, and asserts the parent's store is active.
 *   Intentionally does *not* reject finalized parents here — item mutation rules live in the
 *   service/UI layer, whereas `deleting` strictly forbids deletion.
 * - `deleting`: Blocks deleting items whose parent document is missing/inaccessible
 *   (`unauthorizedManagement`) or already finalized (`cannotDeleteFinalizedDocument`).
 *
 * @require-implements FinalizableDocumentItem
 */
trait ProtectsFinalizedDocumentItem
{
    /**
     * Register `saving` (frozen-store check) and `deleting` (finalized-parent check) hooks.
     */
    protected static function bootProtectsFinalizedDocumentItem(): void
    {
        static::saving(
            /** @throws DeletionException */
            static function (Model & FinalizableDocumentItem $item): void {
                ActiveStoreGuard::guardChildModel($item, $item->parentDocument());
            }
        );

        static::deleting(
            /** @throws DeletionException */
            static function (FinalizableDocumentItem $item): void {
                /** @var FinalizableDocument|null $parent */
                $parent = $item->parentDocument()->first();

                // Treat orphaned or out-of-scope parent records as unauthorized to prevent
                // deleting items whose finalized status cannot be confirmed.
                if (! $parent) {
                    throw DeletionException::unauthorizedManagement();
                }

                if ($parent->isFinalized()) {
                    throw DeletionException::cannotDeleteFinalizedDocument();
                }
            });
    }
}
