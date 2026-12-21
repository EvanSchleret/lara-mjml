<?php

use EvanSchleret\LaraMjml\Library\Installer;
use EvanSchleret\LaraMjml\Library\Registry;
use EvanSchleret\LaraMjml\Library\Theme;
use EvanSchleret\LaraMjml\Providers\LaraMjmlServiceProvider;
use Orchestra\Testbench\TestCase;

class LibraryTest extends TestCase
{
    private string $root;

    private Installer $installer;

    private array $items;

    private string $file = 'resources/views/emails/test/welcome.mjml.blade.php';

    protected function getPackageProviders($app)
    {
        return [LaraMjmlServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/library-'.bin2hex(random_bytes(8));
        mkdir($this->root);
        $this->beforeApplicationDestroyed(fn () => app('files')->deleteDirectory($this->root));
        $this->app->getNamespace();
        $this->app->setBasePath($this->root);
        $this->installer = new Installer($this->root);
        $this->items = [
            'theme/minimal' => ['version' => '1.0.0', 'files' => ['resources/laramjml/themes/minimal.json' => '{}'], 'dependencies' => []],
            'template/test/welcome' => ['version' => '1.0.0', 'files' => [$this->file => 'hello'], 'dependencies' => ['theme/minimal']],
        ];
    }

    public function test_signed_install_and_rejection_of_tampering(): void
    {
        $keys = sodium_crypto_sign_keypair();
        $payload = json_encode(['schema' => 1, 'resources' => $this->items], JSON_THROW_ON_ERROR);
        $signature = base64_encode(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($keys)));
        $registry = new Registry(base64_encode(sodium_crypto_sign_publickey($keys)));
        app()->instance(Registry::class, $registry);
        config(['laramjml.registry_file' => $this->root.'/feed']);
        file_put_contents($this->root.'/feed', json_encode(compact('signature', 'payload')));
        $this->artisan('laramjml:template:install', ['ids' => ['test/welcome'], '--dry-run' => true])->assertSuccessful();
        $this->assertFileDoesNotExist(base_path('laramjml.lock'));
        $this->artisan('laramjml:template:install', ['--category' => 'test'])->assertSuccessful();
        $this->assertSame('hello', file_get_contents(base_path($this->file)));
        $this->assertCount(2, $this->installer->installed());
        $payload .= ' ';
        file_put_contents($this->root.'/feed', json_encode(compact('signature', 'payload')));
        $this->artisan('laramjml:update')->expectsOutput('Invalid registry signature.')->assertFailed();
    }

    public function test_conflicts_prevent_partial_updates_and_preserve_the_lock(): void
    {
        $request = ['template/test/welcome' => []];
        $this->installer->install($this->items, $request);
        $this->assertSame([], $this->installer->install($this->items, $request));
        $lock = file_get_contents(base_path('laramjml.lock'));
        $theme = resource_path('laramjml/themes/minimal.json');
        file_put_contents($theme, 'custom');
        $this->items['template/test/welcome']['version'] = '1.1.0';
        $this->items['template/test/welcome']['files'][$this->file] = 'updated';
        $this->items['theme/minimal']['files']['resources/laramjml/themes/minimal.json'] = 'updated theme';
        try {
            $this->installer->install($this->items, $request, false, true);
            $this->fail('Expected a conflict');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Protected local file', $exception->getMessage());
        }
        $this->assertSame('custom', file_get_contents($theme));
        $this->assertSame('hello', file_get_contents(base_path($this->file)));
        $this->assertSame($lock, file_get_contents(base_path('laramjml.lock')));
        file_put_contents($theme, '{}');
        $this->installer->install($this->items, $request, false, true);
        $this->assertSame('updated', file_get_contents(base_path($this->file)));
    }

    public function test_major_changes_and_downgrades_are_refused(): void
    {
        $request = ['template/test/welcome' => []];
        $this->installer->install($this->items, $request);
        foreach (['0.9.0' => 'Refusing downgrade', '2.0.0' => 'Incompatible major version'] as $version => $reason) {
            $this->items['template/test/welcome']['version'] = $version;
            try {
                $this->installer->install($this->items, $request, false, true);
                $this->fail('Unexpected version change');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
        }
        $this->assertSame('1.0.0', $this->installer->installed()['template/test/welcome']['version']);
    }

    public function test_a_parallel_install_cannot_enter_the_write_phase(): void
    {
        $guard = fopen($this->root, 'r');
        flock($guard, LOCK_EX);
        try {
            $this->expectExceptionMessage('Another library operation is in progress');
            $this->installer->install($this->items, ['template/test/welcome' => []]);
        } finally {
            fclose($guard);
            $this->assertFileDoesNotExist(base_path('laramjml.lock'));
        }
    }

    public function test_symbolic_links_cannot_redirect_installed_files(): void
    {
        mkdir($this->root.'/other');
        symlink($this->root.'/other', $this->root.'/resources');
        $this->expectExceptionMessage('Symbolic link');
        $this->installer->install($this->items, ['theme/minimal' => []]);
    }

    public function test_invalid_paths_are_refused(): void
    {
        $this->items['theme/minimal']['files'] = ['resources/laramjml/themes/../../evil.php' => ''];
        $this->expectExceptionMessage('Invalid path');
        $this->installer->install($this->items, ['theme/minimal' => []]);
    }

    public function test_untracked_files_are_not_adopted(): void
    {
        mkdir(dirname(base_path($this->file)), 0755, true);
        file_put_contents(base_path($this->file), 'custom');
        $this->expectExceptionMessage('Protected local file');
        $this->installer->install($this->items, ['template/test/welcome' => []]);
    }

    public function test_theme_overrides_are_local_and_cycles_are_refused(): void
    {
        $this->installer->install($this->items, ['theme/minimal' => []]);
        $base = resource_path('laramjml');
        file_put_contents("$base/themes/minimal.json", json_encode(array_fill_keys(['primary', 'muted', 'text', 'surface', 'background'], '#abcdef')));
        $this->artisan('laramjml:theme:create', ['id' => 'child'])->assertSuccessful();
        $resolver = new Theme($base);
        $this->assertSame('#123456', $resolver->resolve(['name' => 'child', 'brand' => ['primary' => '#123456']])['primary']);
        $this->assertSame('#abcdef', $resolver->resolve(['name' => 'child'])['primary']);
        file_put_contents("$base/themes/child.json", '{"extends":"child"}');
        $this->expectExceptionMessage('circular theme');
        $resolver->resolve(['name' => 'child']);
    }
}
