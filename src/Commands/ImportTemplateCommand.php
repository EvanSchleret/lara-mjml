<?php

namespace EvanSchleret\LaraMjml\Commands;

use EvanSchleret\LaraMjml\Library\DeliveryLink;
use EvanSchleret\LaraMjml\Library\PortableTemplate;
use Illuminate\Console\Command;
use Throwable;

final class ImportTemplateCommand extends Command
{
    protected $signature = 'laramjml:template:import {archive} {--dry-run} {--update} {--json}';

    protected $description = 'Install a local or authorized Plywick delivery using trusted Blade templates';

    public function handle(): int
    {
        try {
            $archive = $this->argument('archive');
            $importer = str_contains($archive, '://') ? DeliveryLink::class : PortableTemplate::class;
            $files = $importer::install($archive, $this->option('dry-run'), $this->option('update'));
            if ($this->option('json')) {
                $this->line(json_encode([
                    'status' => ! $files ? 'unchanged' : ($this->option('dry-run') ? 'planned' : 'installed'),
                    'file_count' => count($files),
                ], JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            foreach ($files as $file) {
                $this->line($file);
            }
            $this->info(! $files ? 'No changes.' : ($this->option('dry-run') ? 'Dry run complete.' : 'Installed.'));

            return self::SUCCESS;
        } catch (Throwable $e) {
            if ($this->option('json')) {
                $this->line('{"status":"failed"}');
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }
}
