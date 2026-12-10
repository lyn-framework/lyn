<?php

declare(strict_types=1);

require __DIR__ . '/../../src/Autoloader.php';
\Lyn\Autoloader::register();

\Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')
    ->use(new \Lyn\Http\SecurityHeaders())
    ->run();
