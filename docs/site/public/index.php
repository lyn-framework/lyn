<?php

// The documentation site: renders ../*.md (this folder's parent is docs/). Every URL that isn't a file in
// public/ comes here. Run it with: php bin/lyn serve docs/site
require __DIR__ . '/../../../src/Autoloader.php';
\Lyn\Autoloader::register();

\Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')->run();
