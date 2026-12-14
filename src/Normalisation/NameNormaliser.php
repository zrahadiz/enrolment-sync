<?php

declare(strict_types=1);

namespace App\Normalisation;

use InvalidArgumentException;
use Normalizer;

final class NameNormaliser
{
    public function normalise(string $name): string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException('Name must be valid UTF-8.');
        }

        $normalised = Normalizer::normalize($name, Normalizer::FORM_C);
        if ($normalised === false) {
            throw new InvalidArgumentException('Name could not be normalised.');
        }

        $collapsed = preg_replace('/[\s\p{Z}]+/u', ' ', $normalised);
        if ($collapsed === null) {
            throw new InvalidArgumentException('Name could not be normalised.');
        }

        return trim($collapsed);
    }
}
