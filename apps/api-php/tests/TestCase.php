<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Never let a test touch the real/demo database.
        $db = config('database.connections.'.config('database.default').'.database');
        if ($db !== 'eitf_hrms_php_test') {
            $this->fail("Refusing to run tests against database '{$db}' (expected eitf_hrms_php_test).");
        }
    }
}
