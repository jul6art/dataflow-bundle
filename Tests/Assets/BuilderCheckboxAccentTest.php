<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Tests\Assets;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The report builder draws its boxes in the accent (1.20): they were the browser's own blue squares, beside a palette
 * the application chose. A source guard: this bundle ships no JavaScript runner.
 */
#[CoversNothing]
final class BuilderCheckboxAccentTest extends TestCase
{
    public function testTheBoxesAreDrawnInTheAccent(): void
    {
        $css = self::file('assets/styles/dataflow.css');

        self::assertMatchesRegularExpression('/\/\* ACCENT \*\/\s*\.dataflow-checkbox \{\s*(?:\/\*[\s\S]*?\*\/\s*)?@apply [^;]*\baccent-sky-600\b/', $css);
        self::assertSame(2, substr_count(self::file('assets/controllers/report_builder_controller.js').self::file('Resources/views/report/_builder.html.twig'), 'class="dataflow-checkbox'), 'Une case du constructeur reste une case système.');
    }

    private static function file(string $path): string
    {
        $contents = file_get_contents(\dirname(__DIR__, 2).'/'.$path);
        self::assertIsString($contents);

        return $contents;
    }
}
