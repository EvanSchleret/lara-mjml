<?php

namespace EvanSchleret\LaraMjml\Library;

use Com\Tecnick\Barcode\Barcode;
use Illuminate\Mail\Message;
use Plywick\Runtime\PortablePlan;
use Plywick\Runtime\VisualPlan;
use RuntimeException;
use ZipArchive;

final class PortableTemplate
{
    public static function read(string $file): array
    {
        if (! class_exists(ZipArchive::class) || ! stream_is_local($file) || str_contains($file, '://') || ! is_file($file) || filesize($file) > 524288) {
            throw new RuntimeException('Expected a local ZIP up to 512 KiB and ext-zip.');
        }
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Cannot read delivery.');
        }
        try {
            if ($zip->numFiles !== 2) {
                throw new RuntimeException('Unexpected archive entries.');
            }
            $files = [];
            foreach (['manifest.json' => 2048, 'delivery.json' => 262144] as $name => $limit) {
                $stat = $zip->statName($name);
                if (! $stat || $stat['size'] > $limit || ($body = $zip->getFromName($name, $limit + 1)) === false || strlen($body) !== $stat['size']) {
                    throw new RuntimeException('Invalid archive entry: '.$name);
                }
                $files[$name] = $body;
            }
        } finally {
            $zip->close();
        }
        $manifest = json_decode($files['manifest.json'], true, 8, JSON_THROW_ON_ERROR);
        $raw = $files['delivery.json'];
        $plan = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (($manifest['format'] ?? null) !== 'plywick/1' || ($manifest['sha256'] ?? null) !== hash('sha256', $raw) || ($manifest['id'] ?? null) !== ($plan['id'] ?? null) || ! is_string($plan['id'] ?? null) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $plan['id'])) {
            throw new RuntimeException('Invalid manifest or checksum.');
        }
        if (! class_exists(PortablePlan::class)) {
            throw new RuntimeException('Install the optional plywick/runtime package with delivery/2 support.');
        }
        self::plan($plan);

        return [$plan['id'], $raw];
    }

    private static function plan(array $plan, ?\Closure $embed = null): PortablePlan|VisualPlan
    {
        if (in_array($plan['version'] ?? '', ['delivery/3', 'delivery/4', 'delivery/5', 'delivery/6', 'delivery/7'], true)) {
            if (! class_exists(VisualPlan::class)) {
                throw new RuntimeException('Update plywick/runtime for visual deliveries.');
            }

            return new VisualPlan($plan, $embed);
        }

        return new PortablePlan($plan);
    }

    public static function prepare(string $id, array $input, ?Message $message = null): array
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $id)) {
            throw new RuntimeException('Invalid template ID.');
        }
        $plan = json_decode(file_get_contents(resource_path("laramjml/deliveries/$id.json")), true, 32, JSON_THROW_ON_ERROR);

        $count = 0;
        $embed = static function (string $kind, string $value) use ($message, &$count): string {
            if (++$count > 20 || ! class_exists(Barcode::class) || ! extension_loaded('gd')) {
                throw new RuntimeException('Inline codes require tecnickcom/tc-lib-barcode and GD, with up to 20 codes per email.');
            }
            $qr = $kind === 'qr';
            $padding = $qr ? [-4, -4, -4, -4] : [10, 40, 10, 40];
            $barcode = (new Barcode)->getBarcodeObj($qr ? 'QRCODE,M' : 'C128', $value, -4, $qr ? -4 : 100, 'black', $padding);
            $bytes = $barcode->setBackgroundColor('white')->getPngData(false);

            return $message->embedData($bytes, 'symbol-'.$count.'.png', 'image/png');
        };

        return self::plan($plan, $message ? $embed : null)->prepare($input);
    }

    public static function install(string $file, bool $dryRun, bool $update): array
    {
        [$id,$raw] = self::read($file);
        $key = "portable/$id";
        $header = str_replace('TEMPLATE_ID', $id, <<<'BLADE'
@php($pw = \EvanSchleret\LaraMjml\Library\PortableTemplate::prepare('TEMPLATE_ID', $input))
BLADE);
        $markup = <<<'BLADE'
<mjml>
  <mj-head>
    <mj-title>{{ $pw['title'] }}</mj-title>
    <mj-attributes><mj-all font-family="Arial" /></mj-attributes>
  </mj-head>
  <mj-body width="600px" background-color="#edf0f4">
    <mj-wrapper background-color="#ffffff" padding="24px 0" border-radius="16px" border="1px solid #e2e8f0">
      <mj-section padding="6px 6% 10px"><mj-column><mj-divider align="left" padding="0" width="84px" border-width="5px" border-color="{{ $pw['accent'] }}" /></mj-column></mj-section>
      @foreach ($pw['lines'] as $line)
        <mj-section background-color="#ffffff" padding="12px 6%">
          <mj-column>
            <mj-text padding="0" align="left" font-size="{{ $line['size'] }}px" color="{{ $line['color'] }}" line-height="1.5" font-weight="{{ $line['weight'] }}">{{ $line['text'] }}</mj-text>
          </mj-column>
        </mj-section>
      @endforeach
    </mj-wrapper>
  </mj-body>
</mjml>
BLADE;
        if (in_array(json_decode($raw, true, 32, JSON_THROW_ON_ERROR)['version'], ['delivery/3', 'delivery/4', 'delivery/5', 'delivery/6', 'delivery/7'], true)) {
            $markup = '{!! $pw[\'mjml\'] !!}';
        }
        $htmlHeader = json_decode($raw, true, 32, JSON_THROW_ON_ERROR)['version'] === 'delivery/7'
            ? str_replace('$input)', '$input, $message ?? null)', $header)
            : $header;
        $files = [
            "resources/laramjml/deliveries/$id.json" => $raw,
            "resources/views/emails/plywick/$id.mjml.blade.php" => $htmlHeader."\n".$markup,
            "resources/views/emails/plywick/$id/plain.blade.php" => $header."\n{!! \$pw['plain'] !!}",
        ];

        return (new Installer(base_path()))->install([$key => ['files' => $files, 'version' => '1.0.0', 'dependencies' => []]], [$key => []], $dryRun, $update);
    }
}
