<?php

namespace Test\EggSelector;

use Filament\Contracts\Plugin;
use Filament\Panel;

class EggSelectorPlugin implements Plugin
{
    public function getId(): string
    {
        return 'egg-selector';
    }

    public function register(Panel $panel): void {}

    public function boot(Panel $panel): void {}
}
