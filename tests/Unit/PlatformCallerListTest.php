<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * R-81 phase 0: every platform that ships a Dot.Files client must have a slot in the caller
 * list, or its calls are refused whatever its host is set to. Design and Tasks both ship a
 * client and were missing.
 */
class PlatformCallerListTest extends TestCase
{
    public function test_every_platform_with_a_files_client_has_a_secret_slot(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/config/ecosystem.php');

        foreach (['agents', 'design', 'projects', 'sheet', 'tasks'] as $key) {
            $this->assertStringContainsString(
                "'{$key}' => env('DOT_SERVICE_SECRET_".strtoupper($key)."')",
                $source,
                "Dot.Files has no caller slot for {$key}."
            );
        }
    }
}
