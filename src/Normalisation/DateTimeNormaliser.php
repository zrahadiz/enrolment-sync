<?php

declare(strict_types=1);

namespace App\Normalisation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class DateTimeNormaliser
{
    public function normalise(string $value): DateTimeImmutable
    {
        $value = trim($value);
        if (!preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?\z/D', $value, $parts)) {
            throw new InvalidArgumentException('Timestamp must be an offset-free local date and time.');
        }

        $local = $parts[1] . '.' . str_pad($parts[2] ?? '', 6, '0');
        $utc = new DateTimeZone('UTC');
        $wallTime = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u', $local, $utc);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $wallTime === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $wallTime->format('Y-m-d\TH:i:s.u') !== $local
            || substr($local, 0, 4) === '0000'
        ) {
            throw new InvalidArgumentException('Timestamp is not a valid calendar date and time.');
        }

        $auckland = new DateTimeZone('Pacific/Auckland');
        $timestamp = $wallTime->getTimestamp();
        $transitions = $auckland->getTransitions($timestamp - 172800, $timestamp + 172800);
        $offsets = array_unique(array_column($transitions, 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $candidate = $wallTime->modify(sprintf('%+d seconds', -$offset));
            if ($candidate->setTimezone($auckland)->format('Y-m-d\TH:i:s.u') === $local) {
                $matches[] = $candidate;
            }
        }

        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Timestamp is nonexistent or ambiguous in Pacific/Auckland.');
        }

        return $matches[0];
    }
}
