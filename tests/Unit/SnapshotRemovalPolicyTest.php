<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Import\SnapshotRemovalPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SnapshotRemovalPolicyTest extends TestCase
{
    public function testCleanAndDuplicateRowsAllowRemovals(): void
    {
        $rows = [
            ['action' => 'create', 'reason' => 'ok'],
            ['action' => 'unchanged', 'reason' => 'ok'],
            ['action' => 'skip', 'reason' => 'duplicate_in_file'],
        ];
        self::assertSame('allowed', (new SnapshotRemovalPolicy())->assess($rows));
    }

    public function testInvalidConflictingAndStaleRowsWithholdRemovals(): void
    {
        $policy = new SnapshotRemovalPolicy();
        $problems = [
            ['action' => 'skip', 'reason' => 'invalid_email'],
            ['action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            ['action' => 'skip', 'reason' => 'stale_source'],
        ];
        foreach ($problems as $problem) {
            self::assertSame('withheld', $policy->assess([
                ['action' => 'update', 'reason' => 'ok'],
                $problem,
            ]));
        }
    }

    public function testEmptySnapshotRequiresSeparateHandling(): void
    {
        self::assertSame('empty', (new SnapshotRemovalPolicy())->assess([]));
    }

    public function testConsumesRowsFromAnIterator(): void
    {
        $rows = (static function (): \Generator {
            yield ['action' => 'create', 'reason' => 'ok'];
            yield ['action' => 'skip', 'reason' => 'stale_source'];
        })();
        self::assertSame('withheld', (new SnapshotRemovalPolicy())->assess($rows));
    }

    public function testUnclassifiedRowsCannotBeAssessed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SnapshotRemovalPolicy())->assess([['action' => null, 'reason' => null]]);
    }
}
