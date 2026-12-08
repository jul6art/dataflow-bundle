<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * The bundle's configuration tree.
 *
 * Write an `->info()` on every node: it is what `config:dump-reference` shows, and it is the only
 * documentation a reader gets before opening the code.
 *
 * > ⚠️ **A node that decides something at compile time cannot be an env var.** `%env(bool:X)%`
 * > reaches a `booleanNode()` as the placeholder *string* and the config layer rejects it. Use a
 * > plain value for anything that gates service registration, and keep env vars for values passed
 * > through to a service at runtime (a `scalarNode` argument).
 */
class Configuration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('dataflow');

        $treeBuilder->getRootNode()
            ->children()
                ->booleanNode('enabled')
                    ->info('Registers the bundle\'s services. false leaves it installed and inert.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('translation_domain')
                    ->info('Catalogue the bundle\'s own keys are looked up in. Never "messages".')
                    ->defaultValue('dataflow')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('stimulus_identifier')
                    ->info('The Stimulus identifier the report builder answers to. It decides the data-attribute prefix the shipped partial emits, so it has to match how the application registered the controller — a build that derives identifiers from a path gives "dataflow--report-builder" to a file living in assets/controllers/dataflow/.')
                    ->defaultValue('dataflow--report-builder')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('select2_identifier')
                    ->info('The Stimulus identifier of the APPLICATION\'s select2 controller, attached to the two selects of a filter row in the shipped partial. Like "stimulus_identifier" it is the consumer\'s, derived from where they put the controller file — the three applications of this ecosystem re-export datatable-bundle\'s from assets/controllers/ui/, which yields "ui--select2". Set it to an empty string to keep plain selects: an identifier naming a controller the application never registered is harmless anyway, since Stimulus simply finds nothing.')
                    ->defaultValue('ui--select2')
                ->end()
                ->scalarNode('csrf_token_id')
                    ->info('The CSRF token id validated on the report builder\'s "save" route (D-9bis / lot 2.9). "run" and "export" leak nothing cross-origin and need none; "save" creates or overwrites a report in the actor\'s own account. An application that already validates a token under another id keeps it by setting this instead of renaming two hundred routes.')
                    ->defaultValue('dataflow_report_builder')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('display_timezone')
                    ->info('The time zone a person reads a report\'s date-times in (1.22), e.g. "Europe/Luxembourg". Doctrine stores them in the process\'s zone — UTC in a container — and a column formatted as a date or a date-time is converted to this one first; a date without a time of day never moves. Null keeps the stored zone, as before.')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $zone): bool => !\is_string($zone) || !\in_array($zone, \DateTimeZone::listIdentifiers(), true))
                        ->thenInvalid('%s is not a time zone PHP knows.')
                    ->end()
                ->end()
                ->arrayNode('import')
                    ->info('The import screens (ADR-0001): upload, mapping, run and the downloadable model, for the imports tagged "dataflow.import". Off by default: an application keeps its own controllers until it turns this on, then routes Jul6Art\\DataflowBundle\\Import\\Web\\ImportController under its own names.')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('directory')
                            ->info('Where an uploaded file waits between the screens, under a random name. Only that name travels in the session.')
                            ->defaultValue('%kernel.project_dir%/var/import')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('layout')
                            ->info('The template the screens extend; they fill its "content" block. A definition can replace a screen whole (templates()).')
                            ->defaultValue('admin/layout.html.twig')
                            ->cannotBeEmpty()
                        ->end()
                        ->integerNode('max_bytes')
                            ->info('The largest file accepted, unless the definition says otherwise (maxBytes()). A guardrail only: what an import really bounds is its ROWS (limits.import_rows).')
                            ->defaultValue(5242880)
                            ->min(1)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('limits')
                    ->info('Ceilings applied when no LimitsProviderInterface is bound. Every value is also a container parameter, so an application\'s own YAML can read the SAME number.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('report_rows')
                            ->info('Rows a report run returns when the caller asks for no limit.')
                            ->defaultValue(1000)
                            ->min(1)
                        ->end()
                        ->integerNode('export_rows')
                            ->info('Rows one export may contain.')
                            ->defaultValue(50000)
                            ->min(1)
                        ->end()
                        ->integerNode('exports_per_hour')
                            ->info('Exports one actor may run per hour.')
                            ->defaultValue(30)
                            ->min(1)
                        ->end()
                        ->integerNode('export_rows_per_hour')
                            ->info('Row budget one actor may export per hour. Read this as %dataflow.limits.export_rows_per_hour% from your rate_limiter.yaml so the bucket size and the arithmetic that reads it cannot drift apart.')
                            ->defaultValue(10000)
                            ->min(1)
                        ->end()
                        ->integerNode('import_rows')
                            ->info('Rows one imported file may contain.')
                            ->defaultValue(10000)
                            ->min(1)
                        ->end()
                        ->integerNode('imports_per_hour')
                            ->info('Imports one actor may run per hour.')
                            ->defaultValue(5)
                            ->min(1)
                        ->end()
                        ->integerNode('field_max_depth')
                            ->info('How many toOne relations the field catalogue walks. 0 offers the root entity only, which is a legitimate choice.')
                            ->defaultValue(2)
                            ->min(0)
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
