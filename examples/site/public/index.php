<?php

// Every URL that isn't a file in public/ comes here (nginx: try_files $uri /index.php?$query_string;).
// With Composer: require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../../../src/Autoloader.php';
\Lyn\Autoloader::register();

\Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')->run();
