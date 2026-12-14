<?php

declare(strict_types=1);

use App\Http\ApplicationFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

(new ApplicationFactory())->create()->run();
