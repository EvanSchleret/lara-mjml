<?php

namespace EvanSchleret\LaraMjml\Commands;

use EvanSchleret\LaraMjml\Library\Installer;
use EvanSchleret\LaraMjml\Library\Registry;
use EvanSchleret\LaraMjml\Library\Theme;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class LibraryCommand extends Command
{
    public const ACTIONS = [
        'templates' => '{--category=} {--installed} {--outdated} {--json}',
        'template:install' => '{ids?*} {--category=} {--variant=} {--theme=} {--mail} {--notification} {--dry-run}',
        'template:preview' => '{id} {--variant=classic} {--theme=minimal} {--locale=en} {--output=}',
        'template:update' => '{ids*} {--dry-run}',
        'template:diff' => '{id}',
        'component:install' => '{ids*} {--dry-run}',
        'block:install' => '{ids*} {--dry-run}',
        'layout:install' => '{ids*} {--dry-run}',
        'theme:install' => '{ids*} {--dry-run}',
        'theme:create' => '{id} {--extends=minimal}',
        'status' => '',
        'update' => '{--dry-run}',
    ];

    public function __construct(private readonly string $action)
    {
        $this->signature = 'laramjml:'.$action.' '.self::ACTIONS[$action];
        $this->description = 'LaraMJML library · '.str_replace(':', ' ', $action);
        parent::__construct();
    }

    public function handle(Registry $registry): int
    {
        try {
            $installer = new Installer(base_path());
            $installed = $installer->installed();
            if ($this->action === 'theme:create') {
                return $this->createTheme();
            }
            $items = $registry->resources();
            if ($this->action === 'templates' || $this->action === 'status') {
                $rows = [];
                foreach ($items as $key => $item) {
                    $old = $installed[$key] ?? null;
                    if ($this->action === 'status' && ! $old) {
                        continue;
                    }
                    if ($this->action === 'templates') {
                        if (! str_starts_with($key, 'template/')) {
                            continue;
                        }
                        if ($this->option('category') && ! str_starts_with($key, 'template/'.$this->option('category').'/')) {
                            continue;
                        }
                        if ($this->option('installed') && ! $old) {
                            continue;
                        }
                        if ($this->option('outdated') && (! $old || ! version_compare($item['version'], $old['version'], '>'))) {
                            continue;
                        }
                    }
                    $rows[] = ['id' => preg_replace('~^template/~', '', $key), 'installed' => $old['version'] ?? '-', 'latest' => $item['version'], 'modified' => $old ? implode(', ', $installer->changed($old)) : ''];
                }
                if ($this->action === 'templates' && $this->option('json')) {
                    $this->line(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
                } elseif ($this->action === 'templates' && $rows && $this->input->isInteractive() && stream_isatty(STDIN)) {
                    $id = \Laravel\Prompts\search('Find a template', fn (string $term) => array_values(array_filter(array_column($rows, 'id'), fn ($id) => str_contains($id, strtolower($term)))));
                    $this->line("php artisan laramjml:template:install $id");
                } else {
                    $this->table(['Resource', 'Installed', 'Latest', 'Modified files'], $rows);
                }

                return self::SUCCESS;
            }
            if ($this->action === 'template:preview') {
                return $this->preview($items);
            }
            if ($this->action === 'template:diff') {
                $key = 'template/'.$this->argument('id');
                $old = $installed[$key] ?? throw new RuntimeException('Template is not installed.');
                foreach ($installer->files($key, $items[$key], $old['options']) as $file => $body) {
                    if (! isset($old['files'][$file]) || ! is_file(base_path($file))) {
                        $this->line("Missing: $file");

                        continue;
                    }
                    $diff = new Process(['diff', '-u', base_path($file), '-']);
                    $diff->setInput($body)->run();
                    if ($diff->getExitCode() > 1) {
                        throw new RuntimeException($diff->getErrorOutput());
                    }
                    $this->line($diff->getOutput());
                }

                return self::SUCCESS;
            }
            $requests = [];
            if ($this->action === 'update') {
                $requests = array_fill_keys(array_filter(array_keys($installed), fn (string $key) => ! str_starts_with($key, 'portable/')), []);
            } else {
                $type = explode(':', $this->action)[0];
                $ids = $this->argument('ids');
                $options = [];
                if ($this->action === 'template:install') {
                    if ($this->option('category')) {
                        foreach (array_keys($items) as $key) {
                            if (str_starts_with($key, 'template/'.$this->option('category').'/')) {
                                $ids[] = substr($key, 9);
                            }
                        }
                    }
                    $options = array_filter($this->options(), fn ($value, $key) => in_array($key, ['mail', 'notification', 'variant', 'theme'], true) && $value, ARRAY_FILTER_USE_BOTH);
                }
                if (! $ids) {
                    throw new RuntimeException('Specify a valid resource or category.');
                }
                foreach ($ids as $id) {
                    if ($this->action === 'template:update' && ! isset($installed["template/$id"])) {
                        throw new RuntimeException("Not installed: $id");
                    }
                    $requests["$type/$id"] = $options;
                }
            }
            $files = $installer->install($items, $requests, $this->option('dry-run'), str_ends_with($this->action, 'update'));
            foreach ($files as $file) {
                $this->line($file);
            }
            $this->info($this->option('dry-run') ? 'Dry run complete.' : ($files ? 'Installation complete.' : 'No files changed.'));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function createTheme(): int
    {
        $name = $this->argument('id');
        $parent = $this->option('extends');
        if (! preg_match('/^[a-z0-9-]+$/D', $name)) {
            throw new RuntimeException('Invalid theme name.');
        }
        app(Theme::class)->resolve(['name' => $parent]);
        $handle = @fopen(resource_path("laramjml/themes/$name.json"), 'xb');
        if (! $handle) {
            throw new RuntimeException('Theme exists or directory is not writable.');
        }
        fwrite($handle, json_encode(['extends' => $parent, 'tokens' => (object) []], JSON_PRETTY_PRINT)."\n");
        fclose($handle);
        $this->info("Created theme $name.");

        return self::SUCCESS;
    }

    private function preview(array $items): int
    {
        $id = $this->argument('id');
        $directory = sys_get_temp_dir().'/laramjml-'.bin2hex(random_bytes(16));
        mkdir($directory, 0700);
        $finder = app('view')->getFinder();
        $original = $finder->getHints()['laramjml'] ?? [];
        $theme = app(Theme::class);
        try {
            (new Installer($directory))->install($items, ["template/$id" => ['variant' => $this->option('variant'), 'theme' => $this->option('theme')]]);
            $finder->replaceNamespace('laramjml', "$directory/resources/views/vendor/laramjml");
            $finder->flush();
            app()->instance(Theme::class, new Theme("$directory/resources/laramjml"));
            $data = json_decode(file_get_contents("$directory/resources/laramjml/previews/$id.json"), true, 32, JSON_THROW_ON_ERROR);
            $data['mailLocale'] = $this->option('locale');
            $html = view()->file("$directory/resources/views/emails/$id.mjml.blade.php", $data)->render();
            $path = $this->option('output') ?: $directory.'.html';
            $handle = @fopen($path, 'xb');
            if (! $handle) {
                throw new RuntimeException('Choose a new, writable HTML file.');
            }
            try {
                if (fwrite($handle, $html) !== strlen($html)) {
                    throw new RuntimeException('Incomplete preview file.');
                }
            } finally {
                fclose($handle);
            }
            $this->info("Preview: $path");

            return self::SUCCESS;
        } finally {
            $finder->replaceNamespace('laramjml', $original);
            $finder->flush();
            app()->instance(Theme::class, $theme);
            app('files')->deleteDirectory($directory);
        }
    }
}
