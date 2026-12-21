<?php

use EvanSchleret\LaraMjml\LaraMjml;
use EvanSchleret\LaraMjml\Providers\LaraMjmlServiceProvider;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase;

class MailSuiteTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LaraMjmlServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir().'/mail-suite-'.bin2hex(random_bytes(8));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($root));
        $this->app->getNamespace();
        $this->app->setBasePath($root);
        File::ensureDirectoryExists(resource_path('views'));
        File::ensureDirectoryExists(resource_path('mail/scenarios/booking'));
        $this->app['view']->getFinder()->prependLocation(resource_path('views'));
        File::put(resource_path('views/booking.mjml.blade.php'), '<mjml><mj-body><mj-section><mj-column><mj-text>{{ app()->getLocale() }} {{ $name }} @foreach($seats as $seat){{ $seat }} @endforeach</mj-text><mj-image src="cid:logo" /></mj-column></mj-section></mj-body></mjml>');
        File::put(resource_path('views/plain.blade.php'), 'Hello {{ $name }}');
        File::put(resource_path('logo.gif'), base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=='));
        File::put(resource_path('mail/scenarios/booking/solo.json'), '{"name":"Ada","seats":["A1"]}');
        config(['laramjml.testing' => ['booking' => ['rules' => ['name' => 'required|string', 'seats.*' => 'string'], 'text' => 'plain', 'inline' => ['logo' => 'logo.gif'], 'contains' => ['solo' => ['A1']]]]]);
    }

    public function test_local_suite(): void
    {
        $this->assertSame(0, Artisan::call('laramjml:test', ['--locale' => ['fr', 'en'], '--record' => true, '--format' => 'json']));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(2, $report['results']);
        $this->assertGreaterThan(0, $report['results'][0]['mime_bytes']);
        LaraMjml::test('booking')->scenario('solo')->locale('fr')->assertValidContract()->assertRenders()->assertHasPlainText()->assertHasInlineImage('logo')->assertNoMissingVariables()->assertMatchesSnapshot();
        $this->assertSame('en', app()->getLocale());
        File::put(resource_path('mail/scenarios/booking/solo.json'), '{"name":"Changed","seats":["A1"]}');
        $this->assertSame(1, Artisan::call('laramjml:test', ['--record' => true, '--format' => 'github']));
        $output = Artisan::output();
        $this->assertStringContainsString('::error file=resources/mail/scenarios/booking/solo.json', $output);
        $this->assertStringContainsString('snapshot mismatch', $output);
    }

    public function test_reports_all_errors(): void
    {
        File::put(resource_path('mail/scenarios/booking/invalid.json'), '{');
        File::put(resource_path('mail/scenarios/booking/solo.json'), '{"name":"SECRET","seats":[false]}');
        $this->assertSame(1, Artisan::call('laramjml:test', ['--format' => 'junit']));
        $this->assertStringNotContainsString('SECRET', $output = Artisan::output());
        $this->assertCount(2, simplexml_load_string($output)->xpath('//failure'));
        $this->assertSame(1, Artisan::call('laramjml:test', ['view' => 'none']));
        $this->assertSame(2, Artisan::call('laramjml:test', ['--format' => 'unsupported']));
    }

    public function test_mailable_with_in_memory_transport(): void
    {
        $mail = (new Mailable)->html('<p>Hello</p>')->text('plain', ['name' => 'Ada']);
        LaraMjml::mailable($mail)->assertRenders()->assertHasPlainText()->assertValidMime();
    }

    public function test_strict_compilation_and_locale_restoration_on_failure(): void
    {
        File::put(resource_path('views/booking.mjml.blade.php'), '<mjml><mj-body><mj-invalid /></mj-body></mjml>');
        $this->assertSame(1, Artisan::call('laramjml:test', ['--locale' => ['de']]));
        $this->assertStringContainsString('Invalid MJML', Artisan::output());
        $this->assertSame('en', app()->getLocale());
    }

    public function test_no_false_green_when_an_asset_is_missing_or_a_budget_is_exceeded(): void
    {
        config(['laramjml.testing' => ['booking' => ['rules' => ['name' => 'required']]]]);
        $this->assertSame(1, Artisan::call('laramjml:test'));
        $this->assertStringContainsString('Missing inline image', Artisan::output());
        config(['laramjml.testing' => ['booking' => ['inline' => ['logo' => 'logo.gif'], 'max_mime_bytes' => 1]]]);
        $this->assertSame(1, Artisan::call('laramjml:test'));
        $this->assertStringContainsString('Message too large', Artisan::output());
    }

    public function test_invalid_json_does_not_skip_a_valid_sibling(): void
    {
        File::put(resource_path('mail/scenarios/booking/broken.json'), '[]');
        $this->assertSame(1, Artisan::call('laramjml:test', ['--format' => 'json']));
        $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $result['tests']);
        $this->assertSame(1, $result['failures']);
        $this->assertSame(0, Artisan::call('laramjml:test', ['view' => 'booking', '--scenario' => 'solo', '--format' => 'github']));
        $this->assertStringContainsString('PASS booking', Artisan::output());
    }

    public function test_refuses_unsafe_names(): void
    {
        $this->expectException(RuntimeException::class);
        LaraMjml::test('booking')->scenario('../secrets');
    }

    public function test_missing_blade_variable_is_reported_without_exposing_data(): void
    {
        File::put(resource_path('mail/scenarios/booking/solo.json'), '{"name":"PRIVATE"}');
        $this->assertSame(1, Artisan::call('laramjml:test', ['--format' => 'github']));
        $out = Artisan::output();
        $this->assertStringContainsString('Blade rendering failed', $out);
        $this->assertStringNotContainsString('PRIVATE', $out);
    }
}
