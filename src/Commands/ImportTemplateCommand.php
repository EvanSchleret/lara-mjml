<?php

namespace EvanSchleret\LaraMjml\Commands;

use EvanSchleret\LaraMjml\Library\DeliveryLink;
use EvanSchleret\LaraMjml\Library\PortableTemplate;
use Illuminate\Console\Command;
use Throwable;

final class ImportTemplateCommand extends Command
{
    protected $signature = 'laramjml:template:import {archive} {--dry-run} {--update} {--check : Verify installation without writing files} {--json}';

    protected $description = 'Install a local or authorized Plywick delivery using trusted Blade templates';

    public function handle(): int
    {
        try {
            $archive = $this->argument('archive');
            $importer = str_contains($archive, '://') ? DeliveryLink::class : PortableTemplate::class;
            $check = $this->option('check');
            $dryRun = $check || $this->option('dry-run');
            $files = $importer::install($archive, $dryRun, $check || $this->option('update'));
            $exit = $check && $files ? 2 : self::SUCCESS;
            if ($this->option('json')) {
                $this->line(json_encode([
                    'status' => ! $files ? 'unchanged' : ($dryRun ? 'planned' : 'installed'),
                    'file_count' => count($files),
                ], JSON_THROW_ON_ERROR));

                return $exit;
            }
            foreach ($files as $file) {
                $this->line($file);
            }
            $this->info(! $files ? 'No changes.' : ($dryRun ? 'Dry run complete.' : 'Installed.'));

            return $exit;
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
