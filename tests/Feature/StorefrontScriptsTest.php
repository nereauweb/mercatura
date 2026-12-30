<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** Runs the storefront's JavaScript unit tests (tests/js, node:test, no dependency) with the suite. */
final class StorefrontScriptsTest extends TestCase
{
    public function test_javascript_unit_tests_pass(): void
    {
        if (! Process::run('node --version')->successful()) {
            $this->markTestSkipped('node is not installed');
        }
        $result = Process::path(base_path())->run('node --test tests/js/*.test.mjs');

        $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
    }
}
