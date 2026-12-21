<?php

use EvanSchleret\LaraMjml\LaraMjml;
use Orchestra\Testbench\TestCase;

uses(TestCase::class);

it('renders a standalone Laravel Blade view with Pest', function () {
    $this->app['view']->addLocation(__DIR__.'/fixtures');
    $this->app['view']->share('name', 'Pest');
    $preview = LaraMjml::test('integration')->assertRenders()->assertNoMissingVariables();
    expect($preview->html())->toContain('Hello Pest');
});
