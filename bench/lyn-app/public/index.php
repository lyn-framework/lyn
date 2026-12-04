<?php

// Lyn without any framework: one front controller.

require __DIR__ . '/../../../src/Autoloader.php';
\Lyn\Autoloader::register();

use Lyn\Lyn;
use Lyn\Project;

$project = new Project([__DIR__ . '/../ui' => 'Bench\Ui'], __DIR__ . '/../cache', dirname(__DIR__));
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === Lyn::DEFAULT_RPC_PATH) {
    Lyn::serveRpc($project);
    return;
}
if ($path === '/lyn.js') {
    header('Content-Type: application/javascript');
    readfile(__DIR__ . '/../../../runtime/lyn.js');
    return;
}
echo Lyn::renderPage($project, 'Bench\Ui\Shop\Shop', title: 'Shop');
