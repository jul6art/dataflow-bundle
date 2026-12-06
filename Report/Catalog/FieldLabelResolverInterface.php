<?php

declare(strict_types=1);

namespace Jul6Art\DataflowBundle\Report\Catalog;

/**
 * The words under which a field is offered in the report builder (1.20).
 *
 * The catalogue walks Doctrine's metadata, so all it knows is a property name: the builder listed `acquiredAt`,
 * `announcedRewardCents` or `fieldSchema` — in English, on a screen in the user's language. An application that
 * implements this names each segment of a path, the relations included: `category › code` becomes
 * `Catégorie › Code`. A segment it does not know (`null`) keeps its property name.
 *
 * ⚠️ It only NAMES. What a report may select is still decided by the catalogue, its global deny list and the
 * {@see FieldPolicyInterface}; a label never adds a field.
 */
interface FieldLabelResolverInterface
{
    /**
     * @param class-string $entity   the class that OWNS the property — the root, or the target of the relation walked
     * @param string       $property a field, or a toOne relation of that class
     *
     * @return string|null the label, already in the user's language, or null to keep the property name
     */
    public function labelFor(string $entity, string $property): ?string;
}
