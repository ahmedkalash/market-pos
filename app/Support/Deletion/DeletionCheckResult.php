<?php

namespace App\Support\Deletion;

use InvalidArgumentException;

readonly class DeletionCheckResult
{
    /**
     * @param  array<string, int>  $blockers  Map of blocker key => record count
     */
    private function __construct(
        public bool $canDelete,
        public array $blockers,
        public bool $canDeactivate,
        public string $entityType,
    ) {}

    public static function allowed(string $entityType, bool $canDeactivate = false): self
    {
        return new self(
            canDelete: true,
            blockers: [],
            canDeactivate: $canDeactivate,
            entityType: $entityType,
        );
    }

    /**
     * @param  array<string, int>  $blockers
     */
    public static function blocked(string $entityType, array $blockers, bool $canDeactivate = false): self
    {
        $filtered = array_filter($blockers, static fn (int $count): bool => $count > 0);

        if ($filtered === []) {
            throw new InvalidArgumentException('DeletionCheckResult::blocked() requires at least one blocker.');
        }

        return new self(
            canDelete: false,
            blockers: $filtered,
            canDeactivate: $canDeactivate,
            entityType: $entityType,
        );
    }

    /**
     * @param  array<string, int>  $dependencyCounts
     */
    public static function fromDependencyCounts(string $entityType, array $dependencyCounts, bool $canDeactivate = false): self
    {
        $blockers = array_filter($dependencyCounts, static fn (int $count): bool => $count > 0);

        if ($blockers === []) {
            return self::allowed($entityType, $canDeactivate);
        }

        return self::blocked($entityType, $blockers, $canDeactivate);
    }

    public function hasBlocker(string $key): bool
    {
        return isset($this->blockers[$key]) && $this->blockers[$key] > 0;
    }

    /**
     * Format a human-readable localized explanation of all blocking dependencies,
     * optionally appending a deactivation guidance hint.
     */
    public function formattedBlockersMessage(): string
    {
        if (empty($this->blockers)) {
            return '';
        }

        $parts = [];

        foreach ($this->blockers as $key => $count) {
            $translationKey = "deletion.blockers.{$key}";
            $translated = __($translationKey, ['count' => $count]);

            $parts[] = $translated !== $translationKey
                ? $translated
                : "{$count} {$key}";
        }

        $separator = app()->getLocale() === 'ar' ? '، ' : ', ';
        $message = __('deletion.blocked_body', [
            'reasons' => implode($separator, $parts),
        ]);

        if ($this->canDeactivate) {
            $message .= ' '.__('deletion.deactivate_instead_hint');
        }

        return $message;
    }
}
