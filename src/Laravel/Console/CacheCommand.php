<?php

declare(strict_types=1);

namespace Lyn\Laravel\Console;

use Illuminate\Console\Command;
use Lyn\Project;

final class CacheCommand extends Command
{
    protected $signature = 'lyn:cache';

    protected $description = 'Compile every Lyn component for production and freeze the cache';

    public function handle(Project $project): int
    {
        $problems = $project->freeze();
        foreach ($problems as $problem) {
            $this->components->error($problem->getMessage());
        }
        if ($problems !== []) {
            $this->components->error('Lyn components were not cached: fix the problems above first.');
            return self::FAILURE;
        }
        $this->components->info('Lyn components cached successfully.');
        return self::SUCCESS;
    }
}
