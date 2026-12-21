<?php

namespace EvanSchleret\LaraMjml\Support;

use Illuminate\Support\Facades\View;
use Illuminate\View\Factory;

final class CommandViewFactory
{
    public static function forBlade(): Factory
    {
        $factory = clone View::getFacadeRoot();
        $factory->setFinder(clone $factory->getFinder());
        $factory->addExtension('mjml.blade.php', 'blade');
        $factory->share('__env', $factory);

        return $factory;
    }
}
