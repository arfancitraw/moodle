<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

/**
 * Outcome for a single CSV data row after validation and diffing.
 */
final readonly class RowOutcome
{
    /**
     * @param array<string, array{old: string, new: string}> $changes
     * @param array<string, string> $rawFields
     */
    public function __construct(
        public int $line,
        public RowAction $action,
        public ReasonCode $reason,
        public string $detail = '',
        public ?NormalizedRow $row = null,
        public array $changes = [],
        public array $rawFields = [],
    ) {
    }

    /**
     * Format the outcome to the exact CLI JSON row shape.
     *
     * @return array{line: int, action: string, reason: string}
     */
    public function toCliArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
        ];
    }
}
