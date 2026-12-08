<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Import\Web;

/**
 * A route and its parameters — and, when the application names it (1.22), the words of the screen it leads to: the
 * import screens then open on a breadcrumb (« Members › Import members ») instead of « ← Back ».
 */
final readonly class ImportLink
{
    /**
     * @param array<string, mixed> $parameters
     * @param string|null          $label      the parent screen's name, already in the user's language
     */
    public function __construct(
        public string $route,
        public array $parameters = [],
        public ?string $label = null,
    ) {
    }
}
