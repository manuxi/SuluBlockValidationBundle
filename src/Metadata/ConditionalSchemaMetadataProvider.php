<?php

declare(strict_types=1);

namespace Manuxi\SuluBlockValidationBundle\Metadata;

use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FieldMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\ItemMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\SchemaMetadataProvider;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\SectionMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\IfThenElseMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\PropertyMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\PropertyMetadataMapperRegistry;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\SchemaMetadata;

/**
 * Sulu validates a form against a JSON schema in which every mandatory field is simply "required", even when the
 * field is hidden by its visibleCondition, disabled by its disabledCondition (or sits in a hidden or disabled section).
 * A mandatory field of another display of a block, or one that the editor cannot change, then stops the form from being saved.
 *
 * This provider turns such a field into a conditional requirement ("if the field is shown and enabled, then it is required").
 * The conditions that Sulu's forms use are small expressions on the sibling fields of the same object:
 *
 *   __parent.view == 'table'    __parent.view != 'plans'    __parent.view in ['a', 'b']
 *   __parent.toggle             !__parent.toggle            ... joined with AND (or &&)
 *
 * A condition that is not understood leaves the field required as before, so nothing becomes more lax by accident.
 *
 * Registered by the compiler pass of the bundle, which replaces the class of sulu_admin.schema_metadata_provider.
 */
class ConditionalSchemaMetadataProvider extends SchemaMetadataProvider
{
    private int $depth = 0;

    public function __construct(private readonly PropertyMetadataMapperRegistry $mapperRegistry)
    {
        parent::__construct($mapperRegistry);
    }

    /**
     * @param ItemMetadata[] $itemsMetadata
     */
    public function getMetadata(array $itemsMetadata): SchemaMetadata
    {
        // The first call is for the form itself (the root object), the nested calls come from the types of its blocks while
        // their schema is built. A property name without "__parent." in a condition means a property of the root object.
        $root = 0 === $this->depth;
        ++$this->depth;

        try {
            $properties = [];
            $conditionals = [];
            $this->collect($itemsMetadata, [], [], $properties, $conditionals, $root);
        } finally {
            --$this->depth;
        }

        return new SchemaMetadata($properties, [], $conditionals);
    }

    /**
     * @param ItemMetadata[] $items
     * @param list<string> $inherited visible conditions of the sections around the items
     * @param list<string> $inheritedDisabled disabled conditions of the sections around the items
     * @param list<PropertyMetadata> $properties
     * @param list<IfThenElseMetadata> $conditionals
     */
    private function collect(array $items, array $inherited, array $inheritedDisabled, array &$properties, array &$conditionals, bool $root): void
    {
        foreach ($items as $item) {
            $conditions = $inherited;
            if (null !== $item->getVisibleCondition()) {
                $conditions[] = $item->getVisibleCondition();
            }
            $disabled = $inheritedDisabled;
            if (null !== $item->getDisabledCondition()) {
                $disabled[] = $item->getDisabledCondition();
            }

            if ($item instanceof SectionMetadata) {
                $this->collect($item->getItems(), $conditions, $disabled, $properties, $conditionals, $root);

                continue;
            }

            \assert($item instanceof FieldMetadata, 'ItemMetadata is expected to be FieldMetadata');

            $property = $this->propertyOf($item);
            // a block is a list of entries with mandatory fields of their own
            $isBlock = [] !== $item->getTypes();
            $condition = ($property->isMandatory() || $isBlock) && ([] !== $conditions || [] !== $disabled) ? self::activeSchema($conditions, $disabled, $root) : null;
            if (null === $condition) {
                $properties[] = $property;

                continue;
            }

            if ($isBlock) {
                // A hidden or disabled block is not checked at all: the admin may have created entries while it was shown
                // (minOccurs), and their mandatory fields would block saving although nobody can see (or change) them.
                $properties[] = new PropertyMetadata($property->getName(), false, new RawSchemaMetadata(['type' => ['array', 'null']]));
                $conditionals[] = new IfThenElseMetadata(
                    new SchemaMetadata([], [], [new RawSchemaMetadata($condition)]),
                    new SchemaMetadata([$property]),
                );

                continue;
            }

            // Not visible, or disabled: the field may be missing or empty (a mandatory text carries "minLength: 1" in its own
            // schema, so the plain schema is that of the field without "mandatory"). Visible and enabled: the strict schema
            // with "required" applies.
            $optional = clone $item;
            $optional->setRequired(false);
            $properties[] = $this->propertyOf($optional);
            $conditionals[] = new IfThenElseMetadata(
                new SchemaMetadata([], [], [new RawSchemaMetadata($condition)]),
                new SchemaMetadata([$property]),
            );
        }
    }

    private function propertyOf(FieldMetadata $field): PropertyMetadata
    {
        $type = $field->getType();
        if ($this->mapperRegistry->has($type)) {
            return $this->mapperRegistry->get($type)->mapPropertyMetadata($field);
        }

        return new PropertyMetadata($field->getName(), $field->isRequired());
    }

    /**
     * JSON schema that holds when the field is shown AND can be edited: all visible conditions hold and none of the disabled
     * conditions holds. Null when there is no condition or one of them is not understood.
     *
     * @param list<string> $visible visibleCondition of the field and of the sections around it
     * @param list<string> $disabled disabledCondition of the field and of the sections around it
     * @param bool $root see conditionSchema()
     *
     * @return array<string, mixed>|null
     */
    public static function activeSchema(array $visible, array $disabled, bool $root = false): ?array
    {
        $schemas = [];
        if ([] !== $visible) {
            $shown = self::conditionSchema($visible, $root);
            if (null === $shown) {
                return null;
            }
            $schemas[] = $shown;
        }
        foreach ($disabled as $condition) {
            $schema = self::conditionSchema([$condition], $root);
            if (null === $schema) {
                return null;
            }
            $schemas[] = ['not' => $schema];
        }

        return [] === $schemas ? null : ['allOf' => $schemas];
    }

    /**
     * JSON schema that holds when all conditions hold, null when one of them is not understood.
     *
     * @param list<string> $conditions
     * @param bool $root the items are those of the form itself: a property name without "__parent." is a property of the same object
     *
     * @return array<string, mixed>|null
     */
    public static function conditionSchema(array $conditions, bool $root = false): ?array
    {
        $schemas = [];
        foreach ($conditions as $condition) {
            // AND binds stronger than OR: "a OR b AND c" is "a OR (b AND c)"; brackets group
            $alternatives = [];
            foreach (self::splitTopLevel(trim($condition), 'OR|\|\|') as $alternative) {
                $all = [];
                foreach (self::splitTopLevel($alternative, 'AND|&&') as $part) {
                    $schema = self::partSchema(trim($part), $root);
                    if (null === $schema) {
                        return null;
                    }
                    $all[] = $schema;
                }
                $alternatives[] = ['allOf' => $all];
            }
            $schemas[] = 1 === \count($alternatives) ? $alternatives[0] : ['anyOf' => $alternatives];
        }

        return [] === $schemas ? null : ['allOf' => $schemas];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function partSchema(string $part, bool $root): ?array
    {
        if ('false' === $part) {
            return ['not' => new \stdClass()]; // never visible
        }

        if (self::isGroup($part)) {
            return self::conditionSchema([substr($part, 1, -1)], $root);
        }

        if (str_starts_with($part, '!') && self::isGroup(ltrim(substr($part, 1)))) {
            $inner = self::conditionSchema([substr(ltrim(substr($part, 1)), 1, -1)], $root);

            return null === $inner ? null : ['not' => $inner];
        }

        $prefix = $root ? '(?:__parent\.)?' : '__parent\.';

        if (1 === preg_match('/^' . $prefix . '(\w+)\s*(==|!=)\s*(\'[^\']*\'|"[^"]*"|true|false|-?\d+(?:\.\d+)?)$/', $part, $m)) {
            $equals = self::hasValue($m[1], self::literal($m[3]));

            return '==' === $m[2] ? $equals : ['not' => $equals];
        }

        if (1 === preg_match('/^' . $prefix . '(\w+)\s+in\s+\[(.*)\]$/', $part, $m)) {
            $values = [];
            foreach (preg_split('/\s*,\s*/', trim($m[2])) ?: [] as $literal) {
                if (!preg_match('/^(\'[^\']*\'|"[^"]*"|true|false|-?\d+(?:\.\d+)?)$/', $literal)) {
                    return null;
                }
                $values[] = self::literal($literal);
            }

            return [] === $values ? null : ['properties' => [$m[1] => ['enum' => $values]], 'required' => [$m[1]]];
        }

        if (1 === preg_match('/^(!?)' . $prefix . '(\w+)$/', $part, $m)) {
            // truthy: present and not false, null, 0 or an empty string
            $truthy = ['properties' => [$m[2] => ['not' => ['enum' => [false, null, 0, '']]]], 'required' => [$m[2]]];

            return '!' === $m[1] ? ['not' => $truthy] : $truthy;
        }

        return null;
    }

    /**
     * Splits at the operator only outside of brackets and quotes, so "(a OR b) AND c" stays one alternative.
     *
     * @return list<string>
     */
    private static function splitTopLevel(string $expression, string $operator): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $start = 0;
        $length = \strlen($expression);

        for ($i = 0; $i < $length; ++$i) {
            $char = $expression[$i];

            if (null !== $quote) {
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ('\'' === $char || '"' === $char) {
                $quote = $char;
            } elseif ('(' === $char || '[' === $char) {
                ++$depth;
            } elseif (')' === $char || ']' === $char) {
                --$depth;
            } elseif (0 === $depth && 1 === preg_match('/\G\s+(?:' . $operator . ')\s+/i', $expression, $m, 0, $i)) {
                $parts[] = trim(substr($expression, $start, $i - $start));
                $i += \strlen($m[0]) - 1;
                $start = $i + 1;
            }
        }

        $parts[] = trim(substr($expression, $start));

        return $parts;
    }

    /**
     * True if the whole part is one bracket: "(a OR b)", but not "(a) OR (b)".
     */
    private static function isGroup(string $part): bool
    {
        if (!str_starts_with($part, '(') || !str_ends_with($part, ')')) {
            return false;
        }

        $depth = 0;
        $quote = null;
        $last = \strlen($part) - 1;

        for ($i = 0; $i <= $last; ++$i) {
            $char = $part[$i];

            if (null !== $quote) {
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ('\'' === $char || '"' === $char) {
                $quote = $char;
            } elseif ('(' === $char) {
                ++$depth;
            } elseif (')' === $char && 0 === --$depth && $i < $last) {
                return false; // the first bracket closes before the end
            }
        }

        return 0 === $depth;
    }

    /**
     * @return array<string, mixed>
     */
    private static function hasValue(string $property, mixed $value): array
    {
        return ['properties' => [$property => ['const' => $value]], 'required' => [$property]];
    }

    private static function literal(string $literal): string|int|float|bool
    {
        return match (true) {
            'true' === $literal => true,
            'false' === $literal => false,
            is_numeric($literal) => str_contains($literal, '.') ? (float) $literal : (int) $literal,
            default => substr($literal, 1, -1),
        };
    }
}
