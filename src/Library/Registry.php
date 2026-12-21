<?php

namespace EvanSchleret\LaraMjml\Library;

use RuntimeException;

final class Registry
{
    private const URL = 'https://raw.githubusercontent.com/EvanSchleret/lara-mjml-templates/main/registry.signed.json';

    private const PUBLIC_KEY = 'RyLbPbh3keEJBW37w7ToFi8xQLd5UDqci8VvuD/pNKM=';

    public function __construct(private readonly string $publicKey = self::PUBLIC_KEY) {}

    public function resources(): array
    {
        $file = config('laramjml.registry_file');
        if ($file && ! is_file($file)) {
            throw new RuntimeException('LARAMJML_REGISTRY_FILE must be a local registry file.');
        }
        $context = stream_context_create(['http' => ['timeout' => 12, 'follow_location' => 0, 'header' => 'User-Agent: LaraMJML']]);
        $contents = @file_get_contents($file ?: self::URL, false, $context, 0, 8388608);
        if (! $contents) {
            throw new RuntimeException('Cannot read the template registry. Check connectivity or LARAMJML_REGISTRY_FILE.');
        }

        return $this->verify($contents);
    }

    public function verify(string $contents): array
    {
        $envelope = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
        $signature = base64_decode($envelope['signature'] ?? '', true);
        $payload = $envelope['payload'] ?? '';
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('Enable ext-sodium to install library resources.');
        }
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($signature, $payload, base64_decode($this->publicKey))) {
            throw new RuntimeException('Invalid registry signature.');
        }

        $data = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        if (($data['schema'] ?? null) !== 1 || ! is_array($data['resources'] ?? null)) {
            throw new RuntimeException('Incompatible registry format.');
        }

        return $data['resources'];
    }
}
