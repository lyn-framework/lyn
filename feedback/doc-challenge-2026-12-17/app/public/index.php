<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

\Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')
    ->use(new \Lyn\Http\SecurityHeaders())
    ->run();