<?php

namespace App\Support\Inventory;

/**
 * Phase 1A. Immutable report of every activation-gate check performed
 * by InventorySettingsLifecycleService::checkActivationGates() - one
 * entry per gate, each with its own pass/fail and human-readable
 * reason, plus an overall pass/fail. Deliberately a plain value object
 * (not just a bool) so a caller/UI can show *which* gate blocked
 * activation, not just that activation failed.
 */
final class ActivationGateResult
{
    /**
     * @param array<string, array{passed: bool, reason: string}> $gates
     */
    public function __construct(
        private readonly array $gates,
    ) {
    }

    public function passed(): bool
    {
        foreach ($this->gates as $gate) {
            if (!$gate['passed']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, array{passed: bool, reason: string}>
     */
    public function gates(): array
    {
        return $this->gates;
    }

    /**
     * @return string[]
     */
    public function failureReasons(): array
    {
        return array_values(array_map(
            static fn (array $gate) => $gate['reason'],
            array_filter($this->gates, static fn (array $gate) => !$gate['passed'])
        ));
    }
}
