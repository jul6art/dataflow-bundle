<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\DependencyInjection;

use Jul6Art\DataflowBundle\Port\ConfiguredLimitsProvider;
use Jul6Art\DataflowBundle\Port\Limits;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Mime\MimeTypes;

/**
 * Wires the bundle's services and turns its configuration into something the services can read.
 *
 * Two rules this ecosystem arrived at the hard way:
 *
 * 1. **A brick whose dependency is optional is registered conditionally**, from here, guarded by
 *    `class_exists()` / `interface_exists()` — never by an attribute on the class. An
 *    `#[AsDecorator]` or `#[AsDoctrineListener]` on a vendor class is only honoured if the
 *    application autoconfigures `vendor/`, which it should not, and it makes the class
 *    unloadable when the package is absent.
 * 2. **A service that needs another *service* to exist is checked in a compiler pass**, not
 *    here: an extension runs before the other bundles have configured anything, so
 *    `$container->has('some.service')` is always false at this point.
 */
class DataflowExtension extends Extension implements PrependExtensionInterface
{
    /**
     * Configuration node → {@see Limits} constructor argument.
     *
     * @var array<string, string>
     */
    private const array LIMIT_NODES = [
        'report_rows' => '$reportRowLimit',
        'export_rows' => '$exportRowLimit',
        'exports_per_hour' => '$exportsPerHour',
        'export_rows_per_hour' => '$exportRowsPerHour',
        'import_rows' => '$importRowLimit',
        'imports_per_hour' => '$importsPerHour',
        'field_max_depth' => '$fieldMaxDepth',
    ];

    /**
     * Hands the shipped partials their two settings, without a Twig extension.
     *
     * ⚠️ `hasExtension()` works HERE and `has()` does not: other bundles' EXTENSIONS are all
     * registered before any `load()` runs, whereas their services are not — which is the same
     * distinction that puts service checks in a compiler pass.
     *
     * ⚠️ Globals rather than an extension with two functions: `twig/twig` is a suggested package,
     * so a Twig extension class would have to be registered conditionally anyway, and a global is
     * one line the consumer can also override in their own `twig.yaml`.
     */
    private function exposeTwigGlobals(ContainerBuilder $container, string $stimulus, string $select2, string $domain, int $exportRowLimit): void
    {
        if (!$container->hasExtension('twig')) {
            return;
        }

        $container->prependExtensionConfig('twig', [
            'globals' => [
                'dataflow_stimulus' => $stimulus,
                'dataflow_select2' => $select2,
                'dataflow_domain' => $domain,
                // ⚠️ Read from the SAME configuration this bundle validates a few lines above, not
                // re-typed — a warning that names a different number than the ceiling `ReportRunner`
                // actually enforces would be worse than no warning: an operator who exports 40 000
                // rows without being warned, then hits a SILENT truncation at 50 000, has to notice
                // on their own that the file is short. The one this bundle shows names the real
                // number, in every project that includes the shipped partial, with nothing to wire.
                'dataflow_export_row_limit' => $exportRowLimit,
            ],
        ]);
    }

    /**
     * Publishes the ceilings as container parameters, and the two Twig globals.
     *
     * ## Why `prepend()` and not `load()`
     *
     * ⚠️ **A parameter another bundle's YAML interpolates has to exist before that bundle's
     * extension loads**, and extensions load in bundle-registration order. Set from `load()`,
     * `%dataflow.limits.export_rows_per_hour%` was undefined by the time FrameworkBundle read a
     * `rate_limiter` whose `limit` referenced it — "You have requested a non-existent parameter …
     * while loading extension framework". And it would have *worked* for a consumer that happened
     * to register this bundle before FrameworkBundle, which is the worst kind of dependency: an
     * ordering nobody declared.
     *
     * `prepend()` runs for every bundle before ANY `load()`, so this is the only hook where the
     * answer does not depend on the order. The configuration is read with `getExtensionConfig()`,
     * since `load()`'s `$configs` are not handed to `prepend()`.
     */
    #[\Override]
    public function prepend(ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(
            new Configuration(),
            $container->getExtensionConfig($this->getAlias()),
        );

        if (false === ($config['enabled'] ?? true)) {
            return;
        }

        $limits = $config['limits'] ?? [];

        if (!\is_array($limits)) {
            throw new \LogicException('The "limits" node must be an array; the configuration tree guarantees it.');
        }

        foreach (self::LIMIT_NODES as $node => $argument) {
            $value = $limits[$node] ?? null;

            if (!\is_int($value)) {
                throw new \LogicException(\sprintf('Limit "%s" is missing from the configuration tree.', $node));
            }

            $container->setParameter('dataflow.limits.'.$node, $value);
        }

        $container->setParameter('dataflow.translation_domain', self::domain($config));
        $container->setParameter('dataflow.stimulus_identifier', self::stimulus($config));
        $container->setParameter('dataflow.select2_identifier', self::select2($config));

        // ⚠️ Read back the PARAMETER the loop above just set, not a second look at `$limits` — one
        // validated value, one source of truth for both the parameter another bundle's YAML can
        // interpolate and the number this bundle's own partial shows.
        $exportRowLimit = $container->getParameter('dataflow.limits.export_rows');
        \assert(\is_int($exportRowLimit));

        $this->exposeTwigGlobals($container, self::stimulus($config), self::select2($config), self::domain($config), $exportRowLimit);
    }

    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);

        // ⚠️ The services are loaded AFTER the check, not before. Loaded first, `enabled: false`
        // leaves definitions referencing `%dataflow.translation_domain%` — a parameter the early
        // return never sets. Today that happens to compile, because every one of those services is
        // private and unreferenced so the container removes them before resolving parameters; the
        // first application to inject one turns "installed and inert" into a boot failure. Inert
        // has to mean no definitions at all.
        if (false === ($config['enabled'] ?? true)) {
            return;
        }

        // Exposed as a container parameter so an application can branch on it, and so
        // `debug:container --parameter` tells the truth about what is active.
        $container->setParameter('dataflow.enabled', true);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.yaml');

        $limits = $config['limits'] ?? [];

        if (!\is_array($limits)) {
            throw new \LogicException('The "limits" node must be an array; the configuration tree guarantees it.');
        }

        // ⚠️ The parameters are already published by `prepend()`; what is left for `load()` is the
        // service argument, which needs the definitions that were just loaded.
        $this->configureLimitsProvider($container, $limits);

        $tokenId = $config['csrf_token_id'] ?? null;
        \assert(\is_string($tokenId) && '' !== $tokenId, 'Validated non-empty by the configuration tree.');
        $container->setParameter('dataflow.csrf_token_id', $tokenId);

        $zone = $config['display_timezone'] ?? null;
        \assert(null === $zone || \is_string($zone), 'A scalar node: a string or null; ColumnFormatter checks the zone once resolved.');
        $container->setParameter('dataflow.display_timezone', $zone);

        $import = $config['import'] ?? [];
        \assert(\is_array($import));

        if (true === ($import['enabled'] ?? false)) {
            $this->loadImportScreens($container, $loader, $import);
        }
    }

    /**
     * The import screens: a controller, its store, its guard and the registry of the application's imports.
     *
     * ⚠️ Refused at compile time without FrameworkBundle's controller base or Twig rather than at the first request:
     * both are suggested packages, and an application that turned the screens on without them would otherwise learn
     * it from a 500 on its import page.
     *
     * @param array<array-key, mixed> $import
     */
    private function loadImportScreens(ContainerBuilder $container, YamlFileLoader $loader, array $import): void
    {
        // ⚠️ `kernel.bundles`, not `hasExtension('twig')`: `load()` runs on a container that knows no other extension.
        $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];

        if (!class_exists(AbstractController::class) || !\is_array($bundles) || !isset($bundles['TwigBundle'])) {
            throw new \LogicException('dataflow.import needs symfony/framework-bundle and symfony/twig-bundle: its screens are a controller and three templates.');
        }

        if (!class_exists(MimeTypes::class)) {
            throw new \LogicException('dataflow.import needs symfony/mime: the type of an uploaded file is guessed from its content, never taken from the browser.');
        }

        $directory = $import['directory'] ?? null;
        $layout = $import['layout'] ?? null;
        $maxBytes = $import['max_bytes'] ?? null;

        if (!\is_string($directory) || !\is_string($layout) || !\is_int($maxBytes)) {
            throw new \LogicException('The import settings are missing from the configuration tree.');
        }

        $container->setParameter('dataflow.import.directory', $directory);
        $container->setParameter('dataflow.import.layout', $layout);
        $container->setParameter('dataflow.import.max_bytes', $maxBytes);
        $loader->load('import.yaml');
    }

    /**
     * Turns the `limits` node into one {@see Limits} object AND one parameter per value.
     *
     * ⚠️ **Both, and that is the whole point.** The object is what services read; the parameters are
     * what an application's own YAML reads. The reference application wrote its row budget `10000`
     * twice — once as a `rate_limiter.yaml` bucket size, once in the PHP that subtracted from it —
     * with nothing linking them, so changing the YAML made the arithmetic wrong in silence. With
     * `%dataflow.limits.export_rows_per_hour%` in both places there is one number.
     *
     * ⚠️ The `Limits` object is an INLINE definition rather than a registered service: it is
     * configuration, not a collaborator, and putting a value object in `debug:container` invites
     * someone to inject it directly and bypass the port that exists to be replaced.
     *
     * ⚠️ The node names and the constructor arguments are listed side by side ON PURPOSE. They
     * differ — snake_case in YAML, camelCase in PHP — and a mapping spread across two lists is how
     * a renamed node silently stops being read. Here a mismatch throws at compile time.
     *
     * @param array<array-key, mixed> $limits
     */
    private function configureLimitsProvider(ContainerBuilder $container, array $limits): void
    {
        $arguments = [];

        foreach (self::LIMIT_NODES as $node => $argument) {
            $value = $limits[$node] ?? null;

            if (!\is_int($value)) {
                // Unreachable through configuration: every node is an `integerNode` with a default.
                // Reachable by editing one list and not the other, which is the point.
                throw new \LogicException(\sprintf('Limit "%s" is missing from the configuration tree.', $node));
            }

            $arguments[$argument] = $value;
        }

        $container->getDefinition(ConfiguredLimitsProvider::class)
            ->setArgument('$limits', new Definition(Limits::class, $arguments));
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function domain(array $config): string
    {
        $domain = $config['translation_domain'] ?? 'dataflow';

        if (!\is_string($domain) || '' === $domain) {
            throw new \LogicException('The "translation_domain" node must be a non-empty string; the configuration tree guarantees it.');
        }

        return $domain;
    }

    /**
     * The application's select2 controller identifier, or an empty string when it declines the
     * widget.
     *
     * ⚠️ Unlike {@see self::stimulus()} this one MAY be empty, and the difference is deliberate:
     * an empty `stimulus_identifier` breaks the builder outright — nothing would be wired — whereas
     * an empty select2 identifier is a consumer saying "plain selects, thank you", which is a
     * complete and working screen.
     *
     * @param array<array-key, mixed> $config
     */
    private static function select2(array $config): string
    {
        $identifier = $config['select2_identifier'] ?? 'ui--select2';

        if (!\is_string($identifier)) {
            throw new \LogicException('The "select2_identifier" node must be a string; the configuration tree guarantees it.');
        }

        return $identifier;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function stimulus(array $config): string
    {
        $stimulus = $config['stimulus_identifier'] ?? 'dataflow--report-builder';

        if (!\is_string($stimulus) || '' === $stimulus) {
            throw new \LogicException('The "stimulus_identifier" node must be a non-empty string; the configuration tree guarantees it.');
        }

        return $stimulus;
    }
}
