<?php

use EvanSchleret\LaraMjml\Providers\LaraMjmlServiceProvider;
use EvanSchleret\LaraMjml\Views\Engines\MJMLEngine;
use Orchestra\Testbench\TestCase;

class BladeCommandIntegrationTest extends TestCase
{
    private string $root;

    private string $views;

    protected function getPackageProviders($app)
    {
        return [LaraMjmlServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/lara-mjml-blade-'.bin2hex(random_bytes(6));
        $this->views = $this->root.'/resources/views';
        $this->beforeApplicationDestroyed(fn () => $this->app['files']->deleteDirectory($this->root));

        $this->app->getNamespace();
        $this->app->setBasePath($this->root);
        $this->artisan('laramjml:install')->assertExitCode(0);
        $this->app['view']->getFinder()->prependLocation($this->views);
    }

    public function test_preview_renders_generated_sections_and_data(): void
    {
        $output = $this->root.'/preview.html';
        $this->artisan('laramjml:preview', [
            'view' => 'emails.example',
            '--data' => '{"name":"Ada"}',
            '--output' => $output,
            '--no-open' => true,
        ])->assertExitCode(0);

        $html = file_get_contents($output);
        $this->assertStringContainsString('<html', strtolower($html));
        $this->assertStringContainsString('Hello Ada', $html);
        $this->assertStringNotContainsString('<mj-text', $html);
    }

    public function test_validation_renders_the_generated_layout_before_strict_validation(): void
    {
        $this->artisan('laramjml:validate', [
            '--path' => [$this->views.'/emails/example.mjml.blade.php'],
            '--render' => true,
            '--data' => '{"name":"Ada"}',
        ])->expectsOutput('Validated 1 template(s): 1 passed, 0 failed.')->assertExitCode(0);
    }

    public function test_nested_mjml_layout_is_compiled_once_and_the_application_factory_is_unchanged(): void
    {
        $factory = $this->app['view'];
        $factory->share('recipient', 'Ada');
        $factory->share('signature', 'Team');
        $layout = $this->views.'/layouts/base.mjml.blade.php';
        copy($this->views.'/layouts/mjml.blade.php', $layout);
        file_put_contents($this->views.'/emails/footer.blade.php', '<mj-text>{{ $signature }}</mj-text>');
        file_put_contents($this->views.'/emails/child.blade.php', <<<'BLADE'
@extends('layouts.base')
@section('content')
<mj-text>Hello {{ $recipient }}</mj-text>
@include('emails.footer')
@endsection
BLADE);

        $output = $this->root.'/child.html';
        $this->artisan('laramjml:preview', [
            'view' => 'emails.child',
            '--data' => '{"__env":null}',
            '--output' => $output,
            '--no-open' => true,
        ])->assertExitCode(0);

        $html = file_get_contents($output);
        $this->assertStringContainsString('Hello Ada', $html);
        $this->assertStringContainsString('Team', $html);
        $this->assertSame(1, substr_count(strtolower($html), '<html'));
        $this->assertSame($factory, $factory->getShared()['__env']);
        $this->assertInstanceOf(MJMLEngine::class, $factory->getEngineFromPath($layout));
        $this->assertSame([], $factory->getSections());
    }

    public function test_validation_passes_blade_data_to_the_validator(): void
    {
        $path = $this->views.'/emails/named.mjml.blade.php';
        file_put_contents($path, <<<'BLADE'
@extends('layouts.mjml')
@section('content')
<mj-text>{{ $name }}</mj-text>
@endsection
BLADE);

        $this->artisan('laramjml:validate', [
            '--path' => [$path],
            '--render' => true,
        ])->assertExitCode(1);

        $this->artisan('laramjml:validate', [
            '--path' => [$path],
            '--render' => true,
            '--data' => '{"name":"Ada"}',
        ])->assertExitCode(0);
    }

    public function test_a_failed_view_does_not_leak_sections_to_the_next_file(): void
    {
        file_put_contents($this->views.'/emails/broken.mjml.blade.php', <<<'BLADE'
@section('content', '<mj-invalid />')
@include('emails.missing')
BLADE);
        $this->artisan('laramjml:validate', [
            '--path' => [$this->views.'/emails'],
            '--render' => true,
        ])->expectsOutput('Validated 2 template(s): 1 passed, 1 failed.')->assertExitCode(1);

        $this->assertSame([], $this->app['view']->getSections());
    }
}
