<?php

declare(strict_types=1);

namespace App\Normalisation;

use InvalidArgumentException;

final class EmailNormaliser
{
    public function normalise(string $email): string
    {
        if (!mb_check_encoding($email, 'UTF-8')) {
            throw new InvalidArgumentException('Email must be valid UTF-8.');
        }

        return mb_strtolower(trim($email), 'UTF-8');
    }
}
