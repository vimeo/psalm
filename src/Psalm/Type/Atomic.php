<?php

declare(strict_types=1);

namespace Psalm\Type;

use InvalidArgumentException;
use LogicException;
use Override;
use Psalm\Codebase;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\ClasslikeReplacer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TEmptyNumeric;
use Psalm\Type\Atomic\TEmptyScalar;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyScalar;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonFalsyNumericString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TVoid;
use Stringable;

use function array_any;
use function array_keys;
use function array_values;
use function count;
use function is_array;
use function is_numeric;
use function strtolower;

use const PHP_INT_MAX;

/**
 * @psalm-immutable
 * @api
 */
abstract class Atomic implements TypeNode, Stringable
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * The PHP version from which a native type declaration of the name is the type: before it, it is a class
     */
    private const NATIVE_TYPE_VERSIONS = [
        'null' => 7_00_00,
        'iterable' => 7_01_00,
        'void' => 7_01_00,
        'object' => 7_02_00,
        'false' => 8_00_00,
        'mixed' => 8_00_00,
        'never' => 8_01_00,
        'true' => 8_02_00,
        // only docblocks have them
        'numeric' => PHP_INT_MAX,
        'resource' => PHP_INT_MAX,
        'scalar' => PHP_INT_MAX,
    ];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        /**
         * Whether or not the type comes from a docblock
         */
        public bool $from_docblock = false,
    ) {
    }
    /**
     * @psalm-mutation-free
     */
    protected function __clone()
    {
    }

    /**
     * Whether or not the type has been checked yet
     */
    public bool $checked = false;

    public ?int $offset_start = null;

    public ?int $offset_end = null;

    public ?string $text = null;

    /**
     * Whether the type is only what is known to have reached a type variable of a constructed object (see
     * TTypeVariable), or comes from such a type: what else its constraint allows may reach it where that can't be seen,
     * such as in a function the object is passed to
     *
     * @internal
     */
    public bool $from_type_variable = false;

    /**
     * Whether the value may be something else than the type says
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isFromTypeVariable(): bool
    {
        return $this->from_type_variable;
    }

    /**
     * @internal
     * @return static
     */
    public function setFromTypeVariable(bool $from_type_variable): self
    {
        if ($from_type_variable === $this->from_type_variable) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->from_type_variable = $from_type_variable;
        return $cloned;
    }

    /**
     * @return static
     */
    public function setFromDocblock(bool $from_docblock): self
    {
        if ($from_docblock === $this->from_docblock) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->from_docblock = $from_docblock;
        return $cloned;
    }

    /**
     * @return static
     */
    public function replaceClassLike(string $old, string $new): self
    {
        $type = $this;
        /** @psalm-suppress ImpureMethodCall ClasslikeReplacer will always clone */
        (new ClasslikeReplacer(
            $old,
            $new,
        ))->traverse($type);
        return $type;
    }

    /**
     * @psalm-suppress InaccessibleProperty Allowed during construction
     * @param int $analysis_php_version_id contains php version when the type comes from signature
     * @param array<string, array<string, Union>> $template_type_map
     * @param array<string, TypeAlias> $type_aliases
     */
    public static function create(
        string $value,
        ?int   $analysis_php_version_id = null,
        array  $template_type_map = [],
        array  $type_aliases = [],
        ?int   $offset_start = null,
        ?int   $offset_end = null,
        ?string $text = null,
        bool    $from_docblock = false,
    ): Atomic {
        $result = self::createInner(
            $value,
            $analysis_php_version_id,
            $template_type_map,
            $type_aliases,
            $from_docblock,
        );
        $result->offset_start = $offset_start;
        $result->offset_end = $offset_end;
        $result->text = $text;
        $result->from_docblock = $from_docblock;
        return $result;
    }

    /**
     * @param int|null $analysis_php_version_id contains php version when the type comes from signature
     * @param array<string, array<string, Union>> $template_type_map
     * @param array<string, TypeAlias> $type_aliases
     * @psalm-pure
     */
    private static function createInner(
        string $value,
        ?int $analysis_php_version_id,
        array $template_type_map,
        array $type_aliases,
        bool $from_docblock,
    ): Atomic {
        if ($analysis_php_version_id !== null
            && $analysis_php_version_id < (self::NATIVE_TYPE_VERSIONS[$value] ?? 0)
        ) {
            return new TNamedObject($value);
        }

        switch ($value) {
            case 'int':
                return new TInt();

            case 'float':
                return new TFloat();

            case 'string':
            case 'uppercase-string': // TODO implement TUppercaseString
                return new TString();

            case 'bool':
                return new TBool();

            case 'void':
                return new TVoid();

            case 'array-key':
                return new TArrayKey();

            case 'iterable':
                return TIterable::withoutTypeParams();

            case 'never':
            case 'never-return':
            case 'never-returns':
            case 'no-return':
            case 'empty':
                return new TNever();

            case 'object':
                return new TObject();

            case 'pure-callable':
                return new TCallable(
                    purity: Capabilities::NONE,
                );
            case 'impure-callable':
            case 'callable':
                return new TCallable();

            case 'array':
            case 'associative-array':
                return new TArray([
                    new Union([new TArrayKey($from_docblock)]),
                    new Union([TMixed::omitted($from_docblock)]),
                ]);

            case 'non-empty-array':
                return new TNonEmptyArray([
                    new Union([new TArrayKey($from_docblock)]),
                    new Union([TMixed::omitted($from_docblock)]),
                ]);

            case 'callable-array':
            case 'callable-list':
                return TKeyedArray::makeCallable([
                    new Union([new TClassString(from_docblock: true), new TObject(true)]),
                    new Union([new TNonEmptyString(true)]),
                ], is_list: $value === 'callable-list');

            case 'list':
                return Type::getListAtomic(new Union([TMixed::omitted($from_docblock)]));

            case 'non-empty-list':
                return Type::getNonEmptyListAtomic(new Union([TMixed::omitted($from_docblock)]));

            case 'non-empty-string':
            case 'non-empty-uppercase-string': // TODO implement TNonEmptyUppercaseString
                return new TNonEmptyString();

            case 'truthy-string':
            case 'non-falsy-string':
                return new TNonFalsyString();

            case 'lowercase-string':
                return new TLowercaseString();

            case 'non-empty-lowercase-string':
                return new TNonEmptyLowercaseString();

            case 'resource':
            case 'open-resource':
                return new TResource();

            case 'resource (closed)':
            case 'closed-resource':
                return new TClosedResource();

            case 'positive-int':
                return new TIntRange(1, null);

            case 'non-positive-int':
                return new TIntRange(null, 0);

            case 'negative-int':
                return new TIntRange(null, -1);

            case 'non-negative-int':
                return new TIntRange(0, null);

            case 'numeric':
                return new TNumeric();

            case 'true':
                return new TTrue();

            case 'false':
                return new TFalse();

            case 'scalar':
                return new TScalar();

            case 'null':
                return new TNull();

            case 'mixed':
                return new TMixed();

            case 'callable-object':
                return new TCallableObject();

            case 'stringable-object':
                return new TObjectWithProperties([], ['__tostring' => 'string']);

            case 'class-string':
                return new TClassString();

            case 'interface-string':
                return new TClassString(is_interface: true);

            case 'enum-string':
                return new TClassString(is_enum: true);

            case 'trait-string':
                return new TTraitString();

            case 'callable-string':
                return new TCallableString();

            case 'numeric-string':
                return new TNumericString();

            case 'decimal-int-string':
                return new TDecimalIntString();

            case 'non-decimal-int-string':
                return new TNonDecimalIntString();

            case 'literal-string':
                return new TNonspecificLiteralString();

            case 'non-empty-literal-string':
                return new TNonEmptyNonspecificLiteralString();

            case 'literal-int':
                return new TNonspecificLiteralInt();

            case '$this':
                return new TNamedObject('static');

            case 'non-empty-scalar':
                return new TNonEmptyScalar;

            case 'empty-scalar':
                return new TEmptyScalar;

            case 'non-empty-mixed':
                return new TNonEmptyMixed();

            case 'pure-Closure':
                return new TClosure(
                    purity: Capabilities::NONE,
                );
            case 'impure-Closure':
            case 'Closure':
                return new TClosure();
        }

        if (isset(Capabilities::NAMES[$value])) {
            return new TCapabilities(Capabilities::NAMES[$value], $from_docblock);
        }

        if (TypeTokenizer::hasInvalidHyphen($value)) {
            throw new TypeParseTreeException('Unrecognized type ' . $value);
        }

        if ($value === '') {
            throw new TypeParseTreeException('Type is empty');
        }

        if (is_numeric($value[0])) {
            throw new TypeParseTreeException('First character of type cannot be numeric');
        }

        if (isset($template_type_map[$value])) {
            $first_class = array_keys($template_type_map[$value])[0];

            return new TTemplateParam(
                $value,
                $template_type_map[$value][$first_class],
                $first_class,
            );
        }

        if (isset($type_aliases[$value])) {
            $type_alias = $type_aliases[$value];

            if ($type_alias instanceof LinkableTypeAlias) {
                return new TTypeAlias($type_alias->declaring_fq_classlike_name, $type_alias->alias_name);
            }

            throw new TypeParseTreeException('Invalid type alias ' . $value . ' provided');
        }

        return new TNamedObject($value);
    }

    /**
     * The key the type is stored under in Union::$types: a union holds at most one type per key, so adding a type
     * replaces the one of the same key. Different types may share a key, where TypeCombiner merges them into one:
     *
     *     type                        key
     *     non-empty-string            string
     *     Foo<5>, Foo<array{a: int}>  Foo<int>, Foo<array>
     *     Foo&Bar<5>                  Foo&Bar<5>
     *
     * As it doesn't tell types apart, it is not meant to compare types or show them: use getId().
     *
     * @param bool $include_extra whether the key includes the intersected types (`&Bar<5>`)
     * @psalm-mutation-free
     */
    abstract public function getKey(bool $include_extra = true): string;

    /**
     * @psalm-mutation-free
     */
    public function isNumericType(): bool
    {
        return $this instanceof TInt
            || $this instanceof TFloat
            || $this instanceof TNumericString
            || $this instanceof TNumeric
            || ($this instanceof TLiteralString && is_numeric($this->value));
    }

    /**
     * @psalm-mutation-free
     */
    public function isObjectType(): bool
    {
        return $this instanceof TObject
            || $this instanceof TNamedObject
            || ($this instanceof TTemplateParam
                && $this->as->hasObjectType());
    }

    public function isNamedObjectType(): bool
    {
        return $this instanceof TNamedObject
            || ($this instanceof TTemplateParam
                && ($this->as->hasNamedObjectType()
                    || array_any(
                        $this->extra_types,
                        static fn($extra_type): bool => $extra_type->isNamedObjectType(),
                    )
                )
            );
    }

    /**
     * @psalm-mutation-free
     */
    public function isCallableType(): bool
    {
        return false;
    }

    public function isIterable(Codebase $codebase): bool
    {
        return $this instanceof TArray
            || $this instanceof TKeyedArray
            || $this instanceof TIterable
            || $this->hasTraversableInterface($codebase);
    }

    /**
     * @throws InvalidArgumentException if $this is not an iterable type.
     */
    public function getIterable(Codebase $codebase): TIterable
    {
        if ($this instanceof TIterable) {
            return $this;
        }
        // iterating over an array does nothing
        if ($this instanceof TArray) {
            return new TIterable($this->type_params, [], false, Type::getPure());
        }
        if ($this instanceof TKeyedArray) {
            return new TIterable(
                [$this->getGenericKeyType(), $this->getGenericValueType()],
                [],
                false,
                Type::getPure(),
            );
        }
        if ($this->hasTraversableInterface($codebase)) {
            if ($this->extra_types) {
                return self::mergeIterables(
                    [$this->setIntersectionTypes([]), ...array_values($this->extra_types)],
                    $codebase,
                );
            }

            // the key and value types, and what iterating it may do (TPurity)
            $traversable_params = strtolower($this->value) === 'traversable'
                ? ($this instanceof TGenericObject ? $this->type_params : [])
                : TemplateStandinTypeReplacer::getMappedGenericTypeParams(
                    $codebase,
                    $this,
                    new TGenericObject(
                        'Traversable',
                        [Type::getMixed(), Type::getMixed(), Type::getImpure()],
                    ),
                );

            // the params of a class that doesn't say what it iterates over are its own templates
            if ($traversable_params === []
                || (strtolower($this->value) !== 'traversable'
                    && !isset($codebase->classlike_storage_provider->get($this->value)
                        ->template_extended_params['Traversable']))
            ) {
                return new TIterable();
            }

            if (count($traversable_params) > 3
                || !isset($traversable_params[1])
            ) {
                throw new InvalidArgumentException('Wrong number of templates!');
            }

            return new TIterable(
                [$traversable_params[0], $traversable_params[1]],
                [],
                false,
                $traversable_params[2] ?? null,
            );
        }
        throw new InvalidArgumentException("{$this->getId()} is not an iterable");
    }

    /**
     * The iterable an object of all these types is: `Foo&Traversable<int, string>` is one through its `Traversable`.
     * What a type doesn't tell, another may: those written with type arguments are read first.
     *
     * @param non-empty-list<Atomic> $types
     * @psalm-pure
     */
    private static function mergeIterables(array $types, Codebase $codebase): TIterable
    {
        $iterable = new TIterable();

        foreach ([true, false] as $is_generic) {
            foreach ($types as $type) {
                if ($type instanceof TGenericObject !== $is_generic || !$type->hasTraversableInterface($codebase)) {
                    continue;
                }

                $other_iterable = $type->getIterable($codebase);

                $iterable = new TIterable(
                    [
                        $iterable->type_params[0]->isMixed()
                            ? $other_iterable->type_params[0]
                            : $iterable->type_params[0],
                        $iterable->type_params[1]->isMixed()
                            ? $other_iterable->type_params[1]
                            : $iterable->type_params[1],
                    ],
                    [],
                    false,
                    $iterable->hasDefaultPurity() ? $other_iterable->purity : $iterable->purity,
                );
            }
        }

        return $iterable;
    }

    public function isCountable(Codebase $codebase): bool
    {
        return $this->hasCountableInterface($codebase)
            || $this instanceof TArray
            || $this instanceof TKeyedArray;
    }

    /**
     * @psalm-assert-if-true TNamedObject $this
     */
    public function hasTraversableInterface(Codebase $codebase): bool
    {
        return $this->isOrImplements($codebase, 'traversable', 'Traversable');
    }

    public function hasCountableInterface(Codebase $codebase): bool
    {
        return $this->isOrImplements($codebase, 'countable', 'Countable');
    }

    public function isArrayAccessibleWithStringKey(Codebase $codebase): bool
    {
        return $this instanceof TArray
            || $this instanceof TKeyedArray
            || $this instanceof TClassStringMap
            || $this->hasArrayAccessInterface($codebase)
            || $this->hasUnknownClassLike($codebase)
            || $this->isSimpleXmlElement($codebase)
            || $this->hasNativeReadOffset(true);
    }

    /**
     * Whether the type is, or is intersected with, a class-like Psalm doesn't know, or one with an ancestor Psalm
     * doesn't know: it may implement any interface, ArrayAccess included
     *
     * @internal
     */
    final public function hasUnknownClassLike(Codebase $codebase): bool
    {
        if (!$this instanceof TNamedObject) {
            return false;
        }

        foreach ([$this, ...$this->extra_types] as $part) {
            if ($part instanceof TNamedObject
                && (!$codebase->classlike_storage_provider->has($part->value)
                    || ($codebase->classlike_storage_provider->get($part->value)->details?->invalid_dependencies ?? []) !== [])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * SimpleXMLElement and the classes extending it take offsets without implementing ArrayAccess
     *
     * @internal
     */
    final protected function isSimpleXmlElement(Codebase $codebase): bool
    {
        if (!$this instanceof TNamedObject) {
            return false;
        }

        if (strtolower($this->value) === 'simplexmlelement'
            || ($codebase->classlike_storage_provider->has($this->value)
                && $codebase->classExtendsOrImplements($this->value, 'SimpleXMLElement'))
        ) {
            return true;
        }

        foreach ($this->extra_types as $extra_type) {
            if ($extra_type->isSimpleXmlElement($codebase)) {
                return true;
            }
        }

        return false;
    }

    public function isArrayAccessibleWithIntOrStringKey(Codebase $codebase): bool
    {
        return $this instanceof TString
            || $this->isArrayAccessibleWithStringKey($codebase)
            || $this->hasNativeReadOffset(false);
    }

    /**
     * DOM node lists have positional read offsets. DOM maps, HTML collections and ResourceBundle also have named
     * offsets.
     *
     * @internal
     * @psalm-mutation-free
     */
    private function hasNativeReadOffset(bool $by_name): bool
    {
        if (!$this instanceof TNamedObject) {
            return false;
        }

        $accessor = $this->getNativeOffsetAccessor($by_name);

        return $accessor !== null && (!$by_name || $accessor['method'] !== 'item');
    }

    public function hasArrayAccessInterface(Codebase $codebase): bool
    {
        return $this->isOrImplements($codebase, 'arrayaccess', 'ArrayAccess');
    }

    /**
     * Whether the type is the interface, or a class or interface that implements or extends it, or is intersected
     * with one
     *
     * @internal
     * @psalm-assert-if-true TNamedObject $this
     */
    final protected function isOrImplements(Codebase $codebase, string $interface_lc, string $interface): bool
    {
        if (!$this instanceof TNamedObject) {
            return false;
        }

        if (strtolower($this->value) === $interface_lc
            || ($codebase->classOrInterfaceExists($this->value)
                && ($codebase->classImplements($this->value, $interface)
                    || $codebase->interfaceExtends($this->value, $interface)))
        ) {
            return true;
        }

        foreach ($this->extra_types as $extra_type) {
            if ($extra_type->isOrImplements($codebase, $interface_lc, $interface)) {
                return true;
            }
        }

        return false;
    }

    #[Override]
    public function visit(TypeVisitor $visitor): bool
    {
        foreach ($this->getChildNodeKeys() as $key) {
            /** @psalm-suppress MixedAssignment */
            $value = $this->{$key};
            if (is_array($value)) {
                /** @psalm-suppress MixedAssignment */
                foreach ($value as $type) {
                    if (!$type instanceof TypeNode) {
                        continue;
                    }

                    if ($visitor->traverse($type) === false) {
                        return false;
                    }
                }
            } elseif ($value instanceof TypeNode) {
                if ($visitor->traverse($value) === false) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingAnyTypeHint
     */
    #[Override]
    public static function visitMutable(MutableTypeVisitor $visitor, &$node, bool $cloned): bool
    {
        foreach ($node->getChildNodeKeys() as $key) {
            /** @psalm-suppress MixedAssignment */
            $value = $node->{$key};
            $result = true;
            if (is_array($value)) {
                $changed = false;
                /** @psalm-suppress MixedAssignment */
                foreach ($value as $offset => $type) {
                    if (!$type instanceof TypeNode) {
                        continue;
                    }

                    $type_orig = $type;
                    $result = $visitor->traverse($type);
                    if ($type !== $type_orig) {
                        $value[$offset] = $type;
                        $changed = true;
                    }
                    if (!$result) {
                        break;
                    }
                }
            } elseif ($value instanceof TypeNode) {
                $value_orig = $value;
                $result = $visitor->traverse($value);
                $changed = $value !== $value_orig;
            } else {
                continue;
            }

            if ($changed) {
                if (!$cloned) {
                    $node = clone $node;
                    $cloned = true;
                }
                if ($key === 'extra_types') {
                    /** @var array<Atomic> $value */
                    $new = [];
                    foreach ($value as $type) {
                        $new[$type->getKey()] = $type;
                    }
                    $value = $new;
                }
                $node->{$key} = $value;
            }
            if ($result === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return list<'array_type'|'as'|'as_type'|'as_unknown_type'|'callable'|'classlike_type'|'conditional_type'
     *     |'constant_keys'|'disjoint_shapes'|'disjoint_shapes_beside_empty'|'else_type'|'extra_types'
     *     |'fallback_params'|'if_type'|'offset'|'params'|'properties'|'purity'|'return_type'|'subject_type'
     *     |'templates'|'type'|'type_params'|'types'|'union_bound'|'value'|'value_param'|'values'>
     * @psalm-pure
     */
    protected function getChildNodeKeys(): array
    {
        return [];
    }

    /**
     * The id of the type, see getId()
     */
    #[Override]
    final public function __toString(): string
    {
        return $this->getId();
    }

    /**
     * The string that identifies the type: two types are the same type when they have the same id. Types are compared,
     * cached and named in issue messages by their id. Without $exact, literals and refinements are left out:
     *
     *     exact             not exact
     *     5                 int
     *     'a'               string
     *     non-empty-string  string
     *
     * A type that extends Atomic directly must override it. A type that extends one of Psalm's types inherits that
     * type's id: override getId() along with getKey().
     *
     * @psalm-mutation-free
     */
    public function getId(bool $exact = true): string
    {
        throw new LogicException(static::class . ' must override getId()');
    }

    /**
     * How the type is written in the string form of an assertion: `int(5)` and `string(a)` for literals, the id
     * otherwise
     *
     * @psalm-mutation-free
     */
    public function getAssertionString(): string
    {
        return $this->getId();
    }

    /**
     * The type as Psalm writes it in the docblocks and stubs it generates (`--alter`, stub generation), with class
     * names shortened by $namespace and $aliased_classes. With $use_phpdoc_format, for `@param` and `@return`,
     * literals and refinements are left out; without it, for `@psalm-param` and `@psalm-return`, they are kept:
     *
     *     with $use_phpdoc_format  without
     *     int                      5
     *     string                   non-empty-string
     *
     * Defaults to getId(), not exact with $use_phpdoc_format. A type whose id can't be written in a docblock
     * (`empty-mixed`, a type variable) overrides it.
     *
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-mutation-free
     */
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        return $this->getId(!$use_phpdoc_format);
    }

    /**
     * The type as a native type declaration (`?int`, `int|string`) for the given PHP version, null when it can't be
     * declared natively in that version
     *
     * @psalm-mutation-free
     * @param  array<lowercase-string, string> $aliased_classes
     */
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): ?string {
        return null;
    }

    /**
     * Whether the native type is enough, without a docblock. It is for a literal: `5` is declared `int`
     *
     * @psalm-mutation-free
     */
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
    }

    /**
     * @return static
     * @psalm-mutation-free
     */
    public function replaceTemplateTypesWithStandins(
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer = null,
        ?Atomic $input_type = null,
        ?int $input_arg_offset = null,
        ?string $calling_class = null,
        ?string $calling_function = null,
        bool $replace = true,
        bool $add_lower_bound = false,
        int $depth = 0,
    ): self {
        // do nothing
        return $this;
    }

    /**
     * @return static
     * @psalm-mutation-free
     */
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): self {
        // do nothing
        return $this;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        return $other_type::class === static::class;
    }

    /**
     * Whether the other type is this one, or an array made of the same types. Two other objects that say the same may
     * be said to differ
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isSameAs(self $other): bool
    {
        if ($this === $other) {
            return true;
        }

        if ($this::class !== $other::class
            || $this->from_docblock !== $other->from_docblock
            || $this->from_type_variable !== $other->from_type_variable
        ) {
            return false;
        }

        if ($this instanceof TString && $other instanceof TString) {
            return $this->is_php_binary === $other->is_php_binary
                && ($this::class === TString::class
                    || $this::class === TNonEmptyString::class
                    || $this::class === TNonFalsyString::class
                    || ($this::class === TLiteralString::class
                        && $other instanceof TLiteralString
                        && $this->value === $other->value));
        }

        if ($this instanceof TLiteralInt && $other instanceof TLiteralInt) {
            return $this->value === $other->value;
        }

        if ($this instanceof TMixed && $other instanceof TMixed) {
            return $this::class === TMixed::class
                && $this->from_loop_isset === $other->from_loop_isset
                && $this->is_number === $other->is_number;
        }

        return $this::class === TInt::class
            || $this::class === TFloat::class
            || $this::class === TBool::class
            || $this::class === TTrue::class
            || $this::class === TFalse::class
            || $this::class === TNull::class;
    }

    /**
     * @psalm-mutation-free
     */
    public function isTruthy(): bool
    {
        if ($this instanceof TTrue) {
            return true;
        }

        if ($this instanceof TLiteralInt && $this->value !== 0) {
            return true;
        }

        if ($this instanceof TLiteralFloat && $this->value !== 0.0) {
            return true;
        }

        if ($this instanceof TLiteralString &&
            ($this->value !== '' && $this->value !== '0')
        ) {
            return true;
        }

        if ($this instanceof TNonFalsyString
            || $this instanceof TNonFalsyNumericString
            || $this instanceof TNonFalsyNonspecificLiteralString
        ) {
            return true;
        }

        if ($this instanceof TNonEmptyArray) {
            return true;
        }

        if ($this instanceof TNonEmptyScalar) {
            return true;
        }

        if ($this instanceof TNonEmptyMixed) {
            return true;
        }

        if ($this instanceof TObject) {
            return true;
        }

        if ($this instanceof TNamedObject && !$this->isObjectThatMayBeFalsy()) {
            return true;
        }

        if ($this instanceof TIntRange && !$this->contains(0)) {
            return true;
        }

        if ($this instanceof TClassString) {
            return true;
        }

        if ($this instanceof TDependentGetClass
            || $this instanceof TDependentGetType
            || $this instanceof TDependentGetDebugType
        ) {
            return true;
        }

        if ($this instanceof TTraitString) {
            return true;
        }

        if ($this instanceof TResource || $this instanceof TClosedResource) {
            return true;
        }

        // a callable is a non-empty string, a non-empty array or an object
        if ($this instanceof TCallable) {
            return true;
        }

        if ($this instanceof TKeyedArray) {
            return $this->isNonEmpty();
        }

        if ($this instanceof TTemplateParam && $this->as->isAlwaysTruthy()) {
            // An always-truthy mixed bound is non-empty-mixed, which explicitly excludes falsy objects.
            return $this->as->isMixed() || !$this->isObjectThatMayBeFalsy();
        }

        // `T&Foo` and `iterable&Countable` are objects
        if (($this instanceof TTemplateParam || $this instanceof TIterable)
            && array_any($this->extra_types, static fn(Atomic $type): bool => $type->isTruthy())
            && !$this->isObjectThatMayBeFalsy()
        ) {
            return true;
        }

        //we can't be sure the type is always truthy
        return false;
    }

    /**
     * Whether the type is, or is intersected with, one of the classes whose objects may be cast to false
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isObjectThatMayBeFalsy(): bool
    {
        if ($this instanceof TNamedObject
            && ($this->value === 'SimpleXMLElement'
                || $this->value === 'SimpleXMLIterator'
                // false when the number is 0
                || $this->value === 'BcMath\\Number'
                || $this->value === 'GMP'
                || $this->isChildOfSimpleXmlElement())
        ) {
            return true;
        }

        if (!$this instanceof TNamedObject && !$this instanceof TTemplateParam && !$this instanceof TIterable) {
            return false;
        }

        foreach ($this->extra_types as $extra_type) {
            if ($extra_type->isObjectThatMayBeFalsy()) {
                return true;
            }
        }

        if ($this instanceof TTemplateParam) {
            foreach ($this->as->getAtomicTypes() as $bound_type) {
                if ($bound_type->isObjectThatMayBeFalsy()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    private function isChildOfSimpleXmlElement(): bool
    {
        if (!$this instanceof TNamedObject) {
            return false;
        }

        $storage_provider = new ClassLikeStorageProvider();

        return $storage_provider->has($this->value)
            && isset($storage_provider->get($this->value)->parent_classes['simplexmlelement']);
    }

    /**
     * @psalm-mutation-free
     */
    public function isFalsy(): bool
    {
        if ($this instanceof TFalse) {
            return true;
        }

        if ($this instanceof TLiteralInt && $this->value === 0) {
            return true;
        }

        if ($this instanceof TLiteralFloat && $this->value === 0.0) {
            return true;
        }

        if ($this instanceof TLiteralString &&
            ($this->value === '' || $this->value === '0')
        ) {
            return true;
        }

        if ($this instanceof TNull) {
            return true;
        }

        if ($this instanceof TEmptyMixed) {
            return true;
        }

        if ($this instanceof TEmptyNumeric) {
            return true;
        }

        if ($this instanceof TEmptyScalar) {
            return true;
        }

        if ($this instanceof TTemplateParam && $this->as->isAlwaysFalsy()) {
            return true;
        }

        if ($this instanceof TIntRange &&
            $this->min_bound === 0 &&
            $this->max_bound === 0
        ) {
            return true;
        }

        if ($this instanceof TArray && $this->isEmptyArray()) {
            return true;
        }

        //we can't be sure the type is always falsy
        return false;
    }
}
