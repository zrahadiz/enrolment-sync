<?php

declare(strict_types=1);

namespace App\Diff;

use App\Domain\ImportAction;
use App\Domain\NormalisedEnrolment;
use App\Domain\ReasonCode;
use DateTimeImmutable;

final class EnrolmentDiffCalculator
{
    /**
     * @param array<string, mixed> $snapshot
     * @return array{action: string, reason: string, details: array<string, mixed>}
     */
    public function calculate(NormalisedEnrolment $incoming, array $snapshot): array
    {
        $after = [
            'role' => $incoming->role,
            'status' => $incoming->status,
            'starts_at' => $this->format($incoming->startsAt),
            'ends_at' => $this->format($incoming->endsAt),
            'source_updated_at' => $this->format($incoming->sourceUpdatedAt),
        ];

        if ($snapshot['enrolment_id'] === null) {
            return [
                'action' => ImportAction::Create->value,
                'reason' => ReasonCode::Ok->value,
                'details' => ['enrolment' => ['before' => null, 'after' => $after]],
            ];
        }

        $before = [
            'role' => $snapshot['role'],
            'status' => $snapshot['status'],
            'starts_at' => $this->snapshotDate($snapshot['starts_at']),
            'ends_at' => $this->snapshotDate($snapshot['ends_at']),
            'source_updated_at' => $this->snapshotDate($snapshot['enrolment_updated_at']),
        ];
        $details = ['enrolment' => ['before' => $before, 'after' => $after]];
        if ($after['source_updated_at'] < $before['source_updated_at']) {
            $details['explanation'] = 'Source timestamp is older than the stored enrolment.';
            return [
                'action' => ImportAction::Skip->value,
                'reason' => ReasonCode::StaleSource->value,
                'details' => $details,
            ];
        }
        if ($after['source_updated_at'] === $before['source_updated_at'] && $after !== $before) {
            $details['explanation'] = 'Source timestamp is equal but enrolment values differ.';
            return [
                'action' => ImportAction::Skip->value,
                'reason' => ReasonCode::StaleSource->value,
                'details' => $details,
            ];
        }

        return [
            'action' => $after === $before ? ImportAction::Unchanged->value : ImportAction::Update->value,
            'reason' => ReasonCode::Ok->value,
            'details' => $details,
        ];
    }

    private function snapshotDate(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Snapshot contains an invalid timestamp.');
        }
        return $this->format(new DateTimeImmutable($value));
    }

    private function format(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }
}
