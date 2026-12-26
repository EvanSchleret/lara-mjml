<?php

namespace EvanSchleret\LaraMjml\Providers;

use EvanSchleret\LaraMjml\Commands\DeliveryCommand;
use EvanSchleret\LaraMjml\Commands\ImportTemplateCommand;
use EvanSchleret\LaraMjml\Commands\LibraryCommand;
use EvanSchleret\LaraMjml\Commands\LoginCommand;
use EvanSchleret\LaraMjml\Commands\MakeMjmlMailCommand;
use EvanSchleret\LaraMjml\Commands\MakeMjmlNotificationCommand;
use EvanSchleret\LaraMjml\Commands\MjmlDoctorCommand;
use EvanSchleret\LaraMjml\Commands\MjmlInstallCommand;
use EvanSchleret\LaraMjml\Commands\MjmlPreviewCommand;
use EvanSchleret\LaraMjml\Commands\TestMailCommand;
use EvanSchleret\LaraMjml\Commands\ValidateMjmlCommand;
use EvanSchleret\LaraMjml\Library\Theme;
use EvanSchleret\LaraMjml\Views\Engines\MJMLEngine;
use Illuminate\Console\Application as Artisan;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class LaraMjmlServiceProvider extends ServiceProvider
{
    /**
     * Register LaraMjml service.
     */
    public function register(): void
    {
        $this->mergeConfig();
        $this->app->bind(Theme::class, fn () => new Theme(resource_path('laramjml')));
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        View::addNamespace('laramjml', resource_path('views/vendor/laramjml'));

        $this->publishes([
            __DIR__.'/../../config/laramjml.php' => config_path('laramjml.php'),
        ]);

        if ($this->app->runningInConsole()) {
            Artisan::starting(static function (Artisan $artisan): void {
                foreach (array_keys(LibraryCommand::ACTIONS) as $action) {
                    $artisan->add(new LibraryCommand($action));
                }
            });
            $this->commands([
                ImportTemplateCommand::class,
                DeliveryCommand::class,
                LoginCommand::class,
                MjmlDoctorCommand::class,
                MjmlInstallCommand::class,
                MakeMjmlMailCommand::class,
                MakeMjmlNotificationCommand::class,
                MjmlPreviewCommand::class,
                TestMailCommand::class,
                ValidateMjmlCommand::class,
            ]);
        }

        View::getEngineResolver()->register('mjml', function () {
            return new MJMLEngine(
                View::getEngineResolver()->resolve('blade'),
                $this->app['config'],
                null,
                $this->app['events'],
            );
        });

        View::addExtension('mjml.blade.php', 'mjml');
    }

    /**
     * Merge the configuration.
     */
    private function mergeConfig(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../../config/laramjml.php', 'laramjml'
        );
    }

    /**
     * Publish the configuration.
     */
    private function publishConfig(): void
    {
        $this->publishes([
            __DIR__.'/../../config/laramjml.php' => config_path('laramjml.php'),
        ]);
    }
}
