<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Import\Web;

use Jul6Art\DataflowBundle\Io\Guard\SpreadsheetSignature;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * What an uploaded file must be before it is stored: there, not too large, not a binary spreadsheet, of a text type.
 */
final readonly class UploadGuard
{
    /**
     * ⚠️ **A WIDE list, on purpose.** A CSV has no reliable type: the same file is guessed `text/csv`, `text/plain`,
     * `application/csv` or `application/vnd.ms-excel` — the last one is what an export from Excel gets. What the list
     * keeps out is an executable or an archive on the server's disk; `application/octet-stream` is not in it for
     * exactly that reason.
     *
     * @var list<string>
     */
    public const array MIME_TYPES = ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'];

    /** How many first bytes are read for a NUL. */
    private const int HEAD = 8192;

    public function __construct(
        private int $maxBytes,
    ) {
    }

    /**
     * The refusal's translation key (domain `dataflow`), or `null` when the file may be stored.
     *
     * @param int|null $maxBytes the definition's ceiling, `null` for the configured one
     */
    public function refusalOf(mixed $file, ?int $maxBytes = null): ?string
    {
        // No file at all is not a failed transfer: « try again » sent the user to repeat what they never did.
        if (!$file instanceof UploadedFile || \UPLOAD_ERR_NO_FILE === $file->getError()) {
            return 'dataflow.import.error.no_file';
        }

        if (!$file->isValid()) {
            return 'dataflow.import.error.upload_failed';
        }

        if ($file->getSize() > ($maxBytes ?? $this->maxBytes)) {
            return 'dataflow.import.error.file_too_large';
        }

        // ⚠️ BEFORE the type. A binary `.xls` is guessed `application/vnd.ms-excel`, which must stay allowed (it is
        // also what a browser sends for a CSV produced by Excel): that workbook would pass the type check, the CSV
        // reader would fail on every line of binary, and the report would say "imported: 0" without saying why.
        $path = $file->getRealPath();

        if (false !== $path && SpreadsheetSignature::matchesFile($path)) {
            return 'dataflow.import.error.binary_spreadsheet';
        }

        // A text the readers read never holds a NUL byte, whatever the type's guess: since PHP 8.6, the libmagic it bundles
        // guesses `text/plain` for NUL bytes behind a signature it cannot complete — a PNG's header, then zeros.
        if (false !== $path && self::holdsNul($path)) {
            return 'dataflow.import.error.invalid_mime';
        }

        if (!\in_array($file->getMimeType(), self::MIME_TYPES, true)) {
            return 'dataflow.import.error.invalid_mime';
        }

        return null;
    }

    /**
     * Whether the file's first bytes hold a NUL — the head is enough: a binary file shows it at once.
     */
    private static function holdsNul(string $path): bool
    {
        $head = \file_get_contents($path, false, null, 0, self::HEAD);

        return false !== $head && \str_contains($head, "\0");
    }
}
