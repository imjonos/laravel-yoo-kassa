<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Test\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;
}
