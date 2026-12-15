<?php

namespace Tests\Feature\Localization;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class TranslationFileEncodingTest extends TestCase
{
    public function test_php_translation_files_do_not_emit_output_before_responses(): void
    {
        foreach (File::allFiles(resource_path('lang')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            ob_start();

            try {
                $translations = require $file->getPathname();
                $output = ob_get_clean();
            } catch (\Throwable $exception) {
                ob_end_clean();

                throw $exception;
            }

            $this->assertSame('', $output, "{$file->getPathname()} emitted bytes while loading.");
            $this->assertIsArray($translations);
        }
    }
}
