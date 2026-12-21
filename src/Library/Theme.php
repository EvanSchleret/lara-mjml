<?php

namespace EvanSchleret\LaraMjml\Library;

use InvalidArgumentException;

final class Theme
{
    public function __construct(private readonly string $directory) {}

    public function copy(string $id, ?string $locale = null): array
    {
        if (! preg_match('~^[a-z0-9-]+/[a-z0-9-]+$~D', $id)) {
            throw new InvalidArgumentException('Invalid template name.');
        }
        $messages = $this->read('copy/'.$id);
        $language = strtolower(substr($locale ?? app()->getLocale(), 0, 2));

        return $messages[$language] ?? $messages['en'];
    }

    public function resolve(array $options = []): array
    {
        $name = $options['name'] ?? config('laramjml.theme', 'minimal');
        $style = array_replace([
            'name' => config('app.name') ?: 'LaraMJML', 'width' => '600px', 'logo' => null, 'address' => null, 'support_email' => null, 'socials' => [],
            'secondary' => '#475569', 'success' => '#15803d', 'warning' => '#92400e', 'error' => '#b91c1c', 'neutral' => '#334155',
        ], $this->tokens($name), array_filter(config('laramjml.brand', []), fn ($value) => $value !== null), $options['brand'] ?? []);
        foreach (['primary', 'secondary', 'success', 'warning', 'error', 'neutral', 'text', 'muted', 'background', 'surface'] as $color) {
            if (! preg_match('/^#[a-f0-9]{6}$/iD', $style[$color])) {
                throw new InvalidArgumentException("Invalid color: $color");
            }
        }
        if ($style['logo']) {
            self::url($style['logo']);
        }
        foreach ($style['socials'] as $url) {
            self::url($url);
        }

        return $style;
    }

    public static function url(string $value): string
    {
        if (! filter_var($value, FILTER_VALIDATE_URL) || ! in_array(parse_url($value, PHP_URL_SCHEME), ['https', 'http'], true)) {
            throw new InvalidArgumentException('Expected an absolute HTTP or HTTPS URL.');
        }

        return $value;
    }

    private function tokens(string $name, array $parents = []): array
    {
        if (! preg_match('/^[a-z0-9-]+$/D', $name) || in_array($name, $parents, true)) {
            throw new InvalidArgumentException("Invalid or circular theme: $name");
        }
        $theme = $this->read('themes/'.$name);
        $base = isset($theme['extends']) ? $this->tokens($theme['extends'], [...$parents, $name]) : [];

        return array_replace($base, $theme['tokens'] ?? $theme);
    }

    private function read(string $path): array
    {
        $file = "$this->directory/$path.json";
        if (! is_file($file)) {
            throw new InvalidArgumentException("Missing library resource: $path");
        }

        return json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
    }
}
