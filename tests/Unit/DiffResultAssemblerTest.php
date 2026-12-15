<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Diff\DiffResultAssembler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DiffResultAssemblerTest extends TestCase
{
    public function testNewerSharedPersonChangeUpgradesAnUnchangedRow(): void
    {
        $row = $this->workspaceRow();
        $result = (new DiffResultAssembler())->assemble($row);

        self::assertSame(4, $result['line']);
        self::assertSame('update', $result['action']);
        self::assertSame('ok', $result['reason']);
        self::assertSame(['status' => 'active'], $result['details']['enrolment']);
        self::assertSame(
            '2026-01-01T00:00:00.000000+00:00',
            $result['details']['person']['before']['source_updated_at'],
        );
        self::assertSame('New', $result['details']['person']['after']['first_name']);
        self::assertSame(2, $result['details']['person']['owner_line']);
        self::assertTrue($result['details']['person']['affects_all_enrolments']);
    }

    public function testEqualPersonTimestampPreservesStoredPerson(): void
    {
        $row = $this->workspaceRow();
        $row['source_updated_at'] = '2026-01-01T00:00:00.000000+00:00';
        $result = (new DiffResultAssembler())->assemble($row);

        self::assertSame('unchanged', $result['action']);
        self::assertArrayNotHasKey('person', $result['details']);
    }

    public function testSkippedRowsDoNotIncludeSharedPersonChanges(): void
    {
        $row = $this->workspaceRow();
        $row['action'] = 'skip';
        $row['reason'] = 'stale_source';
        $result = (new DiffResultAssembler())->assemble($row);

        self::assertSame('skip', $result['action']);
        self::assertSame('stale_source', $result['reason']);
        self::assertArrayNotHasKey('person', $result['details']);
    }

    public function testMalformedWorkspaceDetailsAreRejected(): void
    {
        $row = $this->workspaceRow();
        $row['details'] = 'null';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Diff workspace contains invalid details.');
        (new DiffResultAssembler())->assemble($row);
    }

    /** @return array<string, mixed> */
    private function workspaceRow(): array
    {
        return [
            'line' => 4,
            'action' => 'unchanged',
            'reason' => 'ok',
            'details' => '{"enrolment":{"status":"active"}}',
            'person_line' => 2,
            'first_name' => 'New',
            'last_name' => 'Person',
            'source_updated_at' => '2026-01-02T00:00:00.000000+00:00',
            'before_json' => '{"first_name":"Old","last_name":"Person",'
                . '"source_updated_at":"2026-01-01T13:00:00+13:00"}',
        ];
    }
}
