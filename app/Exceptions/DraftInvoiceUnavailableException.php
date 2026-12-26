<?php

namespace App\Exceptions;

use App\Filament\Pages\PosTerminal;
use Throwable;

class DraftInvoiceUnavailableException extends BusinessLogicException
{
    public function __construct(
        string $title = '',
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        $title = $title ?: __('pos.draft_already_settled');
        $message = $message ?: __('pos.draft_already_settled_hint', [
            'key' => PosTerminal::SHORTCUTS['clear_cart'],
        ]);

        parent::__construct($title, $message, $code, $previous);
    }

    public static function alreadySettled(): static
    {
        return (new static(
            __('pos.draft_already_settled'),
            __('pos.draft_already_settled_hint', [
                'key' => PosTerminal::SHORTCUTS['clear_cart'],
            ])
        ))->asConflict();
    }

    public static function notFound(): static
    {
        return new static(__('pos.draft_not_found'), __('pos.draft_not_found_hint'));
    }
}
