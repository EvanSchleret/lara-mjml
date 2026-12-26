<?php

use EvanSchleret\LaraMjml\Providers\LaraMjmlServiceProvider;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

class PortableImportTest extends TestCase
{
    private string $root;

    protected function getPackageProviders($app): array
    {
        return [LaraMjmlServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('Requires ext-zip');
        }
        $this->root = sys_get_temp_dir().'/plywick-'.bin2hex(random_bytes(8));
        mkdir($this->root);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->root));
        $this->app->getNamespace();
        $this->app->setBasePath($this->root);
        $this->app['view']->getFinder()->prependLocation(resource_path('views'));
    }

    private function archive(array $plan, bool $extra = false, bool $corrupt = false): string
    {
        $file = $this->root.'/test.zip';
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $raw = json_encode($plan, JSON_THROW_ON_ERROR);
        $zip->addFromString('delivery.json', $raw);
        $zip->addFromString('manifest.json', json_encode(['format' => 'plywick/1', 'id' => $plan['id'], 'sha256' => $corrupt ? 'bad' : hash('sha256', $raw)]));
        if ($extra) {
            $zip->addFromString('test.blade.php', 'untrusted');
        }
        $zip->close();

        return $file;
    }

    public function test_rejects_unexpected_files_invalid_ids_and_bad_checksums(): void
    {
        foreach ([[['id' => 'sample'], true, false], [['id' => '../bad'], false, false], [['id' => 'sample'], false, true]] as $args) {
            $this->artisan('laramjml:template:import', ['archive' => $this->archive(...$args)])->assertFailed();
        }
        $this->assertFileDoesNotExist(base_path('laramjml.lock'));
    }

    public function test_json_failure_omits_delivery_details(): void
    {
        $this->artisan('laramjml:template:import', ['archive' => 'https://example.com/private', '--json' => true])
            ->expectsOutput('{"status":"failed"}')->assertFailed();
    }

    public function test_nested_visual_delivery_preserves_local_changes(): void
    {
        if (! ($dir = getenv('PLYWICK_TEST_VECTORS')) || ! is_file($dir.'/nested.zip')) {
            $this->markTestSkipped('Generate the nested Studio vectors.');
        }
        require_once getenv('PLYWICK_TEST_RUNTIME').'/vendor/autoload.php';
        $options = ['archive' => $dir.'/nested.zip'];
        $this->artisan('laramjml:template:import', $options + ['--dry-run' => true])->assertSuccessful();
        $this->artisan('laramjml:template:import', $options + ['--dry-run' => true, '--json' => true])
            ->expectsOutputToContain('"status":"planned"')->assertSuccessful();
        $check = $options + ['--check' => true, '--json' => true];
        $this->artisan('laramjml:template:import', $check)->expectsOutputToContain('"status":"planned"')->assertExitCode(2);
        $this->assertFileDoesNotExist(base_path('laramjml.lock'));
        $this->artisan('laramjml:template:import', $options)->assertSuccessful();
        $this->artisan('laramjml:template:import', $options)->expectsOutput('No changes.')->assertSuccessful();
        $this->artisan('laramjml:template:import', $options + ['--json' => true])
            ->expectsOutput('{"status":"unchanged","file_count":0}')->assertSuccessful();
        $this->artisan('laramjml:template:import', $check)->expectsOutputToContain('"status":"unchanged"')->assertSuccessful();
        $vectors = json_decode(File::get($dir.'/vectors.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($vectors['cases'] as $case) {
            $data = ['input' => $case['data']];
            $plain = trim(view('emails.plywick.nested.plain', $data)->render());
            $html = view('emails.plywick.nested', $data)->render();
            if ($case['id'] === 'empty') {
                $this->assertSame('', $plain);
                $this->assertStringNotContainsString('Paid', $html);
            } else {
                $this->assertStringContainsString('Jamie / RE 41', $plain);
                $this->assertStringContainsString('Jamie / RE 41', $html);
                $this->assertStringNotContainsString('Mia', $html);
            }
        }
        $blade = resource_path('views/emails/plywick/nested.mjml.blade.php');
        File::put($blade, 'custom');
        $this->artisan('laramjml:template:import', $options + ['--update' => true])->assertFailed();
        $this->assertSame('custom', File::get($blade));
    }

    public function test_login_rejects_unknown_origins_without_a_request(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $this->artisan('laramjml:login', ['url' => 'https://invalid.example/api/deliveries/123'])->assertFailed();
        Http::assertNothingSent();
    }

    public function test_piped_delivery_code_is_private_and_validated_before_the_request(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 403)]);
        $url = 'https://api.plywick.com/api/deliveries/518a13cd-082a-431c-b375-558fb061c3f1';
        $tester = new CommandTester(Artisan::all()['laramjml:login']);
        $this->assertSame(1, $tester->execute(['url' => $url, '--json' => true]));
        $this->assertSame('code_stdin_required', json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR)['error']);
        $args = ['url' => $url, '--code-stdin' => true, '--json' => true];
        $tester->setInputs(['malformed-code']);
        $this->assertSame(1, $tester->execute($args));
        Http::assertNothingSent();
        $code = bin2hex(random_bytes(32));
        $tester->setInputs([$code]);
        $this->assertSame(1, $tester->execute($args));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.$code));
        $this->assertStringNotContainsString($code, $tester->getDisplay());
        $this->assertSame(['ready' => false, 'error' => 'delivery_unavailable'], json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR));
    }

    public function test_piped_login_returns_machine_readable_expiry(): void
    {
        if (! ($dir = getenv('PLYWICK_TEST_VECTORS')) || ! is_file($dir.'/logic.zip')) {
            $this->markTestSkipped('Generate the Studio visual logic vectors.');
        }
        require_once getenv('PLYWICK_TEST_RUNTIME').'/vendor/autoload.php';
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'cache.default' => 'array']);
        $url = 'https://api.plywick.com/api/deliveries/518a13cd-082a-431c-b375-558fb061c3f1';
        $code = bin2hex(random_bytes(32));
        Http::preventStrayRequests();
        Http::fake([$url => Http::response(File::get($dir.'/logic.zip'), 200, ['Content-Type' => 'application/zip'])]);
        $tester = new CommandTester(Artisan::all()['laramjml:login']);
        $tester->setInputs([$code]);
        $this->assertSame(0, $tester->execute(['url' => $url, '--code-stdin' => true, '--json' => true]));
        $this->assertSame(['ready' => true, 'ttl_seconds' => 600], json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR));
        $options = ['url' => $url, '--json' => true];
        $this->artisan('laramjml:delivery', $options)->expectsOutput('{"status":"ready"}')->assertSuccessful();
        $this->artisan('laramjml:delivery', $options + ['--forget' => true])->expectsOutput('{"status":"cleared"}')->assertSuccessful();
        $this->artisan('laramjml:delivery', $options)->expectsOutput('{"status":"missing"}')->assertExitCode(2);
        Http::assertSentCount(1);
    }

    public function test_single_use_sync_checks_installs_and_does_not_cache(): void
    {
        if (! ($dir = getenv('PLYWICK_TEST_VECTORS')) || ! is_file($dir.'/logic.zip')) {
            $this->markTestSkipped('Generate the Studio visual logic vectors.');
        }
        require_once getenv('PLYWICK_TEST_RUNTIME').'/vendor/autoload.php';
        config(['cache.default' => 'array']);
        $url = 'https://api.plywick.com/api/deliveries/518a13cd-082a-431c-b375-558fb061c3f1';
        Http::preventStrayRequests();
        Http::fake([$url => fn () => Http::response(File::get($dir.'/logic.zip'), 200, ['Content-Type' => 'application/zip'])]);
        $tester = new CommandTester(Artisan::all()['laramjml:template:import']);
        $args = ['archive' => $url, '--code-stdin' => true, '--json' => true];
        $tester->setInputs(['invalid']);
        $this->assertSame(1, $tester->execute($args));
        Http::assertNothingSent();
        foreach ([[true, 2, 'planned'], [false, 0, 'installed'], [true, 0, 'unchanged']] as [$check, $exit, $status]) {
            $code = bin2hex(random_bytes(32));
            $tester->setInputs([$code]);
            $this->assertSame($exit, $tester->execute($args + ['--check' => $check]));
            $this->assertStringNotContainsString($code, $tester->getDisplay());
            $this->assertSame($status, json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR)['status']);
            $this->artisan('laramjml:delivery', compact('url'))->assertExitCode(2);
        }
        Http::assertSentCount(3);
    }

    public function test_local_symbol_delivery_embeds_png_parts_and_keeps_text(): void
    {
        if (! ($dir = getenv('PLYWICK_TEST_VECTORS')) || ! is_file($dir.'/symbols.zip')) {
            $this->markTestSkipped('Generate the Studio symbol vectors.');
        }
        require_once getenv('PLYWICK_TEST_RUNTIME').'/vendor/autoload.php';
        Http::preventStrayRequests();
        $this->artisan('laramjml:template:import', ['archive' => $dir.'/symbols.zip'])->assertSuccessful();
        $email = new Email;
        $message = new Message($email);
        $html = view('emails.plywick.symbols', ['input' => [], 'message' => $message])->render();
        $this->assertCount(2, $email->getAttachments());
        foreach ($email->getAttachments() as $index => $part) {
            [$width, $height] = getimagesizefromstring($part->getBody());
            if ($index === 0) {
                $this->assertSame($width, $height);
            } else {
                $this->assertSame(120, $height);
                $this->assertGreaterThan($height, $width);
            }
            $this->assertSame('inline', $part->getDisposition());
            $this->assertStringStartsWith("\x89PNG", $part->getBody());
            $this->assertStringContainsString('cid:'.$part->getContentId(), $html);
        }
        $this->assertStringContainsString('PW-123', $html);
        $this->assertStringContainsString('REF-101', view('emails.plywick.symbols.plain', ['input' => []])->render());
        Http::assertNothingSent();
    }

    public function test_dynamic_rows_render_offline(): void
    {
        if (! ($dir = getenv('PLYWICK_TEST_VECTORS')) || ! is_file($dir.'/travelers.zip')) {
            $this->markTestSkipped('Generate the Studio dynamic table vectors.');
        }
        require_once getenv('PLYWICK_TEST_RUNTIME').'/vendor/autoload.php';
        Http::preventStrayRequests();
        $this->artisan('laramjml:template:import', ['archive' => $dir.'/travelers.zip'])->assertSuccessful();
        $vectors = json_decode(File::get($dir.'/vectors.json'), true, 32, JSON_THROW_ON_ERROR);
        $html = view('emails.plywick.travelers', ['input' => $vectors['cases'][1]['data']])->render();
        $this->assertStringContainsString('Mia', $html);
        $this->assertStringContainsString('<strong>2</strong>', $html);
        Http::assertNothingSent();
    }

    public function test_link_import_renders_visual_logic_offline(): void
    {
        if (! ($dir = getenv('PLYWICK_TEST_VECTORS')) || ! is_file($dir.'/logic.zip')) {
            $this->markTestSkipped('Generate the Studio visual logic vectors.');
        }
        require_once getenv('PLYWICK_TEST_RUNTIME').'/vendor/autoload.php';
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'cache.default' => 'array']);
        $url = 'https://api.plywick.com/api/deliveries/518a13cd-082a-431c-b375-558fb061c3f1';
        $code = bin2hex(random_bytes(32));
        Http::preventStrayRequests();
        Http::fake([$url => Http::response(File::get($dir.'/logic.zip'), 200, ['Content-Type' => 'application/zip'])]);
        $this->artisan('laramjml:login', compact('url'))->expectsQuestion('Single-use delivery code', $code)->assertSuccessful();
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.$code));
        $options = ['archive' => $url];
        $this->artisan('laramjml:template:import', $options + ['--dry-run' => true])->assertSuccessful();
        $this->artisan('laramjml:template:import', $options)->assertSuccessful();
        $this->artisan('laramjml:template:import', $options)->assertFailed();
        $vectors = json_decode(File::get($dir.'/vectors.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($vectors['cases'] as $case) {
            $html = view('emails.plywick.logic', ['input' => $case['data']])->render();
            $this->assertStringContainsString(match ($case['id']) {
                'family' => 'And 1 more', 'empty' => 'No seats', default => 'Paid',
            }, $html);
        }
        Http::assertSentCount(1);
    }

    public function test_visual_delivery_uses_projected_data(): void
    {
        if (! getenv('VISUAL_ZIP')) {
            $this->markTestSkipped('Set VISUAL_ZIP for browser export.');
        }
        require_once getenv('PLYWICK_TEST_RUNTIME').'/vendor/autoload.php';
        $options = ['archive' => getenv('VISUAL_ZIP')];
        $this->artisan('laramjml:template:import', $options)->assertSuccessful();
        $this->artisan('laramjml:template:import', $options)->expectsOutput('No changes.')->assertSuccessful();
        $input = ['booking' => ['seat' => '42C', 'train' => 'Local <test>']];
        $html = view('emails.plywick.email', compact('input'))->render();
        $this->assertStringContainsString('42C', $html);
        $this->assertStringNotContainsString('19B', $html);
        $this->assertStringContainsString('Local &lt;test&gt;', $html);
        $this->assertStringContainsString('42C', view('emails.plywick.email.plain', compact('input'))->render());
    }

    public function test_studio_delivery_with_optional_runtime(): void
    {
        $dir = getenv('PLYWICK_TEST_VECTORS');
        if (! $dir) {
            $this->markTestSkipped('Set PLYWICK_TEST_VECTORS for the Studio integration.');
        }
        require_once getenv('PLYWICK_TEST_RUNTIME').'/vendor/autoload.php';
        $archive = $dir.'/alpine.zip';
        $options = ['archive' => $archive];
        $this->artisan('laramjml:template:import', $options + ['--dry-run' => true])->assertSuccessful();
        $this->assertFileDoesNotExist(base_path('laramjml.lock'));
        $this->artisan('laramjml:template:import', $options)->assertSuccessful();
        $this->artisan('laramjml:template:import', $options)->expectsOutput('No changes.')->assertSuccessful();
        $vectors = json_decode(File::get($dir.'/vectors.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($vectors['cases'] as $case) {
            $data = ['input' => $case['data']];
            $this->assertSame($case['plain'], trim(view('emails.plywick.alpine_express.plain', $data)->render()));
            $html = view('emails.plywick.alpine_express', $data)->render();
            foreach ($case['lines'] as $line) {
                $this->assertStringContainsString(preg_replace('~ +~', ' ', e($line['text'])), $html);
            }
        }
        if ($browser = getenv('PLYWICK_BROWSER_ZIP')) {
            $this->artisan('laramjml:template:import', ['archive' => $browser, '--update' => true])->assertSuccessful();
            $rendered = view('emails.plywick.alpine_express', $data)->render();
            $this->assertStringContainsString('Alpine Local', $rendered);
            $this->assertStringContainsString('font-size:22px', $rendered);
        }
        $plan = $vectors['plan'];
        $plan['title'] = '@php literal {{ 4+4 }}';
        $new = ['archive' => $this->archive($plan)];
        $this->artisan('laramjml:template:import', $new)->assertFailed();
        $this->artisan('laramjml:template:import', $new + ['--update' => true])->assertSuccessful();
        $blade = resource_path('views/emails/plywick/alpine_express.mjml.blade.php');
        $this->assertStringNotContainsString($plan['title'], File::get($blade));
        $this->assertStringContainsString($plan['title'], view('emails.plywick.alpine_express', $data)->render());
        File::put($blade, 'local');
        $this->artisan('laramjml:template:import', $options + ['--update' => true])->assertFailed();
        $this->assertSame('local', File::get($blade));
    }
}
