<?php

namespace App\Exceptions;

use Exception;
use Throwable;

/**
 * Base exception for expected, localized domain and business-rule rejections.
 */
abstract class BusinessLogicException extends Exception
{
    protected bool $conflict = false;

    /** @var array<string, mixed> */
    protected array $contextData = [];

    public function __construct(
        protected string $title = '',
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getTitle(): string
    {
        return $this->title ?: __('app.operation_failed');
    }

    /**
     * Whether this rejection stems from a concurrency or state conflict (warranting warning logs).
     */
    public function isConflict(): bool
    {
        return $this->conflict;
    }

    public function asConflict(): static
    {
        $this->conflict = true;

        return $this;
    }

    /**
     * Additional structured context attached when this exception is logged or reported.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->contextData;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function withContext(array $context): static
    {
        $this->contextData = array_merge($this->contextData, $context);

        return $this;
    }
}
