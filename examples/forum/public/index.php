<?php

// Every URL that isn't a file in public/ comes here (nginx: try_files $uri /index.php?$query_string;).
// With Composer: require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../../../src/Autoloader.php';
\Lyn\Autoloader::register();

$app = \Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json');

// The signed-in viewer and their unread counts, for every page and island (see ui/Lib/auth.lyn).
\Forum\Ui\Lib\bootContext();

$app->run();
