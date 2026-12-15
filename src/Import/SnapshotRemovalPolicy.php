<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** Determines whether a classified snapshot can propose removals. */
final readonly class SnapshotRemovalPolicy
{
    /**
     * @param iterable<array{action: mixed, reason: mixed}> $rows
     * @return 'allowed'|'withheld'|'empty'
     */
    public function assess(iterable $rows): string
    {
        $hasRows = false;
        $withheld = false;
        foreach ($rows as $row) {
            $hasRows = true;
            $action = $row['action'];
            $reason = $row['reason'];
            if (!is_string($action) || !is_string($reason)) {
                throw new InvalidArgumentException('Snapshot rows must be fully classified.');
            }
            if ($action === 'conflict' || ($action === 'skip' && $reason !== 'duplicate_in_file')) {
                $withheld = true;
            } elseif (!in_array($action, ['create', 'update', 'unchanged', 'skip'], true)) {
                throw new InvalidArgumentException('Snapshot row has an invalid action.');
            }
        }

        return !$hasRows ? 'empty' : ($withheld ? 'withheld' : 'allowed');
    }
}
