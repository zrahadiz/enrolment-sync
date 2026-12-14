<?php

declare(strict_types=1);

namespace App\Apply;

enum ApplyStatus: string
{
    case Applied = 'applied';
    case AlreadyApplied = 'already_applied';
    case Outdated = 'outdated';
}
