<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Tests\Assets;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The entities of the report builder are cards, and a card is chosen as a whole (1.21). Reported by a cegeta audit on
 * 2026-12-07: each card kept the browser's own radio button inside it — the only choice cards of the application to
 * do so. The radio stays in the page, focusable and read by a screen reader; the card says it is chosen, in the
 * accent. A source guard: this bundle ships no JavaScript runner.
 */
#[CoversNothing]
final class BuilderEntityCardTest extends TestCase
{
    public function testAnEntityIsACardWithoutTheBrowsersRadio(): void
    {
        $template = self::file('Resources/views/report/_builder.html.twig');

        self::assertMatchesRegularExpression('/<label class="dataflow-choice">\s*<input type="radio" name="entity" value="\{\{ fqcn \}\}" class="dataflow-choice-input"/', $template, 'Une entité du constructeur n\'est plus une carte.');
        self::assertStringContainsString('<span class="dataflow-choice-label">', $template);

        $css = self::file('assets/styles/dataflow.css');
        self::assertMatchesRegularExpression('/\.dataflow-choice-input \{\s*@apply sr-only;/', $css, 'Le rond du navigateur reste affiché — ou disparaît aussi pour le clavier.');
        self::assertMatchesRegularExpression('/\/\* ACCENT \*\/\s*\.dataflow-choice:has\(\.dataflow-choice-input:checked\) \{\s*@apply [^;]*\bborder-sky-300\b/', $css, 'La carte choisie ne le dit pas.');
        self::assertMatchesRegularExpression('/\/\* ACCENT \*\/\s*\.dataflow-choice:has\(\.dataflow-choice-input:focus-visible\) \{\s*@apply [^;]*\bring-2\b/', $css, 'Le clavier ne voit plus quelle carte il a atteinte.');
    }

    private static function file(string $path): string
    {
        $contents = file_get_contents(\dirname(__DIR__, 2).'/'.$path);
        self::assertIsString($contents);

        return $contents;
    }
}
