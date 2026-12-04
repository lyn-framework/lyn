<?php

declare(strict_types=1);

namespace Lyn\Laravel\Console;

use Illuminate\Console\Command;
use Lyn\Cli\Reports;
use Lyn\Project;

final class ListCommand extends Command
{
    protected $signature = 'lyn:list {--json : Output JSON}';

    protected $description = 'List Lyn components, and the server functions the browser can call';

    public function handle(Project $project): int
    {
        $project->refresh();
        $this->output->write(Reports::list($project, (bool) $this->option('json')));
        return self::SUCCESS;
    }
}
