<?php

namespace EvanSchleret\LaraMjml\Commands;

use EvanSchleret\LaraMjml\Library\PortableTemplate;
use Illuminate\Console\Command;
use Throwable;

final class ImportTemplateCommand extends Command
{
    protected $signature = 'laramjml:template:import {archive} {--dry-run} {--update}';

    protected $description = 'Install a local Plywick delivery using trusted Blade templates';

    public function handle(): int
    {
        try {
            $files = PortableTemplate::install($this->argument('archive'), $this->option('dry-run'), $this->option('update'));
            foreach ($files as $file) {
                $this->line($file);
            }
            $this->info(! $files ? 'No changes.' : ($this->option('dry-run') ? 'Dry run complete.' : 'Installed.'));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
