<?php

namespace Unity\Bracket\Tests;

use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Unity\Bracket\Providers\UnityBracketServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [UnityBracketServiceProvider::class];
    }
}
