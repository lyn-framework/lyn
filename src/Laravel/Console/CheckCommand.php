<?php

declare(strict_types=1);

namespace Lyn\Laravel\Console;

use Illuminate\Console\Command;
use Lyn\Cli\Reports;
use Lyn\Project;

final class CheckCommand extends Command
{
    protected $signature = 'lyn:check {--format=text : text, github (annotations for GitHub Actions) or json}';

    protected $description = 'Compile every Lyn component and report all problems (exit code 1 if any)';

    public function handle(Project $project): int
    {
        $problems = $project->check();
        [$out, $summary, $code] = Reports::check($problems, (string) $this->option('format'), count($project->files()), $project);
        $this->output->write($out);
        if ($summary !== '') {
            $code === 0 ? $this->components->info(trim($summary)) : $this->components->error(trim($summary));
        }
        return $code;
    }
}
