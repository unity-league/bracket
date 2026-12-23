<?php

namespace Unity\Bracket\Providers;

use Illuminate\Support\ServiceProvider;
use Unity\Bracket\Manager;

class UnityBracketServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('unity.bracket', fn () => new Manager);
    }
}
