<?php

namespace EvanSchleret\LaraMjml\Library;

use RuntimeException;
use Throwable;

final class Installer
{
    public function __construct(private readonly string $root) {}

    public function installed(): array
    {
        $path = $this->path('laramjml.lock');
        if (! is_file($path)) {
            return [];
        }
        $lock = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (($lock['schema'] ?? null) !== 1 || ! is_array($lock['resources'] ?? null)) {
            throw new RuntimeException('Invalid laramjml.lock.');
        }

        return $lock['resources'];
    }

    public function changed(array $record): array
    {
        $changed = [];
        foreach ($record['files'] as $file => $hash) {
            $path = $this->path($file);
            if (! is_file($path) || hash_file('sha256', $path) !== $hash) {
                $changed[] = $file;
            }
        }

        return $changed;
    }

    public function install(array $registry, array $requests, bool $dryRun = false, bool $update = false): array
    {
        $guard = fopen($this->root, 'r');
        if (! $guard || ! flock($guard, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another library operation is in progress.');
        }
        try {
            $lock = $this->path('laramjml.lock');
            $expected = ['laramjml.lock' => is_file($lock) ? hash_file('sha256', $lock) : null];
            $installed = $this->installed();
            $next = $installed;
            $writes = [];
            $pending = $requests;
            $seen = [];
            while ($pending) {
                $key = array_key_first($pending);
                $opts = $pending[$key];
                unset($pending[$key]);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $item = $registry[$key] ?? throw new RuntimeException("Unknown resource: $key");
                $previous = $installed[$key] ?? null;
                if ($previous && version_compare($item['version'], $previous['version'], '<')) {
                    throw new RuntimeException("Refusing downgrade: $key");
                }
                if ($previous && explode('.', $item['version'])[0] !== explode('.', $previous['version'])[0]) {
                    throw new RuntimeException("Incompatible major version: $key");
                }
                if (isset($opts['variant']) && $previous && ($previous['options']['variant'] ?? 'classic') !== $opts['variant']) {
                    throw new RuntimeException("Changing the installed variant of $key would overwrite the existing template.");
                }
                $options = array_replace($previous['options'] ?? [], $opts);
                $files = $this->files($key, $item, $options);
                foreach ($item['dependencies'] as $dep) {
                    $pending[$dep] ??= [];
                }
                if (isset($item['variants']) || (isset($requests[$key]) && in_array($key, ['component/button', 'component/heading'], true))) {
                    $theme = $options['theme'] ?? config('laramjml.theme', 'minimal');
                    if (isset($registry["theme/$theme"])) {
                        $pending["theme/$theme"] ??= [];
                    } elseif (! preg_match('/^[a-z0-9-]+$/D', $theme) || ! is_file($this->path("resources/laramjml/themes/$theme.json"))) {
                        throw new RuntimeException("Unknown theme: $theme");
                    }
                }
                if ($previous && ! $update && $previous['version'] !== $item['version']) {
                    throw new RuntimeException("Update $key first.");
                }
                if ($previous && array_diff_key($previous['files'], $files)) {
                    throw new RuntimeException("Review removed files before updating $key.");
                }
                if ($previous && str_starts_with($key, 'portable/')) {
                    if ($this->changed($previous)) {
                        throw new RuntimeException('Local changes detected. Preserve or resolve them before importing.');
                    }
                    if (! $update && $previous['files'] !== array_map(fn ($body) => hash('sha256', $body), $files)) {
                        throw new RuntimeException('Delivery changed. Review with --dry-run --update first.');
                    }
                }
                foreach ($files as $file => $body) {
                    $path = $this->path($file);
                    $hash = hash('sha256', $body);
                    $old = $previous['files'][$file] ?? null;
                    if ($old === $hash && is_file($path)) {
                        continue;
                    }
                    if (isset($writes[$file]) || (file_exists($path) && (! $old || ! is_file($path) || hash_file('sha256', $path) !== $old))) {
                        throw new RuntimeException("Protected local file: $file");
                    }
                    if ($old && ! file_exists($path)) {
                        throw new RuntimeException("Locally removed file: $file");
                    }
                    $expected[$file] = $old;
                    $writes[$file] = $body;
                }
                $next[$key] = ['version' => $item['version'], 'options' => $options, 'files' => array_map(fn ($body) => hash('sha256', $body), $files)];
            }
            if ($next !== $installed) {
                $writes['laramjml.lock'] = json_encode(['schema' => 1, 'resources' => $next], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
            }
            if (! $dryRun) {
                $this->commit($writes, $expected);
            }

            return array_keys($writes);
        } finally {
            fclose($guard);
        }
    }

    public function files(string $key, array $item, array $options): array
    {
        $files = $item['files'];
        if (isset($item['variants'])) {
            $id = substr($key, 9);
            $variant = $options['variant'] ?? 'classic';
            $source = $item['variants'][$variant] ?? throw new RuntimeException("Unknown variant for $key: $variant");
            $files["resources/views/emails/$id/plain.blade.php"] = $source['plain'];
            $files["resources/views/emails/$id.mjml.blade.php"] = $source['blade'];
            $files["resources/laramjml/previews/$id.json"] = json_encode($source['example'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
            foreach (['mail', 'notification'] as $type) {
                if ($options[$type] ?? false) {
                    $files += $item['integrations'][$type];
                }
            }
            if (isset($options['theme'])) {
                foreach ($files as $file => $body) {
                    if (str_ends_with($file, '.blade.php')) {
                        $files[$file] = str_replace('$mailTheme ?? []', 'array_replace([\'name\'=>'.var_export($options['theme'], true).'], $mailTheme ?? [])', $body);
                    }
                }
            }
        }

        return $files;
    }

    private function path(string $file): string
    {
        if ($file !== 'laramjml.lock' && ! preg_match('~^(resources/(views/(emails|vendor/laramjml/components)|laramjml/(copy|themes|previews|deliveries))|app/(Mail|Notifications))/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*(?:\\.[a-zA-Z0-9_-]+)+$~D', $file)) {
            throw new RuntimeException("Invalid path: $file");
        }
        $path = $this->root;
        foreach (explode('/', $file) as $segment) {
            $path .= '/'.$segment;
            if (is_link($path)) {
                throw new RuntimeException("Symbolic link in $file");
            }
        }

        return $path;
    }

    private function commit(array $writes, array $expected): void
    {
        $staged = $backups = $done = [];
        try {
            foreach ($writes as $file => $body) {
                $path = $this->path($file);
                $dir = dirname($path);
                if (! is_dir($dir) && ! mkdir($dir, 0755, true)) {
                    throw new RuntimeException("Cannot create $dir");
                }
                $tmp = $staged[$path] = tempnam($dir, '.lara-');
                if (file_put_contents($tmp, $body) !== strlen($body)) {
                    throw new RuntimeException("Cannot stage $file");
                }
                chmod($tmp, is_file($path) ? fileperms($path) & 0777 : 0644);
                $backups[$path] = is_file($path) ? file_get_contents($path) : null;
            }
            foreach (array_keys($writes) as $file) {
                $path = $this->path($file);
                clearstatcache(true, $path);
                $current = is_file($path) ? hash_file('sha256', $path) : null;
                if ($current !== $expected[$file]) {
                    throw new RuntimeException("File changed during installation: $file");
                }
                $tmp = $staged[$path];
                if (! rename($tmp, $path)) {
                    throw new RuntimeException("Cannot install $path");
                }
                $done[] = $path;
            }
        } catch (Throwable $e) {
            foreach (array_reverse($done) as $path) {
                if ($backups[$path] === null) {
                    unlink($path);
                } else {
                    file_put_contents($path, $backups[$path]);
                }
            }
            throw $e;
        } finally {
            foreach ($staged as $tmp) {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }
    }
}
