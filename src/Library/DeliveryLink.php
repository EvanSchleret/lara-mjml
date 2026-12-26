<?php

namespace EvanSchleret\LaraMjml\Library;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class DeliveryLink
{
    public static function validate(string $url): void
    {
        $origin = config('laramjml.delivery_origin', 'https://api.plywick.com');
        if (! is_string($origin) || (! preg_match('~^https://[a-z0-9.-]+$~D', $origin) && ! ($origin === 'http://127.0.0.1:8100' && app()->environment('local', 'testing'))) || ! preg_match('~^'.preg_quote($origin, '~').'/api/deliveries/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$~D', $url)) {
            throw new RuntimeException('Expected a delivery link from the configured Plywick origin.');
        }
    }

    private static function key(string $url): string
    {
        return 'laramjml:delivery:'.hash('sha256', $url);
    }

    public static function login(string $url, string $code): void
    {
        $bytes = self::download($url, $code);
        self::withFile($bytes, fn ($path) => PortableTemplate::read($path));
        if (! Cache::put(self::key($url), Crypt::encryptString($bytes), 600)) {
            throw new RuntimeException('Cannot retain delivery.');
        }
    }

    public static function installOnce(string $url, string $code, bool $dryRun, bool $update): array
    {
        return self::withFile(self::download($url, $code), fn ($path) => PortableTemplate::install($path, $dryRun, $update));
    }

    private static function download(string $url, string $code): string
    {
        self::validate($url);
        if (! preg_match('/^[a-f0-9]{64}$/D', $code)) {
            throw new RuntimeException('Invalid delivery code.');
        }
        $response = Http::withoutRedirecting()->timeout(15)->withToken($code)->withOptions(['stream' => true])->post($url);
        if (! $response->ok() || $response->header('Content-Type') !== 'application/zip') {
            throw new RuntimeException('Delivery unavailable.');
        }
        $stream = $response->resource();
        try {
            $bytes = stream_get_contents($stream, 524289);
        } finally {
            fclose($stream);
        }
        if (! $bytes || strlen($bytes) > 524288) {
            throw new RuntimeException('Invalid delivery size.');
        }

        return $bytes;
    }

    public static function ready(string $url): bool
    {
        self::validate($url);
        $encrypted = Cache::get(self::key($url));
        if (! is_string($encrypted)) {
            return false;
        }
        self::withFile(Crypt::decryptString($encrypted), fn ($path) => PortableTemplate::read($path));

        return true;
    }

    public static function forget(string $url): void
    {
        self::validate($url);
        $key = self::key($url);
        Cache::forget($key);
        if (Cache::has($key)) {
            throw new RuntimeException('Cannot clear delivery.');
        }
    }

    public static function install(string $url, bool $dryRun, bool $update): array
    {
        self::validate($url);
        $key = self::key($url);
        $encrypted = Cache::get($key);
        if (! is_string($encrypted)) {
            throw new RuntimeException('Use laramjml:login with this delivery link first.');
        }
        $files = self::withFile(Crypt::decryptString($encrypted), fn ($path) => PortableTemplate::install($path, $dryRun, $update));
        if (! $dryRun) {
            Cache::forget($key);
        }

        return $files;
    }

    private static function withFile(string $bytes, callable $action): array
    {
        $file = tmpfile();
        if (! $file) {
            throw new RuntimeException('Temporary storage unavailable.');
        }
        try {
            if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file)) {
                throw new RuntimeException('Cannot write temporary archive.');
            }

            return $action(stream_get_meta_data($file)['uri']);
        } finally {
            fclose($file);
        }
    }
}
