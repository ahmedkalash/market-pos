<?php

namespace App\Exceptions;

use App\Support\Deletion\DeletionCheckResult;
use Throwable;

class DeletionException extends BusinessLogicException
{
    public function __construct(
        string $title = '',
        string $message = '',
        public readonly ?DeletionCheckResult $checkResult = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($title, $message, $code, $previous);
    }

    public static function blockedByDependencies(DeletionCheckResult $result): self
    {
        return (new self(
            title: __('deletion.blocked_title'),
            message: $result->formattedBlockersMessage(),
            checkResult: $result,
        ))->withContext([
            'entity_type' => $result->entityType,
            'blockers' => $result->blockers,
            'can_deactivate' => $result->canDeactivate,
        ]);
    }

    public static function blockedGeneric(bool $canDeactivate = false): self
    {
        $message = __('deletion.blocked_generic');

        if ($canDeactivate) {
            $message .= ' '.__('deletion.deactivate_instead_hint');
        }

        return (new self(
            title: __('deletion.blocked_title'),
            message: $message,
        ))->asConflict();
    }

    public static function cannotDeleteFinalizedDocument(): self
    {
        return new self(
            title: __('deletion.blocked_title'),
            message: __('deletion.cannot_delete_finalized_document'),
        );
    }

    public static function immutableLedgerRecord(): self
    {
        return new self(
            title: __('deletion.blocked_title'),
            message: __('deletion.immutable_ledger_record'),
        );
    }

    public static function cannotDeactivateWithOpenShift(int $openShiftsCount): self
    {
        return (new self(
            title: __('deletion.deactivation_blocked_title'),
            message: __('deletion.cannot_deactivate_with_open_shift', ['count' => $openShiftsCount]),
        ))->withContext(['open_shifts_count' => $openShiftsCount]);
    }

    public static function cannotDeactivateLastCompanyAdmin(): self
    {
        return new self(
            title: __('deletion.deactivation_blocked_title'),
            message: __('deletion.cannot_deactivate_last_company_admin'),
        );
    }

    public static function cannotDeleteLastCompanyAdmin(): self
    {
        return new self(
            title: __('deletion.blocked_title'),
            message: __('deletion.cannot_delete_last_company_admin'),
        );
    }

    public static function cannotDeactivateSelf(): self
    {
        return new self(
            title: __('deletion.deactivation_blocked_title'),
            message: __('deletion.cannot_deactivate_self'),
        );
    }

    public static function cannotDeleteSelf(): self
    {
        return new self(
            title: __('deletion.blocked_title'),
            message: __('deletion.cannot_delete_self'),
        );
    }

    public static function unauthorizedManagement(): self
    {
        return new self(
            title: __('app.unauthorized'),
            message: __('deletion.unauthorized_management'),
        );
    }

    public static function cannotDeleteStandardRole(): self
    {
        return new self(
            title: __('deletion.blocked_title'),
            message: __('deletion.cannot_delete_standard_role'),
        );
    }

    public static function inactiveStoreOperationNotAllowed(): self
    {
        return new self(
            title: __('app.operation_failed'),
            message: __('deletion.inactive_store_operation_not_allowed'),
        );
    }
}
