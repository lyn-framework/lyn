<?php

declare(strict_types=1);

namespace Lyn\Laravel\Console;

use Illuminate\Console\Command;
use Lyn\Project;

final class ClearCommand extends Command
{
    protected $signature = 'lyn:clear';

    protected $description = 'Remove the compiled Lyn components';

    public function handle(Project $project): int
    {
        $project->clear();
        $this->components->info('Compiled Lyn components cleared successfully.');
        return self::SUCCESS;
    }
}
