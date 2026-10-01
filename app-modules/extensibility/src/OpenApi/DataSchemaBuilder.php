<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OpenApi;

use BackedEnum;
use DateTimeInterface;
use LogicException;
use phpDocumentor\Reflection\DocBlock\Tags\Param;
use phpDocumentor\Reflection\DocBlock\Tags\Var_;
use phpDocumentor\Reflection\DocBlockFactory;
use phpDocumentor\Reflection\Type;
use phpDocumentor\Reflection\Types\AbstractList;
use phpDocumentor\Reflection\Types\Compound;
use phpDocumentor\Reflection\Types\Context;
use phpDocumentor\Reflection\Types\ContextFactory;
use phpDocumentor\Reflection\Types\Nullable;
use phpDocumentor\Reflection\Types\Object_;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * JSON Schema for a spatie Data class, read from the constructor the way the
 * TypeScript transformer reads it: native types first, then the PHPDoc
 * (`@var` on a promoted property, `@param` on the constructor) or
 * `#[DataCollectionOf]` for what an `array` holds. Nested Data classes become
 * `$ref`s into `components.schemas`, collected in `schemas()`.
 */
final class DataSchemaBuilder
{
    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @var array<string, class-string> short name => class, to refuse two classes under one name */
    private array $names = [];

    /**
     * @param  class-string  $class
     * @return array<string, mixed>
     */
    public function for(string $class): array
    {
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $context = (new ContextFactory)->createFromReflector($reflection);
        $paramDocs = $this->paramDocs($constructor?->getDocComment() ?: null, $context);
        $properties = [];
        $required = [];

        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $properties[$name] = $this->property($reflection, $parameter, $context, $paramDocs[$name] ?? null);

            if (! $parameter->isDefaultValueAvailable() && ! $parameter->allowsNull()) {
                $required[] = $name;
            }
        }

        $schema = ['type' => 'object', 'properties' => $properties];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * Registers the class under its short name and returns the `$ref` to it.
     *
     * @param  class-string  $class
     * @return array{'$ref': string}
     */
    public function ref(string $class): array
    {
        $name = (new ReflectionClass($class))->getShortName();

        if (isset($this->names[$name]) && $this->names[$name] !== $class) {
            throw new LogicException("Two Data classes share the schema name [$name]: {$this->names[$name]} and $class.");
        }

        if (! isset($this->names[$name])) {
            $this->names[$name] = $class;
            $this->schemas[$name] = $this->for($class);
        }

        return ['$ref' => '#/components/schemas/'.$name];
    }

    /**
     * @return array<string, array<string, mixed>> every schema reached so far, by name
     */
    public function schemas(): array
    {
        ksort($this->schemas, SORT_STRING);

        return $this->schemas;
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @return array<string, mixed>
     */
    private function property(ReflectionClass $class, ReflectionParameter $parameter, Context $context, ?Type $paramDoc): array
    {
        $type = $parameter->getType();
        $nullable = $parameter->allowsNull();
        $doc = $paramDoc ?? $this->varDoc($class, $parameter, $context);
        // The attribute targets the promoted property, not the parameter.
        $collectionOf = $parameter->isPromoted()
            ? (new ReflectionProperty($class->getName(), $parameter->getName()))->getAttributes(DataCollectionOf::class)[0] ?? null
            : null;

        if ($type instanceof ReflectionNamedType && $type->getName() === 'array') {
            $items = match (true) {
                $collectionOf !== null => $this->ref($collectionOf->newInstance()->class),
                $doc !== null => $this->fromDoc($doc, $nullable),
                default => null,
            };

            // A map documented as `array<string, X>` is an object, not a list.
            if (is_array($items) && ($items['x-map'] ?? false) === true) {
                unset($items['x-map']);

                return $this->nullable($items, $nullable);
            }

            return $this->nullable(['type' => 'array', 'items' => $items ?? (object) []], $nullable);
        }

        if ($type instanceof ReflectionNamedType) {
            return $this->named($type->getName(), $nullable);
        }

        // Union and intersection types: scalars only, anything else is open.
        if ($doc !== null) {
            return $this->fromDoc($doc, $nullable);
        }

        return ['description' => 'Any JSON value.'];
    }

    /**
     * @return array<string, mixed>
     */
    private function named(string $name, bool $nullable): array
    {
        $scalar = match ($name) {
            'string' => ['type' => 'string'],
            'int' => ['type' => 'integer'],
            'float' => ['type' => 'number'],
            'bool' => ['type' => 'boolean'],
            'mixed' => ['description' => 'Any JSON value.'],
            default => null,
        };

        if ($scalar !== null) {
            return $name === 'mixed' ? $scalar : $this->nullable($scalar, $nullable);
        }

        if (is_a($name, BackedEnum::class, true)) {
            $enum = new ReflectionEnum($name);
            $values = array_map(fn ($case) => $case->getBackingValue(), $enum->getCases());
            $json = ['type' => (string) $enum->getBackingType() === 'int' ? 'integer' : 'string', 'enum' => $values];

            if ($nullable) {
                $json['type'] = [$json['type'], 'null'];
                $json['enum'][] = null;
            }

            return $json;
        }

        if (is_a($name, DateTimeInterface::class, true)) {
            return $this->nullable(['type' => 'string', 'format' => 'date-time'], $nullable);
        }

        if (is_a($name, Data::class, true)) {
            $ref = $this->ref($name);

            return $nullable ? ['oneOf' => [$ref, ['type' => 'null']]] : $ref;
        }

        return ['description' => 'Any JSON value.'];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function nullable(array $schema, bool $nullable): array
    {
        if ($nullable && isset($schema['type']) && is_string($schema['type'])) {
            $schema['type'] = [$schema['type'], 'null'];
        }

        return $schema;
    }

    /**
     * What a PHPDoc type says an `array` holds: the item schema of a list, or
     * a marked object schema for a string-keyed map.
     *
     * @return array<string, mixed>|null
     */
    private function fromDoc(Type $type, bool $nullable): ?array
    {
        if ($type instanceof Nullable) {
            $type = $type->getActualType();
        }

        if ($type instanceof Compound) {
            // `list<X>|null` and the like: the first array-like member decides.
            foreach ($type as $member) {
                if ($member instanceof AbstractList) {
                    return $this->fromDoc($member, $nullable);
                }
            }

            return null;
        }

        if ($type instanceof AbstractList) {
            $value = $type->getValueType();
            $item = $this->scalarOrClass($value);
            $keyIsString = (string) $type->getKeyType() === 'string';

            if ($keyIsString) {
                return ['type' => 'object', 'additionalProperties' => $item ?? (object) [], 'x-map' => true];
            }

            return $item;
        }

        return $this->scalarOrClass($type);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scalarOrClass(Type $type): ?array
    {
        if ($type instanceof Object_ && $type->getFqsen() !== null) {
            $class = ltrim((string) $type->getFqsen(), '\\');

            return $this->named($class, false);
        }

        return match ((string) $type) {
            'string' => ['type' => 'string'],
            'int', 'positive-int', 'non-negative-int' => ['type' => 'integer'],
            'float' => ['type' => 'number'],
            'bool' => ['type' => 'boolean'],
            default => null,
        };
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private function varDoc(ReflectionClass $class, ReflectionParameter $parameter, Context $context): ?Type
    {
        if (! $parameter->isPromoted() || ! $class->hasProperty($parameter->getName())) {
            return null;
        }

        $comment = (new ReflectionProperty($class->getName(), $parameter->getName()))->getDocComment();

        if ($comment === false) {
            return null;
        }

        foreach ($this->tags($comment, $context, 'var') as $type) {
            return $type;
        }

        return null;
    }

    /**
     * @return array<string, Type>
     */
    private function paramDocs(?string $comment, Context $context): array
    {
        $types = [];

        foreach ($this->paramTags($comment, $context) as $name => $type) {
            $types[$name] = $type;
        }

        return $types;
    }

    /**
     * @return iterable<string, Type>
     */
    private function paramTags(?string $comment, Context $context): iterable
    {
        if ($comment === null) {
            return;
        }

        $block = DocBlockFactory::createInstance()->create($comment, $context);

        foreach ($block->getTagsByName('param') as $tag) {
            if ($tag instanceof Param && $tag->getVariableName() !== null && $tag->getType() !== null) {
                yield $tag->getVariableName() => $tag->getType();
            }
        }
    }

    /**
     * @return iterable<int, Type>
     */
    private function tags(string $comment, Context $context, string $name): iterable
    {
        $block = DocBlockFactory::createInstance()->create($comment, $context);

        foreach ($block->getTagsByName($name) as $tag) {
            if ($tag instanceof Var_ && $tag->getType() !== null) {
                yield $tag->getType();
            }
        }
    }
}
