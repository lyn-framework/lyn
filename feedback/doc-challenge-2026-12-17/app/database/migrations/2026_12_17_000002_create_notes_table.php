<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('notes', static function (Table $t): void {
            $t->id();
            $t->string('body');
            $t->timestamps();
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        Schema::dropIfExists('notes');
    },
];
