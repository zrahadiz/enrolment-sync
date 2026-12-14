<?php

declare(strict_types=1);

namespace App\Normalisation;

use InvalidArgumentException;

final class CourseCodeNormaliser
{
    public function normalise(string $courseCode): string
    {
        if (!mb_check_encoding($courseCode, 'UTF-8')) {
            throw new InvalidArgumentException('Course code must be valid UTF-8.');
        }

        return trim($courseCode);
    }
}
