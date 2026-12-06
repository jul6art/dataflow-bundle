<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Tests\Assets;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The report builder shows the catalogue's LABELS (1.20): it printed the tail of each PATH — `acquiredAt`,
 * `fieldSchema` — and titled relations by their path, so the words an application gives its fields never reached the
 * screen. A source guard: this bundle ships no JavaScript runner.
 */
#[CoversNothing]
final class BuilderLabelsTest extends TestCase
{
    public function testTheBuilderShowsTheLabelsAndNotThePaths(): void
    {
        $source = self::file('assets/controllers/report_builder_controller.js');

        self::assertStringContainsString('${this._esc(this._labelTail(field))}</span>', $source, 'Le choix des colonnes affiche encore le chemin.');
        self::assertStringContainsString('this._renderColumnGroup(titles.get(relation) ?? relation, byRelation.get(relation), selected);', $source, 'Un groupe porte encore le chemin de sa relation.');
        self::assertStringContainsString('${this._esc(this._labelTail(field))}</option>', $source, 'Le choix d\'un filtre affiche encore le chemin.');
    }

    private static function file(string $path): string
    {
        $contents = file_get_contents(\dirname(__DIR__, 2).'/'.$path);
        self::assertIsString($contents);

        return $contents;
    }
}
