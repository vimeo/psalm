<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Generator;
use InvalidArgumentException;
use PhpParser;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeTraverser;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Exception\UnpopulatedClasslikeException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\ReturnAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\UnanalyzedCodeReferences;
use Psalm\Internal\FileManipulation\ClassDocblockManipulator;
use Psalm\Internal\FileManipulation\CodeMigration;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\Reflector\TemplateTagParser;
use Psalm\Internal\PhpVisitor\TraitFinder;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Issue\ClassMustBeFinal;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\MissingImmutableAnnotation;
use Psalm\Issue\MissingInterfaceImmutableAnnotation;
use Psalm\Issue\PossiblyUnusedClassConstant;
use Psalm\Issue\PossiblyUnusedEnumCase;
use Psalm\Issue\PossiblyUnusedMethod;
use Psalm\Issue\PossiblyUnusedParam;
use Psalm\Issue\PossiblyUnusedProperty;
use Psalm\Issue\PossiblyUnusedReturnValue;
use Psalm\Issue\UnusedClass;
use Psalm\Issue\UnusedClassConstant;
use Psalm\Issue\UnusedConstructor;
use Psalm\Issue\UnusedMethod;
use Psalm\Issue\UnusedParam;
use Psalm\Issue\UnusedProperty;
use Psalm\Issue\UnusedReturnValue;
use Psalm\IssueBuffer;
use Psalm\Node\VirtualNode;
use Psalm\Progress\Progress;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionProperty;
use UnexpectedValueException;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_push;
use function array_values;
use function count;
use function explode;
use function get_declared_classes;
use function get_declared_interfaces;
use function implode;
use function in_array;
use function is_array;
use function ltrim;
use function min;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function rtrim;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strstr;
use function strtolower;
use function substr;
use function token_get_all;
use function trim;

use const ARRAY_FILTER_USE_BOTH;
use const PHP_EOL;
use const SORT_STRING;
use const T_ATTRIBUTE;
use const T_CLASS;
use const T_COMMENT;
use const T_CONST;
use const T_DOC_COMMENT;
use const T_FINAL;
use const T_PRIVATE;
use const T_PROTECTED;
use const T_PUBLIC;
use const T_READONLY;
use const T_STRING;
use const T_WHITESPACE;

/**
 * @internal
 *
 * Handles information about classes, interfaces and traits
 * @psalm-import-type CapabilitySet from Capabilities
 * @psalm-type ClassLikesThreadData = array{
 *     array<lowercase-string, bool>,
 *     array<lowercase-string, int-mask-of<self::KIND_*>>,
 *     array<string, int-mask-of<self::KIND_*>>,
 *     array<lowercase-string, string>,
 *     array<string, bool>,
 *     array<lowercase-string, true>,
 * }
 * @psalm-type UnusedMember = array{
 *     CodeIssue,
 *     array<array-key, string>,
 *     ?string,
 *     ?CodeLocation,
 * }
 */
final class ClassLikes
{
    /**
     * Magic methods PHP may call without a call Psalm can see; the others (`__get`, `__call`, ...)
     * are referenced where the access that triggers them is analysed.
     *
     * @var array<lowercase-string, true>
     */
    private const IMPLICITLY_CALLED_METHODS = [
        '__destruct' => true,
        '__clone' => true,
        '__invoke' => true,
        '__unset' => true,
        '__isset' => true,
        '__sleep' => true,
        '__wakeup' => true,
        '__serialize' => true,
        '__unserialize' => true,
        '__set_state' => true,
        '__debuginfo' => true,
        '__tostring' => true, // e.g. by array_unique()
    ];

    private const KIND_CLASS = 1;
    private const KIND_INTERFACE = 2;
    private const KIND_TRAIT = 4;
    private const KIND_ENUM = 8;

    /**
     * The mixed member name of a constant or enum case whose name or class is not known: followed by `a::` for any
     * constant of the class `a`, or by `::NAME` for the constant NAME of any class
     */
    public const ANY_CONSTANT = '#';

    /**
     * The issues only consolidateAnalyzedData() reports, which a run of some files skips
     */
    public const CONSOLIDATED_DATA_ISSUES = [
        ClassMustBeFinal::class,
        MissingImmutableAnnotation::class,
        MissingInterfaceImmutableAnnotation::class,
        PossiblyUnusedClassConstant::class,
        PossiblyUnusedEnumCase::class,
        PossiblyUnusedMethod::class,
        PossiblyUnusedParam::class,
        PossiblyUnusedProperty::class,
        PossiblyUnusedReturnValue::class,
        UnusedClass::class,
        UnusedClassConstant::class,
        UnusedConstructor::class,
        UnusedMethod::class,
        UnusedParam::class,
        UnusedProperty::class,
        UnusedReturnValue::class,
    ];

    /**
     * @var array<lowercase-string, bool>
     */
    private array $existing_classlikes_lc = [];

    /**
     * The kind each name was last registered with; merging the data of scanner workers that disagree can
     * leave several.
     *
     * @var array<lowercase-string, int-mask-of<self::KIND_*>>
     */
    private array $classlike_kinds_lc = [];

    /**
     * The kinds each spelling of a name was registered with.
     *
     * @var array<string, int-mask-of<self::KIND_*>>
     */
    private array $classlike_kinds = [];

    /**
     * @var array<lowercase-string, string>
     */
    private array $classlike_aliases_map = [];

    /**
     * @var array<string, bool>
     */
    private array $existing_classlike_aliases = [];

    /**
     * The names declared under `if (false)`, see FileStorage::$never_declared_classlikes
     *
     * @var array<lowercase-string, true>
     */
    private array $never_declared_classlikes = [];

    /**
     * @var array<string, PhpParser\Node\Stmt\Trait_>
     */
    private array $trait_nodes = [];

    private ?UnshippedCode $unshipped_code = null;

    public function __construct(
        private readonly Config $config,
        private readonly ClassLikeStorageProvider $classlike_storage_provider,
        public FileReferenceProvider $file_reference_provider,
        private readonly Scanner $scanner,
    ) {
        $this->collectPredefinedClassLikes();
    }

    private function collectPredefinedClassLikes(): void
    {
        /** @var array<int, string> */
        $predefined_classes = get_declared_classes();

        foreach ($predefined_classes as $predefined_class) {
            $predefined_class = (string) preg_replace('/^\\\/', '', $predefined_class, 1);
            /** @psalm-suppress ArgumentTypeCoercion */
            $reflection_class = new ReflectionClass($predefined_class);

            if (!$reflection_class->isUserDefined() && $reflection_class->name === $predefined_class) {
                $this->addFullyQualifiedName($predefined_class, self::KIND_CLASS);
            }
        }

        /** @var array<int, string> */
        $predefined_interfaces = get_declared_interfaces();

        foreach ($predefined_interfaces as $predefined_interface) {
            $predefined_interface = (string) preg_replace('/^\\\/', '', $predefined_interface, 1);
            /** @psalm-suppress ArgumentTypeCoercion */
            $reflection_class = new ReflectionClass($predefined_interface);

            if (!$reflection_class->isUserDefined() && $reflection_class->name === $predefined_interface) {
                $this->addFullyQualifiedName($predefined_interface, self::KIND_INTERFACE);
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addFullyQualifiedClassName(string $fq_class_name, ?string $file_path = null): void
    {
        $this->addFullyQualifiedName($fq_class_name, self::KIND_CLASS, $file_path);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addFullyQualifiedInterfaceName(string $fq_class_name, ?string $file_path = null): void
    {
        $this->addFullyQualifiedName($fq_class_name, self::KIND_INTERFACE, $file_path);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addFullyQualifiedTraitName(string $fq_class_name, ?string $file_path = null): void
    {
        $this->addFullyQualifiedName($fq_class_name, self::KIND_TRAIT, $file_path);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addFullyQualifiedEnumName(string $fq_class_name, ?string $file_path = null): void
    {
        $this->addFullyQualifiedName($fq_class_name, self::KIND_ENUM, $file_path);
    }

    /**
     * @param self::KIND_* $kind
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function addFullyQualifiedName(string $fq_class_name, int $kind, ?string $file_path = null): void
    {
        $fq_class_name_lc = strtolower($fq_class_name);
        $this->existing_classlikes_lc[$fq_class_name_lc] = true;
        $this->classlike_kinds_lc[$fq_class_name_lc] = $kind;
        $this->classlike_kinds[$fq_class_name] = ($this->classlike_kinds[$fq_class_name] ?? 0) | $kind;

        if ($file_path) {
            $this->scanner->setClassLikeFilePath($fq_class_name_lc, $file_path);
        }
    }

    /**
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getMatchingClassLikeNames(string $stub): array
    {
        $matching_classes = [];

        if (str_starts_with($stub, '*')) {
            $stub = substr($stub, 1);
        }

        $fully_qualified = false;

        if (str_starts_with($stub, '\\')) {
            $fully_qualified = true;
            $stub = substr($stub, 1);
        } else {
            // for any not-fully-qualified class name the bit we care about comes after a dash
            [, $stub] = explode('-', $stub);
        }

        $stub = preg_quote(strtolower($stub));

        if ($fully_qualified) {
            $stub = '^' . $stub;
        } else {
            $stub = '(^|\\\)' . $stub;
        }

        foreach ([self::KIND_CLASS, self::KIND_INTERFACE] as $kind) {
            foreach ($this->classlike_kinds as $fq_classlike_name => $kinds) {
                if ($kinds & $kind && preg_match('@' . $stub . '.*@i', $fq_classlike_name)) {
                    $matching_classes[] = $fq_classlike_name;
                }
            }
        }

        return $matching_classes;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function hasFullyQualifiedClassName(
        string $fq_class_name,
        ?CodeLocation $location = null,
        ?Context $context = null,
    ): bool {
        return $this->hasFullyQualifiedName($fq_class_name, self::KIND_CLASS, $location, $context);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function hasFullyQualifiedTraitName(
        string $fq_class_name,
        ?CodeLocation $location = null,
        ?Context $context = null,
    ): bool {
        return $this->hasFullyQualifiedName($fq_class_name, self::KIND_TRAIT, $location, $context);
    }

    /**
     * Whether $fq_class_name is a classlike of one of $kinds. A class, interface or enum registered without storage
     * exists, but is not referenced.
     *
     * @param int-mask-of<self::KIND_*> $kinds
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function hasFullyQualifiedName(
        string $fq_class_name,
        int $kinds,
        ?CodeLocation $location,
        ?Context $context,
    ): bool {
        $fq_class_name_lc = strtolower($fq_class_name);

        $found_kinds = $this->classlike_kinds_lc[$fq_class_name_lc] ?? 0;

        if ($found_kinds === 0 && isset($this->classlike_aliases_map[$fq_class_name_lc])) {
            $fq_class_name_lc = $this->getUnAliasedNameLc($fq_class_name);
            $found_kinds = $this->classlike_kinds_lc[$fq_class_name_lc] ?? 0;
        }

        if (!($found_kinds & $kinds)) {
            // a diff run analyses the code again once a changed file declares the name
            if ($found_kinds === 0 && ($location !== null || $context !== null)) {
                $this->file_reference_provider->code_use_graph->addReference(
                    CodeUseGraph::missingClassNode($fq_class_name_lc),
                    $context,
                    $location,
                );
            }

            return false;
        }

        // addReference() records nothing without a location or a context
        if ($location === null && $context === null) {
            return true;
        }

        if (($kinds & self::KIND_TRAIT) === 0 && !$this->classlike_storage_provider->has($fq_class_name_lc)) {
            return true;
        }

        $this->file_reference_provider->code_use_graph->addReference(
            CodeUseGraph::classNode($fq_class_name_lc),
            $context,
            $location,
        );

        return true;
    }

    /**
     * Check whether a class/interface exists
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function classOrInterfaceExists(
        string $fq_class_name,
        ?CodeLocation $location = null,
        ?Context $context = null,
    ): bool {
        return $this->classOrOtherKindExists($fq_class_name, self::KIND_INTERFACE, $location, $context);
    }

    /**
     * Check whether a class/interface exists
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function classOrInterfaceOrEnumExists(
        string $fq_class_name,
        ?CodeLocation $location = null,
        ?Context $context = null,
    ): bool {
        return $this->classOrOtherKindExists(
            $fq_class_name,
            self::KIND_INTERFACE | self::KIND_ENUM,
            $location,
            $context,
        );
    }

    /**
     * Whether the class, or the interface, extends one that Psalm does not know, directly or not: it may be more than
     * what is known of it
     *
     * @psalm-mutation-free
     */
    public function hasUnknownParent(string $fq_class_name): bool
    {
        $storage = $this->getStorageFor($fq_class_name);

        return $storage !== null
            && ($storage->is_interface
                ? $storage->invalid_dependencies !== []
                // a parent named by a class_alias() scanned after the class keeps the name of the alias
                : array_any(
                    array_keys($storage->parent_classes),
                    fn(string $parent): bool => isset(
                        $storage->invalid_dependencies[$this->getUnAliasedNameLc($parent)],
                    ),
                ));
    }

    /**
     * Whether an object that is no Throwable for what Psalm knows of its class may still be one: not when a part of the
     * type, or the bound of a template, is a class whose parents are all known
     *
     * @psalm-mutation-free
     */
    public function mayBeUnknownThrowable(Atomic $type): bool
    {
        $may_be_throwable = false;
        $parts = [$type];

        while (($part = array_pop($parts)) !== null) {
            if ($part instanceof TTemplateParam) {
                $parts = [...$parts, ...$part->extra_types];

                if ($part->as->isSingleAtomic()) {
                    $parts[] = $part->as->getSingleAtomic();
                }
            } elseif ($part instanceof TNamedObject) {
                $parts = [...$parts, ...$part->extra_types];
                $storage = $this->getStorageFor($part->value);

                if ($storage === null || $this->hasUnknownParent($part->value)) {
                    $may_be_throwable = true;
                } elseif (!$storage->is_interface) {
                    return false;
                }
            }
        }

        return $may_be_throwable;
    }

    /**
     * Whether one may extend or implement the other through a parent Psalm does not know: not when both extend the same
     * class, and an interface never extends a class
     *
     * @psalm-mutation-free
     */
    public function mayBeRelatedThroughUnknownParent(string $fq_class_name, string $other_fq_class_name): bool
    {
        $storage = $this->getStorageFor($fq_class_name);
        $other_storage = $this->getStorageFor($other_fq_class_name);

        return $storage !== null
            && $other_storage !== null
            && array_intersect_key($storage->parent_classes, $other_storage->parent_classes) === []
            && (($this->hasUnknownParent($fq_class_name)
                    && (!$storage->is_interface || $other_storage->is_interface))
                || ($this->hasUnknownParent($other_fq_class_name)
                    && (!$other_storage->is_interface || $storage->is_interface)));
    }

    /**
     * classExists() or the exists check of one of $other_kinds, in one lookup
     *
     * @param int-mask-of<self::KIND_INTERFACE|self::KIND_ENUM> $other_kinds
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function classOrOtherKindExists(
        string $fq_class_name,
        int $other_kinds,
        ?CodeLocation $location,
        ?Context $context,
    ): bool {
        if ($fq_class_name === 'Generator') {
            return true;
        }

        return $this->hasFullyQualifiedName(
            $fq_class_name,
            self::KIND_CLASS | $other_kinds,
            $location,
            $context,
        );
    }

    /**
     * Determine whether or not a given class exists
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function classExists(
        string $fq_class_name,
        ?CodeLocation $location = null,
        ?Context $context = null,
    ): bool {
        if ($fq_class_name === 'Generator') {
            return true;
        }

        return $this->hasFullyQualifiedClassName(
            $fq_class_name,
            $location,
            $context,
        );
    }

    /**
     * Whether the properties of a class cannot be determined statically: it is, extends or implements
     * one of the universal object crates of the config. A class that only extends or implements one still has
     * the properties it declares, so those are not crate properties when the property name is given.
     *
     * @psalm-capabilities read-props
     */
    public function isUniversalObjectCrate(string $fq_class_name, ?string $property_name = null): bool
    {
        $crates = $this->config->getUniversalObjectCrates();
        $class_name_lc = strtolower($fq_class_name);

        if (in_array($class_name_lc, $crates, true)) {
            return true;
        }

        if (!$this->classlike_storage_provider->has($class_name_lc)) {
            return false;
        }

        $storage = $this->classlike_storage_provider->get($class_name_lc);

        foreach ($crates as $crate) {
            if (isset($storage->parent_classes[$crate])
                || isset($storage->class_implements[$crate])
                || isset($storage->parent_interfaces[$crate])
            ) {
                return $property_name === null || !isset($storage->declaring_property_ids[$property_name]);
            }
        }

        return false;
    }

    /**
     * Determine whether or not a class extends a parent
     *
     * @psalm-mutation-free
     * @throws UnpopulatedClasslikeException when called on unpopulated class
     * @throws InvalidArgumentException when class does not exist
     */
    public function classExtends(string $fq_class_name, string $possible_parent, bool $from_api = false): bool
    {
        $fq_class_name_lc = $this->getUnAliasedNameLc($fq_class_name);

        if ($fq_class_name_lc === 'generator') {
            return false;
        }

        $class_storage = $this->classlike_storage_provider->get($fq_class_name_lc);

        if ($from_api && !$class_storage->populated) {
            throw new UnpopulatedClasslikeException($fq_class_name);
        }

        return isset($class_storage->parent_classes[$this->getUnAliasedNameLc($possible_parent)]);
    }

    /**
     * Check whether a class implements an interface
     *
     * @psalm-mutation-free
     */
    public function classImplements(string $fq_class_name, string $interface): bool
    {
        $interface_id = $this->getUnAliasedNameLc($interface);
        $fq_class_name_lc = $this->getUnAliasedNameLc($fq_class_name);

        if ($interface_id === 'callable' && $fq_class_name_lc === 'closure') {
            return true;
        }

        if ($interface_id === 'traversable'
            && ($fq_class_name_lc === 'generator' || $fq_class_name_lc === 'iterator')
        ) {
            return true;
        }

        if (!$this->classlike_storage_provider->has($fq_class_name_lc)) {
            return false;
        }

        $class_implements = $this->classlike_storage_provider->get($fq_class_name_lc)->class_implements;

        if (isset($class_implements[$interface_id])) {
            return true;
        }

        // only an alias can resolve to another name than the one checked above
        foreach ($class_implements as $implementing_interface_lc => $_) {
            if (isset($this->classlike_aliases_map[$implementing_interface_lc])
                && $this->getUnAliasedNameLc($implementing_interface_lc) === $interface_id
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function interfaceExists(
        string $fq_interface_name,
        ?CodeLocation $location = null,
        ?Context $context = null,
    ): bool {
        return $this->hasFullyQualifiedName($fq_interface_name, self::KIND_INTERFACE, $location, $context);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function enumExists(
        string $fq_enum_name,
        ?CodeLocation $location = null,
        ?Context $context = null,
    ): bool {
        return $this->hasFullyQualifiedName($fq_enum_name, self::KIND_ENUM, $location, $context);
    }

    /**
     * @psalm-mutation-free
     */
    public function interfaceExtends(string $interface_name, string $possible_parent): bool
    {
        return isset($this->getParentInterfaces($interface_name)[$this->getUnAliasedNameLc($possible_parent)]);
    }

    /**
     * The classes each class implementing the interface extends: those its `@psalm-require-extends` and those of the
     * interfaces it extends name, without the ones another of them extends
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getRequiredParentClasses(string $fq_interface_name): array
    {
        $interface_name_lc = $this->getUnAliasedNameLc($fq_interface_name);

        if (!$this->classlike_storage_provider->has($interface_name_lc)) {
            return [];
        }

        $storage = $this->classlike_storage_provider->get($interface_name_lc);

        if (!$storage->is_interface) {
            return [];
        }

        $required_classes = [];

        foreach ([$interface_name_lc, ...array_keys($storage->parent_interfaces)] as $name_lc) {
            $requirement = $this->classlike_storage_provider->has($name_lc)
                ? $this->classlike_storage_provider->get($name_lc)->extension_requirement
                : null;

            if ($requirement !== null) {
                $required_class = $this->getUnAliasedName($requirement);

                if ($this->classlike_storage_provider->has($required_class)) {
                    $required_classes[strtolower($required_class)] = $this->classlike_storage_provider
                        ->get($required_class);
                }
            }
        }

        return array_values(array_map(
            static fn(ClassLikeStorage $required): string => $required->name,
            array_filter(
                $required_classes,
                static fn(ClassLikeStorage $required): bool => !array_any(
                    $required_classes,
                    static fn(ClassLikeStorage $other): bool
                        => isset($other->parent_classes[strtolower($required->name)]),
                ),
            ),
        ));
    }

    /**
     * An object of an interface that requires its implementing classes to extend a class is an object of that class
     * too: `SampleInterface&SomeClass`
     *
     * @psalm-mutation-free
     */
    public function withRequiredParentClass(TNamedObject $object): TNamedObject
    {
        $parts = [$object, ...$object->extra_types];

        foreach ($parts as $part) {
            if (!$part instanceof TNamedObject) {
                continue;
            }

            foreach ($this->getRequiredParentClasses($part->value) as $required_class) {
                foreach ($parts as $other_part) {
                    if ($other_part instanceof TNamedObject
                        && $this->classlike_storage_provider->has($other_part->value)
                        && (strtolower($this->classlike_storage_provider->get($other_part->value)->name)
                                === strtolower($required_class)
                            || $this->classExtends($other_part->value, $required_class))
                    ) {
                        continue 2;
                    }
                }

                $required_object = new TNamedObject($required_class);
                $object = $object->addIntersectionType($required_object);
                $parts[] = $required_object;
            }
        }

        return $object;
    }

    /**
     * @return array<lowercase-string, string>   all interfaces extended by $interface_name
     * @psalm-mutation-free
     */
    public function getParentInterfaces(string $fq_interface_name): array
    {
        return $this->classlike_storage_provider->get($this->getUnAliasedNameLc($fq_interface_name))
            ->parent_interfaces;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function traitExists(string $fq_trait_name, ?CodeLocation $location = null, ?Context $context = null): bool
    {
        return $this->hasFullyQualifiedTraitName($fq_trait_name, $location, $context);
    }

    /**
     * Determine whether or not a class has the correct casing
     *
     * @psalm-mutation-free
     */
    public function classHasCorrectCasing(string $fq_class_name): bool
    {
        return $fq_class_name === 'Generator' || $this->hasCorrectCasing($fq_class_name, self::KIND_CLASS);
    }

    /**
     * @psalm-mutation-free
     */
    public function interfaceHasCorrectCasing(string $fq_interface_name): bool
    {
        return $this->hasCorrectCasing($fq_interface_name, self::KIND_INTERFACE);
    }

    /**
     * @psalm-mutation-free
     */
    public function enumHasCorrectCasing(string $fq_enum_name): bool
    {
        return $this->hasCorrectCasing($fq_enum_name, self::KIND_ENUM);
    }

    /**
     * @psalm-mutation-free
     */
    public function traitHasCorrectCasing(string $fq_trait_name): bool
    {
        return $this->hasCorrectCasing($fq_trait_name, self::KIND_TRAIT);
    }

    /**
     * @param self::KIND_* $kind
     * @psalm-mutation-free
     */
    private function hasCorrectCasing(string $name, int $kind): bool
    {
        return isset($this->existing_classlike_aliases[$name])
            || (($this->classlike_kinds[$name] ?? 0) & $kind) !== 0;
    }

    public function getTraitNode(string $fq_trait_name): PhpParser\Node\Stmt\Trait_
    {
        $fq_trait_name_lc = strtolower($fq_trait_name);

        if (isset($this->trait_nodes[$fq_trait_name_lc])) {
            return $this->trait_nodes[$fq_trait_name_lc];
        }

        $storage = $this->classlike_storage_provider->get($fq_trait_name);

        if (!$storage->location) {
            throw new UnexpectedValueException('Storage should exist for ' . $fq_trait_name);
        }

        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $file_statements = $codebase->getStatementsForFile(
            $storage->location->file_path,
        );

        $trait_finder = new TraitFinder($fq_trait_name, $storage->stmt_location?->raw_file_start);

        $traverser = new NodeTraverser();
        $traverser->addVisitor(
            $trait_finder,
        );

        $traverser->traverse($file_statements);

        $trait_node = $trait_finder->getNode();

        if ($trait_node) {
            $this->trait_nodes[$fq_trait_name_lc] = $trait_node;

            return $trait_node;
        }

        throw new UnexpectedValueException("Could not locate trait statement for $fq_trait_name");
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addClassAlias(string $fq_class_name, string $alias_name): void
    {
        $this->classlike_aliases_map[strtolower($alias_name)] = $fq_class_name;
        $this->existing_classlike_aliases[$alias_name] = true;
    }

    /**
     * Forgets the class_alias() of a file that is scanned again or deleted, unless another file gave the name to
     * another class since.
     *
     * @psalm-external-mutation-free
     */
    public function removeClassAlias(string $fq_class_name, string $alias_name): void
    {
        $alias_name_lc = strtolower($alias_name);

        if (($this->classlike_aliases_map[$alias_name_lc] ?? null) === $fq_class_name) {
            unset($this->classlike_aliases_map[$alias_name_lc], $this->existing_classlike_aliases[$alias_name]);
        }
    }

    /**
     * @param lowercase-string $fq_class_name_lc
     * @psalm-external-mutation-free
     */
    public function addNeverDeclaredClassLike(string $fq_class_name_lc): void
    {
        $this->never_declared_classlikes[$fq_class_name_lc] = true;
    }

    /**
     * Whether the class-like of the name is declared under `if (false)`, and class_alias() gives the name to another
     * one that Psalm knows
     *
     * @psalm-mutation-free
     */
    public function isReplacedByAlias(string $name): bool
    {
        return isset($this->never_declared_classlikes[strtolower($name)]) && $this->getUnAliasedName($name) !== $name;
    }

    /**
     * Whether the name is a class_alias() that a declaration under `if (false)` documents as deprecated
     *
     * @psalm-capabilities read-props
     */
    public function isDeprecatedAlias(string $name): bool
    {
        return $this->isReplacedByAlias($name)
            && $this->classlike_storage_provider->has($name)
            && $this->classlike_storage_provider->get($name)->deprecated;
    }

    /**
     * Whether class_alias() gives a class the name
     *
     * @psalm-mutation-free
     */
    public function isClassAlias(string $name): bool
    {
        return isset($this->classlike_aliases_map[strtolower($name)]);
    }

    /** @psalm-mutation-free */
    public function getUnAliasedName(string $alias_name): string
    {
        // a name that is no alias is its own: the loop below would return it too
        if ($this->classlike_aliases_map === [] || !isset($this->classlike_aliases_map[strtolower($alias_name)])) {
            return $alias_name;
        }

        $name = $alias_name;
        $never_declared_name = null;
        $seen_names = [];

        do {
            $name_lc = strtolower($name);

            if ($this->existing_classlikes_lc[$name_lc] ?? false) {
                if (!isset($this->never_declared_classlikes[$name_lc])) {
                    return $name;
                }

                $never_declared_name = $name;
            }

            $seen_names[$name_lc] = true;
            $aliased_name = $this->classlike_aliases_map[$name_lc] ?? null;

            if ($aliased_name === null) {
                // the declaration under `if (false)` says more than the alias of an unknown class
                return $never_declared_name ?? $name;
            }

            $name = $aliased_name;
        } while (!isset($seen_names[strtolower($name)]));

        // aliases of each other, in branches that don't run together
        return $this->existing_classlikes_lc[strtolower($alias_name)] ?? false
            ? $alias_name
            : $never_declared_name ?? $alias_name;
    }

    /**
     * getUnAliasedName() in lowercase, lowercasing a name that is no alias only once
     *
     * @return lowercase-string
     * @psalm-mutation-free
     */
    public function getUnAliasedNameLc(string $alias_name): string
    {
        $alias_name_lc = strtolower($alias_name);

        return isset($this->classlike_aliases_map[$alias_name_lc])
            ? strtolower($this->getUnAliasedName($alias_name))
            : $alias_name_lc;
    }

    public function consolidateAnalyzedData(Methods $methods, Progress $progress, bool $find_unused_code): void
    {
        $progress->debug('Checking class references' . PHP_EOL);

        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        $code_use_graph = $codebase->code_use_graph;

        $this->rebuildStructuralEdges($code_use_graph);

        // A method called with a dynamic name is only possibly called, but what
        // it uses must not be reported as definitely unused.
        $potential_calls = $find_unused_code
            ? $this->getPotentialDynamicMethodCalls($codebase->analyzer->getMixedMemberNames())
            : [];

        $code_use_graph->resolve(function (string $node_id): bool {
            $owner_class = CodeUseGraph::getOwnerClass($node_id);

            if ($owner_class === null) {
                return false;
            }

            try {
                $owner_storage = $this->classlike_storage_provider->get($owner_class);
            } catch (InvalidArgumentException) {
                // unknown class, e.g. a caller made up by a plugin
                return true;
            }

            return !$owner_storage->location
                || !$this->config->isInProjectDirs($owner_storage->location->file_path);
        }, $potential_calls);

        // A dynamic entry point remains possibly unused even if it is also
        // referenced by another method in the same recursive call group.
        $dynamic_entry_nodes = [];
        foreach ($potential_calls as $class_calls) {
            foreach ($class_calls as $callees) {
                foreach ($callees as $callee => $_) {
                    $dynamic_entry_nodes[$callee] = true;
                }
            }
        }

        $suggest_purity_annotations = $project_analyzer->suggestsPurityAnnotations();
        $subclass_capabilities = $suggest_purity_annotations
            ? $this->getSubclassCapabilities($codebase->analyzer->mutable_classes)
            : [];

        // the members psalter can remove depend on those of all the classes
        $unused_members = $find_unused_code
            ? $this->getUnusedMembers($methods, $code_use_graph, $dynamic_entry_nodes)
            : [];
        $removable_members = $this->getRemovableMembers($code_use_graph, $unused_members);

        foreach ($this->getProjectClassLikes() as $fq_class_name_lc => $classlike_storage) {
            if ($this->isReplacedByAlias($fq_class_name_lc)) {
                continue;
            }

            if (!$classlike_storage->is_trait) {
                if ($find_unused_code) {
                    if (isset($unused_members[$fq_class_name_lc])) {
                        self::reportOrRemoveUnusedMembers(
                            $codebase,
                            $unused_members[$fq_class_name_lc],
                            $removable_members,
                        );
                    } elseif ($classlike_storage->location !== null) {
                        IssueBuffer::maybeAdd(
                            new UnusedClass(
                                'Class ' . $classlike_storage->name . ' is never used',
                                $classlike_storage->location,
                                $classlike_storage->name,
                            ),
                            $classlike_storage->suppressed_issues,
                        );
                    }

                    // the uses of the params are only recorded then
                    if ($codebase->find_unused_variables) {
                        $this->checkMethodParamReferences($classlike_storage);
                    }
                }

                self::checkClassMustBeFinal($project_analyzer, $classlike_storage);
                $this->findPossibleMethodParamTypes($classlike_storage);
            } elseif (!isset($codebase->analyzer->used_traits[$fq_class_name_lc])) {
                continue;
            }

            if ($suggest_purity_annotations && !$classlike_storage->has_mutations_annotation) {
                $this->checkImmutableAnnotation(
                    $project_analyzer,
                    $classlike_storage,
                    ($codebase->analyzer->mutable_classes[$fq_class_name_lc] ?? Capabilities::NONE)
                        | ($subclass_capabilities[$fq_class_name_lc] ?? Capabilities::NONE),
                );
            }
        }
    }

    private static function checkClassMustBeFinal(
        ProjectAnalyzer $project_analyzer,
        ClassLikeStorage $classlike_storage,
    ): void {
        if ($classlike_storage->public_api
            || $classlike_storage->has_children
            || $classlike_storage->abstract
            || $classlike_storage->final
            || $classlike_storage->is_enum
            || $classlike_storage->is_interface
            || $classlike_storage->location === null
        ) {
            return;
        }

        $code_issue = new ClassMustBeFinal(
            'Class ' . $classlike_storage->name
                . ' is never extended and is not part of the public API, and thus must be made final.',
            $classlike_storage->location,
            $classlike_storage->name,
        );

        IssueBuffer::maybeAdd(
            $code_issue,
            $classlike_storage->suppressed_issues,
            true,
        );

        if ($project_analyzer->getCodebase()->alter_code
            && $classlike_storage->stmt_location !== null
            && !IssueBuffer::isSuppressed($code_issue, $classlike_storage->suppressed_issues)
            && isset($project_analyzer->getIssuesToFix()['ClassMustBeFinal'])
        ) {
            $insert_pos = self::getFinalInsertionPosition($classlike_storage->stmt_location);

            FileManipulationBuffer::add($classlike_storage->stmt_location->file_path, [
                new FileManipulation($insert_pos, $insert_pos, 'final '),
            ]);
        }
    }

    /**
     * Suggests a purity annotation for a class-like without one
     *
     * @param CapabilitySet $capabilities what its methods and its subclasses need
     */
    private function checkImmutableAnnotation(
        ProjectAnalyzer $project_analyzer,
        ClassLikeStorage $classlike_storage,
        int $capabilities,
    ): void {
        if ($classlike_storage->location === null) {
            return;
        }

        $mut = Capabilities::toNamedLevel($capabilities | $this->getRequiredContractCapabilities($classlike_storage));

        if ($mut === Capabilities::NONE) {
            foreach ($classlike_storage->properties as $property) {
                if (!$property->is_static) {
                    // a pure class may not use properties: one declaring them is immutable at best
                    $mut = Capabilities::MUTATION_FREE;
                    break;
                }
            }
        }

        if ($mut === Capabilities::ALL) {
            return;
        }

        $codebase = $project_analyzer->getCodebase();
        $benefit = $project_analyzer->getPuritySuggestionReason();
        $fq_class_name_lc = strtolower($classlike_storage->name);
        $change = $codebase->shouldFixIssueType(
            'MissingImmutableAnnotation',
            $classlike_storage->location->file_path,
            $classlike_storage->suppressed_issues,
        );

        foreach ($project_analyzer->getStatementsForMutations($classlike_storage->location->file_path) as $stmt) {
            [$namespace, $stmts] = $stmt instanceof PhpParser\Node\Stmt\Namespace_
                ? [(string) $stmt->name, $stmt->stmts]
                : ['', [$stmt]];

            foreach ($stmts as $class_stmt) {
                if ($class_stmt instanceof ClassLike
                    && strtolower(ltrim($namespace . '\\' . (string) $class_stmt->name, '\\')) === $fq_class_name_lc
                ) {
                    self::makeImmutable(
                        $mut,
                        $change,
                        $classlike_storage,
                        $class_stmt,
                        $project_analyzer,
                        $benefit,
                    );
                }
            }
        }
    }

    /**
     * The class-likes the files of the project declare, by their lowercase name
     *
     * @return Generator<lowercase-string, ClassLikeStorage, mixed, void>
     * @psalm-capabilities read-props
     */
    private function getProjectClassLikes(): Generator
    {
        foreach ($this->existing_classlikes_lc as $fq_class_name_lc => $_) {
            $storage = $this->getProjectClassLike($fq_class_name_lc);

            if ($storage !== null) {
                yield $fq_class_name_lc => $storage;
            }
        }
    }

    /**
     * @param lowercase-string $fq_class_name_lc
     * @psalm-capabilities read-props
     */
    private function getProjectClassLike(string $fq_class_name_lc): ?ClassLikeStorage
    {
        if (!isset($this->existing_classlikes_lc[$fq_class_name_lc])
            || !$this->classlike_storage_provider->has($fq_class_name_lc)
        ) {
            return null;
        }

        $storage = $this->classlike_storage_provider->get($fq_class_name_lc);

        return $storage->location && $this->config->isInProjectDirs($storage->location->file_path) ? $storage : null;
    }

    /**
     * The parent of a class, if it is a class of the project too and doesn't extend that class itself
     *
     * @param lowercase-string $fq_class_name_lc
     * @psalm-capabilities read-props
     */
    private function getProjectParent(ClassLikeStorage $classlike_storage, string $fq_class_name_lc): ?ClassLikeStorage
    {
        if ($classlike_storage->parent_class === null) {
            return null;
        }

        $parent_storage = $this->getProjectClassLike(strtolower($classlike_storage->parent_class));

        return isset($parent_storage->parent_classes[$fq_class_name_lc]) ? null : $parent_storage;
    }

    private function rebuildStructuralEdges(CodeUseGraph $code_use_graph): void
    {
        if (!$code_use_graph->record_edges) {
            return;
        }

        // the class hierarchy and the public API may have changed since the graph was cached
        $code_use_graph->removeEdgesOfTypes(CodeUseGraph::STRUCTURAL_EDGES);

        foreach ($this->getProjectClassLikes() as $fq_class_name_lc => $classlike_storage) {
            $class_node = CodeUseGraph::classNode($fq_class_name_lc);

            if ($this->isPublicApi($classlike_storage)) {
                $code_use_graph->markAsPublicApi($class_node);
            }

            foreach ($classlike_storage->methods as $method_name => $method_storage) {
                $method_node = CodeUseGraph::functionLikeNode($fq_class_name_lc . '::' . $method_name);

                // a used method means its class is used
                $code_use_graph->addEdge($method_node, $class_node, CodeUseGraph::EDGE_METHOD);

                if ($method_storage->public_api || $this->isPublicApiMember(
                    $classlike_storage,
                    $method_storage->visibility,
                    $method_storage->internal,
                )) {
                    $code_use_graph->markAsPublicApi($method_node);
                }
            }
        }

        foreach ($this->getProjectClassLikes() as $fq_class_name_lc => $classlike_storage) {
            $class_node = CodeUseGraph::classNode($fq_class_name_lc);
            $parent_storage = $this->getProjectParent($classlike_storage, $fq_class_name_lc);

            // calls to an overridden parent or interface method may end up in the overriding method
            foreach ($classlike_storage->declaring_method_ids as $method_name => $declaring_method_id) {
                $is_implicitly_called = isset(self::IMPLICITLY_CALLED_METHODS[$method_name]);

                if ($parent_storage !== null
                    && !$is_implicitly_called
                    && self::isInherited($classlike_storage, $parent_storage, $method_name, $declaring_method_id)
                    && self::overridesNothingElse(
                        $classlike_storage,
                        $parent_storage,
                        $method_name,
                        $declaring_method_id,
                    )
                ) {
                    continue;
                }

                $method_id_lc = strtolower((string) $declaring_method_id);
                $method_node = CodeUseGraph::functionLikeNode($method_id_lc);
                $return_node = CodeUseGraph::functionLikeReturnNode($method_id_lc);

                $code_use_graph->addEdge($return_node, $method_node, CodeUseGraph::EDGE_RETURN);

                if ($is_implicitly_called) {
                    $code_use_graph->addEdge($class_node, $method_node, CodeUseGraph::EDGE_IMPLICIT_CALL);
                }

                $appearing_method_id = $classlike_storage->appearing_method_ids[$method_name] ?? null;

                if ($appearing_method_id !== null
                    && strtolower($appearing_method_id->fq_class_name) === $fq_class_name_lc
                    && strtolower($declaring_method_id->fq_class_name) !== $fq_class_name_lc
                ) {
                    // a trait method is analysed (and records its references) once per using class,
                    // as `UsingClass::method`, while calls resolve to the declaring `Trait::method`
                    $appearing_method_id_lc = $fq_class_name_lc . '::' . $method_name;
                    $appearing_method_node = CodeUseGraph::functionLikeNode($appearing_method_id_lc);
                    $appearing_return_node = CodeUseGraph::functionLikeReturnNode($appearing_method_id_lc);

                    $code_use_graph->addEdge($appearing_return_node, $appearing_method_node, CodeUseGraph::EDGE_RETURN);
                    $code_use_graph->addEdge($appearing_method_node, $class_node, CodeUseGraph::EDGE_METHOD);

                    $method_storage = $this->getStorageFor($declaring_method_id->fq_class_name)
                        ?->methods[$declaring_method_id->method_name] ?? null;

                    if ($method_storage !== null
                        && ($method_storage->public_api || $this->isPublicApiMember(
                            $classlike_storage,
                            $classlike_storage->trait_visibility_map[$method_name] ?? $method_storage->visibility,
                            $method_storage->internal,
                        ))
                    ) {
                        $code_use_graph->markAsPublicApi($appearing_method_node);
                    }

                    // the body is analysed under the name the trait declares, unless `insteadof` replaces it
                    $declared_name = $declaring_method_id->method_name;

                    if ($declared_name !== $method_name
                        && (string) ($classlike_storage->declaring_method_ids[$declared_name] ?? '')
                            === (string) $declaring_method_id
                    ) {
                        $code_use_graph->addEdge(
                            $appearing_method_node,
                            CodeUseGraph::functionLikeNode($fq_class_name_lc . '::' . $declared_name),
                            CodeUseGraph::EDGE_OVERRIDE,
                        );
                    }

                    $code_use_graph->addEdge($method_node, $appearing_method_node, CodeUseGraph::EDGE_OVERRIDE);
                    $code_use_graph->addEdge($return_node, $appearing_return_node, CodeUseGraph::EDGE_OVERRIDE);
                }

                foreach ($classlike_storage->overridden_method_ids[$method_name] ?? [] as $parent_method_id) {
                    $parent_method_id_lc = strtolower((string) $parent_method_id);

                    $code_use_graph->addEdge(
                        CodeUseGraph::functionLikeNode($parent_method_id_lc),
                        $method_node,
                        CodeUseGraph::EDGE_OVERRIDE,
                    );
                    $code_use_graph->addEdge(
                        CodeUseGraph::functionLikeReturnNode($parent_method_id_lc),
                        $return_node,
                        CodeUseGraph::EDGE_OVERRIDE,
                    );
                }
            }

            $constructor_id = $classlike_storage->declaring_method_ids['__construct'] ?? null;

            if ($constructor_id === null) {
                continue;
            }

            $appearing_constructor_id = $classlike_storage->appearing_method_ids['__construct'] ?? $constructor_id;

            // what an inherited constructor uses of the class is recorded as used by the constructor of the class, but
            // `new static()`, `new $class()` and the code outside of the project only call the inherited one
            if (strtolower($appearing_constructor_id->fq_class_name) !== $fq_class_name_lc) {
                $own_constructor_node = CodeUseGraph::functionLikeNode($fq_class_name_lc . '::__construct');

                $code_use_graph->addEdge(
                    CodeUseGraph::functionLikeNode(strtolower((string) $appearing_constructor_id)),
                    $own_constructor_node,
                    CodeUseGraph::EDGE_OVERRIDE,
                );

                $constructor_storage = $this->getStorageFor($constructor_id->fq_class_name)
                    ->methods['__construct'] ?? null;

                if ($constructor_storage !== null && $this->isPublicApiMember(
                    $classlike_storage,
                    $constructor_storage->visibility,
                    $constructor_storage->internal,
                )) {
                    $code_use_graph->markAsPublicApi($own_constructor_node);
                }
            }

            // `new $class()` with the name of a class-like, or `new static()` in it, may run that of a child
            foreach ($classlike_storage->class_implements + $classlike_storage->parent_classes as $ancestor_lc => $_) {
                $code_use_graph->addEdge(
                    CodeUseGraph::childConstructorNode($ancestor_lc),
                    CodeUseGraph::functionLikeNode(strtolower((string) $constructor_id)),
                    CodeUseGraph::EDGE_OVERRIDE,
                );
            }
        }
    }

    /**
     * Whether the method a class inherits overrides only itself and what it overrides in the parent
     *
     * @param lowercase-string $method_name
     * @psalm-mutation-free
     */
    private static function overridesNothingElse(
        ClassLikeStorage $classlike_storage,
        ClassLikeStorage $parent_storage,
        string $method_name,
        MethodIdentifier $declaring_method_id,
    ): bool {
        $parent_overridden_ids = $parent_storage->overridden_method_ids[$method_name] ?? [];

        foreach ($classlike_storage->overridden_method_ids[$method_name] ?? [] as $fq_class_name => $overridden_id) {
            if ($overridden_id !== $declaring_method_id
                && ($parent_overridden_ids[$fq_class_name] ?? null) !== $overridden_id
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a method is the one its parent has, rather than one the class declares or imports from a trait
     *
     * @param lowercase-string $method_name
     * @psalm-mutation-free
     */
    private static function isInherited(
        ClassLikeStorage $classlike_storage,
        ClassLikeStorage $parent_storage,
        string $method_name,
        MethodIdentifier $declaring_method_id,
    ): bool {
        return ($parent_storage->declaring_method_ids[$method_name] ?? null) === $declaring_method_id
            && ($parent_storage->appearing_method_ids[$method_name] ?? null)
                === ($classlike_storage->appearing_method_ids[$method_name] ?? null);
    }

    /**
     * A class contract binds the subclasses too: what the known subclasses of each class need,
     * apart from what they inherit from it. A subclass with a contract needs what its contract allows.
     *
     * @param array<string, CapabilitySet> $mutable_classes
     * @return array<lowercase-string, CapabilitySet>
     * @psalm-capabilities read-props
     */
    private function getSubclassCapabilities(array $mutable_classes): array
    {
        $subclass_capabilities = [];

        foreach ($this->getProjectClassLikes() as $fq_class_name_lc => $classlike_storage) {
            $capabilities = $classlike_storage->has_mutations_annotation
                ? $classlike_storage->capabilities
                : $mutable_classes[$fq_class_name_lc] ?? Capabilities::NONE;

            foreach ($classlike_storage->parent_classes as $parent_class_lc => $_) {
                $subclass_capabilities[$parent_class_lc]
                    = ($subclass_capabilities[$parent_class_lc] ?? Capabilities::NONE) | $capabilities;
            }
        }

        return $subclass_capabilities;
    }

    /**
     * What a contract of the class must allow whatever its methods do: the contract of its parent
     * class, whose methods it inherits, and the upper bounds of its purity templates, which its
     * subclasses may bind up to.
     *
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    private function getRequiredContractCapabilities(ClassLikeStorage $classlike_storage): int
    {
        $capabilities = Capabilities::NONE;

        if ($classlike_storage->parent_class !== null) {
            try {
                $capabilities |= $this->classlike_storage_provider->get($classlike_storage->parent_class)
                    ->capabilities;
            } catch (InvalidArgumentException) {
                $capabilities |= Capabilities::ALL;
            }
        }

        if ($classlike_storage->is_interface) {
            // an interface is only asked for an annotation, not for a particular one
            return $capabilities;
        }

        foreach ($classlike_storage->template_types ?? [] as $template_type) {
            foreach ($template_type as $bound) {
                if (Capabilities::isPurityArgument($bound)) {
                    $capabilities |= Capabilities::fromType($bound);
                }
            }
        }

        return $capabilities;
    }

    /**
     * Whether every method an interface declares says what it may do, with a purity annotation or by taking its
     * purity from a template: then a class-level contract would only cap its implementers further, and an interface
     * declaring no method (a marker) has nothing to cap.
     *
     * @psalm-mutation-free
     */
    private static function areAllMethodsAnnotated(ClassLikeStorage $storage): bool
    {
        foreach ($storage->methods as $method_storage) {
            if (!$method_storage->has_mutations_annotation && $method_storage->purity_from_templates === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param CapabilitySet $capabilities
     */
    private static function makeImmutable(
        int $capabilities,
        bool $change,
        ClassLikeStorage $storage,
        ClassLike $class_stmt,
        ProjectAnalyzer $project_analyzer,
        string $benefit,
    ): void {
        if ($class_stmt instanceof VirtualNode || $storage->location === null) {
            return;
        }
        if ($storage->is_interface) {
            if (self::areAllMethodsAnnotated($storage)) {
                return;
            }
            IssueBuffer::maybeAdd(
                new MissingInterfaceImmutableAnnotation(
                    $storage->name
                    . ' could be marked with either @psalm-pure, @psalm-immutable, @psalm-capabilities'
                    . ' or @psalm-mutable'
                    . ' ' . $benefit,
                    $storage->location,
                ),
                $storage->suppressed_issues,
            );

            return;
        }

        if ($change) {
            $manipulator = ClassDocblockManipulator::getForClass(
                $project_analyzer,
                $storage->location->file_path,
                $class_stmt,
            );

            $manipulator->setCapabilities($capabilities);
        }

        IssueBuffer::maybeAdd(
            new MissingImmutableAnnotation(
                $storage->name . ' could be marked @' . Capabilities::toClassAnnotation($capabilities)
                    . ' ' . $benefit
                    . ', run with --alter --issues=MissingImmutableAnnotation to fix this',
                $storage->location,
            ),
            $storage->suppressed_issues,
        );
    }

    /**
     * The lines of a member to move; only the member itself where code shares its first or last line
     * (a class declared on one line).
     *
     * @param bool $is_constant whether $stmt_location is a constant item, which excludes `const` and the `;`
     * @return array{0: int, 1: int}
     */
    private function getMovedMemberBounds(CodeLocation $stmt_location, bool $is_constant = false): array
    {
        [$start, $end] = $stmt_location->getSnippetBounds();
        [$selection_start, $selection_end] = $stmt_location->getSelectionBounds();

        $file_contents = ProjectAnalyzer::getInstance()
            ->getCodebase()
            ->getFileContents($stmt_location->file_path);

        if ($is_constant) {
            $selection_start = self::getConstantStatementStart($file_contents, $start, $selection_start);
            $selection_end = self::getConstantStatementEnd($file_contents, $selection_end, $end);
        }

        // a docblock moves with its member
        if ($stmt_location->docblock_start !== null) {
            $selection_start = min($selection_start, $stmt_location->docblock_start);
        }

        $before = substr($file_contents, 0, $selection_start);
        $line_start = (int) strrpos($before, "\n") + 1;

        if (trim(substr($before, $line_start)) !== '') {
            $start = $selection_start;
        }

        $line_end = strpos($file_contents, "\n", $selection_end);
        $after = substr($file_contents, $selection_end, $line_end === false ? null : $line_end - $selection_end);

        // a trailing comment moves with its member
        if (trim($after) !== '' && !preg_match('~^\s*(?://[^\n]*|/\*.*\*/)\s*$~s', $after)) {
            $end = $selection_end;
        }

        return [$start, $end];
    }

    /**
     * The offset of the modifiers or `const` keyword before the constant at $item_start.
     *
     * @psalm-pure
     */
    private static function getConstantStatementStart(string $file_contents, int $line_start, int $item_start): int
    {
        $tokens = token_get_all('<?php ' . substr($file_contents, $line_start, $item_start - $line_start));
        $offset = $line_start - 6;
        $statement_start = $item_start;
        $in_statement = false;

        for ($i = count($tokens) - 1, $text_end = $item_start - $line_start + 6; $i >= 0; $i--) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            $text_end -= strlen($text);

            if ($in_statement && is_array($token) && $token[0] === T_DOC_COMMENT) {
                $statement_start = $offset + $text_end;
                break;
            }

            // an attribute group
            if ($in_statement && $token === ']') {
                for ($depth = 1; $depth > 0 && $i > 0;) {
                    $inner = $tokens[--$i];
                    $text_end -= strlen(is_array($inner) ? $inner[1] : $inner);

                    if ($inner === ']') {
                        $depth++;
                    } elseif ($inner === '[' || (is_array($inner) && $inner[0] === T_ATTRIBUTE)) {
                        $depth--;
                    }
                }
                $statement_start = $offset + $text_end;
                continue;
            }

            if (is_array($token) && self::isTriviaToken($token[0])) {
                continue;
            }

            if (is_array($token)
                && ($token[0] === T_CONST
                    || ($in_statement && in_array($token[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_FINAL], true)))
            ) {
                $in_statement = true;
                $statement_start = $offset + $text_end;
                continue;
            }

            if ($in_statement) {
                break;
            }
        }

        return $statement_start;
    }

    /**
     * The offset after the `;` that ends the constant statement whose item ends at $item_end.
     *
     * @psalm-pure
     */
    private static function getConstantStatementEnd(string $file_contents, int $item_end, int $line_end): int
    {
        $tokens = token_get_all('<?php ' . substr($file_contents, $item_end, $line_end - $item_end));
        $offset = $item_end - 6;

        foreach ($tokens as $token) {
            $offset += strlen(is_array($token) ? $token[1] : $token);

            if ($token === ';') {
                return $offset;
            }
        }

        return $item_end;
    }

    /**
     * Renames a member and moves its statement to the end of the destination class
     *
     * @param bool $is_constant see getMovedMemberBounds()
     */
    private function moveMember(
        CodeLocation $stmt_location,
        CodeLocation $name_location,
        string $new_name,
        CodeLocation $destination_class_location,
        bool $is_constant = false,
    ): CodeMigration {
        [$start, $end] = $this->getMovedMemberBounds($stmt_location, $is_constant);
        [$name_start, $name_end] = $name_location->getSelectionBounds();

        FileManipulationBuffer::add(
            $stmt_location->file_path,
            [new FileManipulation($name_start, $name_end, $new_name)],
        );

        $class_snippet = $destination_class_location->getSnippet();
        $last_line_break = strrpos($class_snippet, "\n");

        return new CodeMigration(
            $stmt_location->file_path,
            $start,
            $end,
            $destination_class_location->file_path,
            $destination_class_location->getSnippetBounds()[0]
                + ($last_line_break === false ? strlen($class_snippet) - 1 : $last_line_break + 1),
        );
    }

    public function moveMethods(Methods $methods, Progress $progress): void
    {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        if (!$codebase->methods_to_move) {
            return;
        }

        $progress->debug('Refactoring methods' . PHP_EOL);

        $code_migrations = [];

        foreach ($codebase->methods_to_move as $source => $destination) {
            $source_parts = explode('::', $source);

            try {
                $source_method_storage = $methods->getStorage(
                    new MethodIdentifier(...$source_parts),
                );
            } catch (InvalidArgumentException) {
                continue;
            }

            [$destination_fq_class_name, $destination_name] = explode('::', $destination);

            try {
                $classlike_storage = $this->classlike_storage_provider->get($destination_fq_class_name);
            } catch (InvalidArgumentException) {
                continue;
            }

            if ($classlike_storage->stmt_location
                && $this->config->isInProjectDirs($classlike_storage->stmt_location->file_path)
                && $source_method_storage->stmt_location
                && $source_method_storage->location
            ) {
                $code_migrations[] = $this->moveMember(
                    $source_method_storage->stmt_location,
                    $source_method_storage->location,
                    $destination_name,
                    $classlike_storage->stmt_location,
                );
            }
        }

        FileManipulationBuffer::addCodeMigrations($code_migrations);
    }

    /**
     * @psalm-pure
     */
    private static function getFinalInsertionPosition(CodeLocation $class_location): int
    {
        $selection = $class_location->getSnippet();
        $snippet_bounds = $class_location->getSnippetBounds();
        $tokenized_selection = str_starts_with(ltrim($selection), '<?php')
            ? $selection
            : '<?php ' . $selection;
        $tokens = token_get_all($tokenized_selection);

        $offset = $tokenized_selection === $selection ? 0 : -6;
        $previous_significant_token = null;
        $previous_significant_offset = null;

        foreach ($tokens as $i => $token) {
            if (is_array($token)) {
                [$token_id, $token_text] = $token;

                if ($token_id === T_CLASS && self::isClassDeclarationToken($tokens, $i)) {
                    if ($previous_significant_token === T_READONLY && $previous_significant_offset !== null) {
                        return $snippet_bounds[0] + $previous_significant_offset;
                    }

                    return $snippet_bounds[0] + $offset;
                }

                if (!self::isTriviaToken($token_id)) {
                    $previous_significant_token = $token_id;
                    $previous_significant_offset = $offset;
                }

                $offset += strlen($token_text);
                continue;
            }

            if ($token !== '{'
                && $token !== '}'
                && $token !== '('
                && $token !== ')'
                && $token !== '['
                && $token !== ']'
            ) {
                $previous_significant_token = $token;
                $previous_significant_offset = $offset;
            }

            $offset += strlen($token);
        }

        return $class_location->getSelectionBounds()[0];
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     * @psalm-pure
     */
    private static function isClassDeclarationToken(array $tokens, int $class_token_offset): bool
    {
        for ($i = $class_token_offset + 1, $c = count($tokens); $i < $c; $i++) {
            $token = $tokens[$i];

            if (is_array($token)) {
                if (self::isTriviaToken($token[0])) {
                    continue;
                }

                return $token[0] === T_STRING;
            }

            return false;
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function isTriviaToken(int $token_id): bool
    {
        return $token_id === T_WHITESPACE
            || $token_id === T_COMMENT
            || $token_id === T_DOC_COMMENT;
    }

    public function moveProperties(Properties $properties, Progress $progress): void
    {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        if (!$codebase->properties_to_move) {
            return;
        }

        $progress->debug('Refactoring properties' . PHP_EOL);

        $code_migrations = [];

        foreach ($codebase->properties_to_move as $source => $destination) {
            try {
                $source_property_storage = $properties->getStorage($source);
            } catch (InvalidArgumentException) {
                continue;
            }

            [$source_fq_class_name] = explode('::$', $source);
            [$destination_fq_class_name, $destination_name] = explode('::$', $destination);

            $destination_classlike_storage = $this->classlike_storage_provider->get($destination_fq_class_name);

            if ($destination_classlike_storage->stmt_location
                && $this->config->isInProjectDirs($destination_classlike_storage->stmt_location->file_path)
                && $source_property_storage->stmt_location
                && $source_property_storage->location
            ) {
                if ($source_property_storage->type
                    && $source_property_storage->type_location
                    && $source_property_storage->type_location !== $source_property_storage->signature_type_location
                ) {
                    $source_classlike_storage = $this->classlike_storage_provider->get($source_fq_class_name);
                    $bounds = $source_property_storage->type_location->getSelectionBounds();

                    $replace_type = TypeExpander::expandUnion(
                        $codebase,
                        $source_property_storage->type,
                        $source_classlike_storage->name,
                        $source_classlike_storage->name,
                        $source_classlike_storage->parent_class,
                    );

                    $this->airliftClassDefinedDocblockType(
                        $replace_type,
                        $destination_fq_class_name,
                        $source_property_storage->stmt_location->file_path,
                        $bounds[0],
                        $bounds[1],
                    );
                }

                $code_migrations[] = $this->moveMember(
                    $source_property_storage->stmt_location,
                    $source_property_storage->location,
                    '$' . $destination_name,
                    $destination_classlike_storage->stmt_location,
                );
            }
        }

        FileManipulationBuffer::addCodeMigrations($code_migrations);
    }

    public function moveClassConstants(Progress $progress): void
    {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        if (!$codebase->class_constants_to_move) {
            return;
        }

        $progress->debug('Refactoring constants' . PHP_EOL);

        $code_migrations = [];

        foreach ($codebase->class_constants_to_move as $source => $destination) {
            [$source_fq_class_name, $source_const_name] = explode('::', $source);
            [$destination_fq_class_name, $destination_name] = explode('::', $destination);

            $source_classlike_storage = $this->classlike_storage_provider->get($source_fq_class_name);
            $destination_classlike_storage = $this->classlike_storage_provider->get($destination_fq_class_name);

            $constant_storage = $source_classlike_storage->constants[$source_const_name];

            $source_const_stmt_location = $constant_storage->stmt_location;
            $source_const_location = $constant_storage->location;

            if (!$source_const_location || !$source_const_stmt_location) {
                continue;
            }

            if ($destination_classlike_storage->stmt_location
                && $this->config->isInProjectDirs($destination_classlike_storage->stmt_location->file_path)
            ) {
                $code_migrations[] = $this->moveMember(
                    $source_const_stmt_location,
                    $source_const_location,
                    $destination_name,
                    $destination_classlike_storage->stmt_location,
                    true,
                );
            }
        }

        FileManipulationBuffer::addCodeMigrations($code_migrations);
    }

    /**
     * The class and the method whose code $source is: the code of an anonymous class, or of a closure bound to an
     * object of one, moves with the code it is written in
     *
     * @param lowercase-string&non-falsy-string|null $calling_method_id
     * @return array{?string, lowercase-string&non-falsy-string|null}
     */
    public function getCodeAroundAnonymousClasses(StatementsSource $source, ?string $calling_method_id): array
    {
        $fq_class_name = $source->getFQCLN();

        if ($fq_class_name === null || !$this->isAnonymous($fq_class_name)) {
            return [$fq_class_name, $calling_method_id];
        }

        for ($outer = $source; $outer->getSource() !== $outer; $outer = $outer->getSource()) {
            if ($outer instanceof ClassLikeAnalyzer) {
                $outer_fq_class_name = $outer->getFQCLN();

                if (!$this->isAnonymous($outer_fq_class_name)) {
                    return [$outer_fq_class_name, $calling_method_id];
                }

                // the method that counts is the one around the anonymous class
                $calling_method_id = null;
            } elseif ($outer instanceof MethodAnalyzer && $calling_method_id === null) {
                $calling_method_id = strtolower((string) $outer->getMethodId());
            }
        }

        return [null, $calling_method_id];
    }

    /**
     * @psalm-capabilities read-props
     */
    private function isAnonymous(string $fq_class_name): bool
    {
        return $this->classlike_storage_provider->has($fq_class_name)
            && $this->classlike_storage_provider->get($fq_class_name)->anonymous;
    }

    public function handleClassLikeReferenceInMigration(
        Codebase $codebase,
        StatementsSource $source,
        PhpParser\Node $class_name_node,
        string $fq_class_name,
        ?Context $context,
        bool $force_change = false,
        bool $was_self = false,
    ): bool {
        // an anonymous class has no name to write, only `self` and `static`
        if ($class_name_node instanceof VirtualNode || $this->isAnonymous($fq_class_name)) {
            return false;
        }
        [$calling_fq_class_name, $calling_method_id] = $this->getCodeAroundAnonymousClasses(
            $source,
            $context?->calling_method_id,
        );
        $anonymous_class = $calling_fq_class_name === $source->getFQCLN() ? null : $source->getFQCLN();
        $file_path = $source->getFilePath();
        $start = (int) $class_name_node->getAttribute('startFilePos');
        $end = (int) $class_name_node->getAttribute('endFilePos') + 1;

        // if we're inside a moved class static method
        if ($codebase->methods_to_move
            && $calling_fq_class_name
            && $calling_method_id
            && isset($codebase->methods_to_move[$calling_method_id])
        ) {
            $destination_class = explode('::', $codebase->methods_to_move[$calling_method_id])[0];

            $intended_fq_class_name = strtolower($calling_fq_class_name) === strtolower($fq_class_name)
                && isset($codebase->classes_to_move[strtolower($calling_fq_class_name)])
                ? $destination_class
                : $fq_class_name;

            $this->airliftClassLikeReference(
                $intended_fq_class_name,
                $destination_class,
                $file_path,
                $start,
                $end,
                $class_name_node instanceof PhpParser\Node\Scalar\MagicConst\Class_,
                $was_self,
                $anonymous_class,
            );

            return true;
        }

        // if we're outside a moved class, but we're changing all references to a class
        if (isset($codebase->class_transforms[strtolower($fq_class_name)])) {
            $new_fq_class_name = $codebase->class_transforms[strtolower($fq_class_name)];

            if ($class_name_node instanceof PhpParser\Node\Identifier) {
                $replacement = self::getShortName($new_fq_class_name);
            } else {
                [$source_namespace, $uses_flipped, $migrated_source_fqcln] = self::getMigratedNames(
                    $codebase,
                    $source,
                    $calling_fq_class_name,
                );

                $replacement = Type::getStringFromFQCLN(
                    $new_fq_class_name,
                    $source_namespace,
                    $uses_flipped,
                    $anonymous_class ?? $migrated_source_fqcln,
                    $was_self,
                ) . ($class_name_node instanceof PhpParser\Node\Scalar\MagicConst\Class_ ? '::class' : '');
            }

            FileManipulationBuffer::add($file_path, [new FileManipulation($start, $end, $replacement)]);

            return true;
        }

        // if we're inside a moved class (could be a method, could be a property/class const default)
        if ($codebase->classes_to_move
            && $calling_fq_class_name
            && isset($codebase->classes_to_move[strtolower($calling_fq_class_name)])
        ) {
            $destination_class = $codebase->classes_to_move[strtolower($calling_fq_class_name)];

            if ($class_name_node instanceof PhpParser\Node\Identifier) {
                FileManipulationBuffer::add(
                    $file_path,
                    [new FileManipulation($start, $end, self::getShortName($destination_class))],
                );
            } else {
                $this->airliftClassLikeReference(
                    strtolower($calling_fq_class_name) === strtolower($fq_class_name)
                        ? $destination_class
                        : $fq_class_name,
                    $destination_class,
                    $file_path,
                    $start,
                    $end,
                    $class_name_node instanceof PhpParser\Node\Scalar\MagicConst\Class_,
                    false,
                    $anonymous_class,
                );
            }

            return true;
        }

        if ($force_change) {
            if ($calling_fq_class_name) {
                $this->airliftClassLikeReference(
                    $fq_class_name,
                    $calling_fq_class_name,
                    $file_path,
                    $start,
                    $end,
                );
            } else {
                FileManipulationBuffer::add($file_path, [new FileManipulation(
                    $start,
                    $end,
                    Type::getStringFromFQCLN(
                        $fq_class_name,
                        $source->getNamespace(),
                        $source->getAliasedClassesFlipped(),
                        null,
                    ),
                )]);
            }

            return true;
        }

        return false;
    }

    public function handleNativeTypeInMigration(
        Codebase $codebase,
        StatementsSource $source,
        PhpParser\Node\ComplexType|PhpParser\Node\Identifier|PhpParser\Node\Name|null $type,
        Context $context,
    ): void {
        if ($type instanceof PhpParser\Node\NullableType) {
            $this->handleNativeTypeInMigration($codebase, $source, $type->type, $context);
        } elseif ($type instanceof PhpParser\Node\UnionType || $type instanceof PhpParser\Node\IntersectionType) {
            foreach ($type->types as $inner_type) {
                $this->handleNativeTypeInMigration($codebase, $source, $inner_type, $context);
            }
        } elseif ($type instanceof PhpParser\Node\Name) {
            // self and parent keep their meaning, unless their method goes to another class
            if ($type->toLowerString() === 'static'
                || ($type->isSpecialClassName()
                    && !isset($codebase->methods_to_move[$context->calling_method_id ?? '']))
            ) {
                return;
            }

            $resolved_name = ClassLikeAnalyzer::getFQCLNFromNameObject($type, $source->getAliases());

            if ($resolved_name === 'self' && $context->self !== null) {
                $resolved_name = $context->self;
            } elseif ($resolved_name === 'parent') {
                $resolved_name = $source->getParentFQCLN() ?? $resolved_name;
            }

            $this->handleClassLikeReferenceInMigration(
                $codebase,
                $source,
                $type,
                $resolved_name,
                $context,
                false,
                true,
            );
        }
    }

    /**
     * The namespace of $source, its `use` names and its class $fq_class_name once the classes are renamed
     *
     * @return array{?string, array<lowercase-string, string>, ?string}
     */
    public static function getMigratedNames(
        Codebase $codebase,
        StatementsSource $source,
        ?string $fq_class_name,
    ): array {
        $namespace = $source->getNamespace();
        $migrated_fq_class_name = $fq_class_name === null
            ? null
            : $codebase->class_transforms[strtolower($fq_class_name)] ?? $fq_class_name;

        if ($migrated_fq_class_name !== null && $migrated_fq_class_name !== $fq_class_name) {
            $namespace = implode('\\', explode('\\', $migrated_fq_class_name, -1));
        }

        $uses_flipped = $source->getAliasedClassesFlipped();

        foreach ($source->getAliasedClassesFlippedReplaceable() as $old_fq_class_name => $alias) {
            $new_fq_class_name = $codebase->class_transforms[$old_fq_class_name] ?? null;

            if ($new_fq_class_name !== null) {
                unset($uses_flipped[$old_fq_class_name]);
                $uses_flipped[strtolower($new_fq_class_name)] = $alias;
            }
        }

        return [$namespace, $uses_flipped, $migrated_fq_class_name];
    }

    /**
     * @psalm-pure
     */
    public static function getShortName(string $fq_class_name): string
    {
        return substr($fq_class_name, (int) strrpos('\\' . $fq_class_name, '\\'));
    }

    /**
     * @param lowercase-string&non-falsy-string|null $calling_method_id
     */
    public function handleDocblockTypeInMigration(
        Codebase $codebase,
        StatementsSource $source,
        Union $type,
        CodeLocation $type_location,
        ?string $calling_method_id,
    ): void {
        [$calling_fq_class_name, $calling_method_id] = $this->getCodeAroundAnonymousClasses(
            $source,
            $calling_method_id,
        );
        $anonymous_class = $calling_fq_class_name === $source->getFQCLN() ? null : $source->getFQCLN();
        $fq_class_name_lc = strtolower($calling_fq_class_name ?? '');

        $moved_type = false;

        // if we're inside a moved class static method
        if ($codebase->methods_to_move
            && $calling_fq_class_name
            && $calling_method_id
            && isset($codebase->methods_to_move[$calling_method_id])
        ) {
            $bounds = $type_location->getSelectionBounds();

            $destination_class = explode('::', $codebase->methods_to_move[$calling_method_id])[0];

            $this->airliftClassDefinedDocblockType(
                $type,
                $destination_class,
                $source->getFilePath(),
                $bounds[0],
                $bounds[1],
                $anonymous_class,
            );

            $moved_type = true;
        }

        // if we're outside a moved class, but we're changing all references to a class
        if (!$moved_type && $codebase->class_transforms) {
            [$source_namespace, $uses_flipped, $migrated_source_fqcln] = self::getMigratedNames(
                $codebase,
                $source,
                $calling_fq_class_name,
            );

            foreach ($codebase->class_transforms as $old_fq_class_name => $new_fq_class_name) {
                if ($type->containsClassLike($old_fq_class_name)) {
                    $type = $type->replaceClassLike(
                        $old_fq_class_name,
                        $new_fq_class_name,
                    );

                    $bounds = $type_location->getSelectionBounds();

                    FileManipulationBuffer::add($source->getFilePath(), [new FileManipulation(
                        $bounds[0],
                        $bounds[1],
                        $type->toNamespacedString(
                            $source_namespace,
                            $uses_flipped,
                            $anonymous_class ?? $migrated_source_fqcln,
                            false,
                        ),
                    )]);

                    $moved_type = true;
                }
            }
        }

        // if we're inside a moved class (could be a method, could be a property/class const default)
        if (!$moved_type
            && $codebase->classes_to_move
            && $calling_fq_class_name
            && isset($codebase->classes_to_move[$fq_class_name_lc])
        ) {
            $bounds = $type_location->getSelectionBounds();

            $destination_class = $codebase->classes_to_move[$fq_class_name_lc];

            if ($type->containsClassLike($fq_class_name_lc)) {
                $type = $type->replaceClassLike(
                    $fq_class_name_lc,
                    $destination_class,
                );
            }

            $this->airliftClassDefinedDocblockType(
                $type,
                $destination_class,
                $source->getFilePath(),
                $bounds[0],
                $bounds[1],
                $anonymous_class,
            );
        }
    }

    /**
     * Migrates the bounds and the defaults of the templates a docblock declares, as `Foo` and `Bar` in
     * `@template T of Foo = Bar`
     *
     * @param lowercase-string&non-falsy-string|null $calling_method_id
     */
    public function handleTemplatesInMigration(
        Codebase $codebase,
        StatementsSource $source,
        ?PhpParser\Comment\Doc $docblock,
        ?string $calling_method_id,
    ): void {
        if ($docblock === null) {
            return;
        }

        $tags = DocComment::parsePreservingLength($docblock, true)->combined_tags;

        foreach (['template', 'template-covariant', 'template-contravariant'] as $tag) {
            foreach ($tags[$tag] ?? [] as $offset => $_) {
                $declaration = substr($docblock->getText(), $offset - $docblock->getStartFilePos(), -strlen('*/'));

                try {
                    foreach (TemplateTagParser::getWrittenTypes($declaration) as $type_offset => $type) {
                        $this->handleDocblockTypeInMigration(
                            $codebase,
                            $source,
                            self::getWrittenType($codebase, $source, $type),
                            new DocblockTypeLocation(
                                $source,
                                $offset + $type_offset,
                                $offset + $type_offset + strlen($type),
                                DocblockParser::getTagLineNumber($docblock, $offset),
                            ),
                            $calling_method_id,
                        );
                    }
                } catch (DocblockParseException | TypeParseTreeException) {
                    // the scanner reports an invalid type
                }
            }
        }
    }

    /**
     * Migrates the types of the properties a docblock declares, as `Foo` and `Bar` in
     * `@property Foo $foo` and `@property-read Bar $bar`
     *
     * @param lowercase-string&non-falsy-string|null $calling_method_id
     */
    public function handlePropertiesInMigration(
        Codebase $codebase,
        StatementsSource $source,
        ?PhpParser\Comment\Doc $docblock,
        ?string $calling_method_id,
    ): void {
        if ($docblock === null) {
            return;
        }

        $tags = DocComment::parsePreservingLength($docblock, true)->tags;

        foreach (['', 'psalm-'] as $prefix) {
            foreach (['property', 'property-read', 'property-write'] as $tag) {
                foreach ($tags[$prefix . $tag] ?? [] as $offset => $line) {
                    try {
                        $property = CommentAnalyzer::parseVariableDocLine($line, false);
                        if ($property === null || $property === false) {
                            continue;
                        }

                        $this->handleDocblockTypeInMigration(
                            $codebase,
                            $source,
                            self::getWrittenType($codebase, $source, $property['type']),
                            new DocblockTypeLocation(
                                $source,
                                $offset,
                                $offset + $property['type_length'],
                                DocblockParser::getTagLineNumber($docblock, $offset),
                            ),
                            $calling_method_id,
                        );
                    } catch (DocblockParseException | TypeParseTreeException) {
                        // the scanner reports an invalid type
                    }
                }
            }
        }
    }

    /**
     * @throws TypeParseTreeException
     */
    private static function getWrittenType(Codebase $codebase, StatementsSource $source, string $type): Union
    {
        $template_types = $source->getTemplateTypeMap() ?? [];

        // a type alias is no class and keeps its name, as a template does
        foreach ($codebase->file_storage_provider->get($source->getFilePath())->type_aliases as $name => $_) {
            $template_types[$name] ??= ['type-alias' => Type::getMixed()];
        }

        return TypeParser::parseTokens(
            TypeTokenizer::getFullyQualifiedTokens(
                CommentAnalyzer::sanitizeDocblockType($type),
                $source->getAliases(),
                $template_types,
                null,
                $source->getFQCLN(),
                $source->getParentFQCLN(),
            ),
            null,
            $template_types,
            from_docblock: true,
        );
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public function airliftClassLikeReference(
        string $fq_class_name,
        string $destination_fq_class_name,
        string $source_file_path,
        int $source_start,
        int $source_end,
        bool $add_class_constant = false,
        bool $allow_self = false,
        ?string $this_class = null,
    ): void {
        $destination_class_storage = $this->classlike_storage_provider->get($destination_fq_class_name);

        if (!$destination_class_storage->aliases) {
            throw new UnexpectedValueException('Aliases should not be null');
        }

        FileManipulationBuffer::add($source_file_path, [new FileManipulation(
            $source_start,
            $source_end,
            Type::getStringFromFQCLN(
                $fq_class_name,
                $destination_class_storage->aliases->namespace,
                $destination_class_storage->aliases->uses_flipped,
                $this_class ?? $destination_class_storage->name,
                $allow_self,
            ) . ($add_class_constant ? '::class' : ''),
        )]);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public function airliftClassDefinedDocblockType(
        Union $type,
        string $destination_fq_class_name,
        string $source_file_path,
        int $source_start,
        int $source_end,
        ?string $this_class = null,
    ): void {
        $destination_class_storage = $this->classlike_storage_provider->get($destination_fq_class_name);

        if (!$destination_class_storage->aliases) {
            throw new UnexpectedValueException('Aliases should not be null');
        }

        FileManipulationBuffer::add($source_file_path, [new FileManipulation(
            $source_start,
            $source_end,
            $type->toNamespacedString(
                $destination_class_storage->aliases->namespace,
                $destination_class_storage->aliases->uses_flipped,
                $this_class ?? $destination_class_storage->name,
                false,
            ),
        )]);
    }

    /**
     * @return array<string, ClassConstantStorage>
     * @psalm-mutation-free
     */
    public function getConstantsForClass(string $class_name): array
    {
        $storage = $this->classlike_storage_provider->get(strtolower($class_name));

        return array_filter(
            $storage->constants,
            static fn(ClassConstantStorage $constant): bool => $constant->type !== null,
        );
    }

    /**
     * @param ReflectionProperty::IS_PUBLIC|ReflectionProperty::IS_PROTECTED|ReflectionProperty::IS_PRIVATE $visibility
     */
    public function getClassConstantType(
        string $class_name,
        string $constant_name,
        int $visibility,
        ?StatementsAnalyzer $statements_analyzer = null,
        array $visited_constant_ids = [],
        bool $late_static_binding = false,
        bool $in_value_of_context = false,
    ): ?Union {
        $class_name = $this->getUnAliasedNameLc($class_name);

        if (!$this->classlike_storage_provider->has($class_name)) {
            return null;
        }

        $storage = $this->classlike_storage_provider->get($class_name);

        $enum_types = null;

        if ($storage->is_enum) {
            $enum_types = $this->getEnumType(
                $storage,
                $constant_name,
            );

            if ($in_value_of_context && $enum_types !== null) {
                return $enum_types;
            }
        }

        $constant_types = $this->getConstantType(
            $storage,
            $constant_name,
            $visibility,
            $statements_analyzer,
            $visited_constant_ids,
            $late_static_binding,
        );

        $types = [];
        if ($enum_types !== null) {
            $types = array_merge($types, $enum_types->getAtomicTypes());
        }

        if ($constant_types !== null) {
            $types = array_merge($types, $constant_types->getAtomicTypes());
        }

        if ($types === []) {
            return null;
        }

        // a constant that may be a float from an overflow stays one where it is fetched
        return new Union($types, ['from_calculation' => $constant_types->from_calculation ?? false]);
    }

    /**
     * Collect dynamic call sites and their possible method targets without
     * adding them as definite uses to the code-use graph. A target can only
     * be reached if both the call site and receiver class are reachable.
     *
     * The public methods are the same for all the code calling a name: they are
     * stored once, under a node for this name that each call site leads to.
     *
     * @param array<string, array<string, bool>> $mixed_member_names
     * @param array<string, mixed>|null $method_nodes the only targets to collect calls of, if not all
     * @return array<string, array<string, array<string, true>>>
     * @psalm-capabilities read-props
     */
    public function getPotentialDynamicMethodCalls(array $mixed_member_names, ?array $method_nodes = null): array
    {
        if ($mixed_member_names === []) {
            return [];
        }

        $potential_calls = [];
        $reaching_names = [];
        $code_use_graph = $this->file_reference_provider->code_use_graph;

        foreach ($this->getProjectClassLikes() as $fq_class_name_lc => $class_storage) {
            if ($class_storage->is_trait) {
                continue;
            }

            $class_node = CodeUseGraph::classNode($fq_class_name_lc);
            $class_names = array_intersect_key([$fq_class_name_lc . '::' => true], $mixed_member_names);
            $inherited_names = self::getDynamicNames($class_storage, $fq_class_name_lc, $mixed_member_names);

            // A class using its parent makes the calls collected for the parent possible once it is reached.
            $parent_storage = $this->getProjectParent($class_storage, $fq_class_name_lc);
            $added_names = [];

            if ($parent_storage !== null) {
                $parent_class_lc = strtolower($parent_storage->name);

                if ($code_use_graph->hasUse($class_node, CodeUseGraph::classNode($parent_class_lc))) {
                    $added_names = array_diff_key(
                        $inherited_names,
                        self::getDynamicNames($parent_storage, $parent_class_lc, $mixed_member_names),
                    );
                } else {
                    $parent_storage = null;
                }
            }

            foreach ($class_storage->appearing_method_ids as $method_name => $appearing_method_id) {
                $method_names = isset($mixed_member_names[$method_name]) ? [$method_name => true] : [];
                if ($inherited_names === [] && $method_names === []) {
                    continue;
                }

                if (isset($class_storage->methods[$method_name])) {
                    $method_id = $appearing_method_id;
                    $method_storage = $class_storage->methods[$method_name];
                } else {
                    // An appearing method may have no declaring ID. Fall back to
                    // its appearing owner, and ignore it if no storage exists.
                    $method_id = $class_storage->declaring_method_ids[$method_name] ?? $appearing_method_id;
                    try {
                        $declaring_storage = $this->classlike_storage_provider->get($method_id->fq_class_name);
                    } catch (InvalidArgumentException) {
                        continue;
                    }
                    $method_storage = $declaring_storage->methods[$method_id->method_name] ?? null;
                    if ($method_storage === null) {
                        continue;
                    }
                }

                // Trait adaptations can change the actual visibility of an
                // imported method without modifying its declaring storage.
                $visibility = $class_storage->trait_visibility_map[$method_name]
                    ?? $method_storage->visibility;

                if ($visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                    $names = $method_names + $class_names;
                } elseif ($parent_storage !== null
                    && self::isInherited($class_storage, $parent_storage, $method_name, $method_id)
                    // a method named like its class is a constructor, though the ids stay those of the inherited one
                    && !isset($class_storage->methods[$method_name])
                    && ($parent_storage->methods[$method_name] ?? $method_storage) === $method_storage
                    && ($parent_storage->trait_visibility_map[$method_name] ?? null)
                        === ($class_storage->trait_visibility_map[$method_name] ?? null)
                ) {
                    $names = $added_names;
                } else {
                    $names = $method_names + $inherited_names;
                }

                if ($names === []) {
                    continue;
                }

                $method_node = CodeUseGraph::functionLikeNode(strtolower((string) $method_id));
                if ($method_nodes !== null && !array_key_exists($method_node, $method_nodes)) {
                    continue;
                }

                if ($visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC) {
                    foreach ($names as $name => $_) {
                        $potential_calls[CodeUseGraph::dynamicNameNode($name)][$class_node][$method_node] = true;
                        $reaching_names[$name] = true;
                    }

                    continue;
                }

                $references = [];
                foreach ($names as $name => $_) {
                    $references += $mixed_member_names[$name];
                }

                foreach ($references as $reference => $_) {
                    $is_method_caller = str_contains($reference, '::');

                    // A call from outside the class cannot invoke its private methods.
                    if ($visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                        && (!$is_method_caller
                            || (!str_starts_with(strtolower($reference), $fq_class_name_lc . '::')
                                && !str_starts_with(
                                    strtolower($reference),
                                    strtolower($method_id->fq_class_name) . '::',
                                )))
                    ) {
                        continue;
                    }

                    // Protected methods require a caller in the same inheritance
                    // hierarchy as the method's appearing owner. Having a method
                    // context alone is not sufficient to access them.
                    if ($visibility === ClassLikeAnalyzer::VISIBILITY_PROTECTED) {
                        if (!$is_method_caller) {
                            continue;
                        }

                        $caller_class_lc = strtolower(explode('::', $reference, 2)[0]);
                        $owner_class_lc = strtolower($appearing_method_id->fq_class_name);
                        if ($caller_class_lc !== $owner_class_lc) {
                            try {
                                $caller_storage = $this->classlike_storage_provider->get($caller_class_lc);
                                $owner_storage = $this->classlike_storage_provider->get($owner_class_lc);
                            } catch (InvalidArgumentException) {
                                continue;
                            }

                            if (!isset($caller_storage->parent_classes[$owner_class_lc])
                                && !isset($owner_storage->parent_classes[$caller_class_lc])
                            ) {
                                continue;
                            }
                        }
                    }

                    $potential_calls[self::getDynamicCallerNode($reference)][$class_node][$method_node] = true;
                }
            }
        }

        foreach ($reaching_names as $name => $_) {
            $name_node = CodeUseGraph::dynamicNameNode($name);

            foreach ($mixed_member_names[$name] as $reference => $_true) {
                // the node of a name has no class to wait for: PUBLIC_API is always reached
                $potential_calls[self::getDynamicCallerNode($reference)][CodeUseGraph::PUBLIC_API][$name_node] = true;
            }
        }

        return $potential_calls;
    }

    /**
     * Non-method references are file-level calls (or free functions, which are roots for unused-code analysis).
     * `A::` is a class that isn't analysed.
     *
     * @psalm-pure
     */
    private static function getDynamicCallerNode(string $reference): string
    {
        return match (true) {
            !str_contains($reference, '::') => CodeUseGraph::PUBLIC_API,
            str_ends_with($reference, '::') => CodeUseGraph::classNode(strtolower(substr($reference, 0, -2))),
            default => CodeUseGraph::functionLikeNode(strtolower($reference)),
        };
    }

    /**
     * The names, in $mixed_member_names, of the calls by a dynamic name of a method of the class or of a class-like it
     * inherits from
     *
     * @param lowercase-string $fq_class_name_lc
     * @param array<string, array<string, bool>> $mixed_member_names
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private static function getDynamicNames(
        ClassLikeStorage $class_storage,
        string $fq_class_name_lc,
        array $mixed_member_names,
    ): array {
        $names = [$fq_class_name_lc . '::' => true];

        foreach ($class_storage->parent_classes as $parent_class) {
            $names[strtolower($parent_class) . '::'] = true;
        }

        foreach ($class_storage->class_implements as $interface_name_lc => $_) {
            $names[$interface_name_lc . '::'] = true;
        }

        return array_intersect_key($names, $mixed_member_names);
    }

    /**
     * The methods appearing in $classlike_storage, under their name, with the id and storage of the method that
     * declares them and the storage of its class-like
     *
     * @return Generator<lowercase-string, array{MethodIdentifier, MethodStorage, ClassLikeStorage}, mixed, void>
     * @psalm-capabilities read-props
     */
    private function getOwnMethods(ClassLikeStorage $classlike_storage): Generator
    {
        foreach ($classlike_storage->appearing_method_ids as $method_name => $appearing_method_id) {
            if ($appearing_method_id->fq_class_name !== $classlike_storage->name) {
                continue;
            }

            if (isset($classlike_storage->methods[$method_name])) {
                yield $method_name => [
                    $appearing_method_id,
                    $classlike_storage->methods[$method_name],
                    $classlike_storage,
                ];

                continue;
            }

            $declaring_method_id = $classlike_storage->declaring_method_ids[$method_name];

            try {
                $declaring_classlike_storage = $this->classlike_storage_provider->get(
                    $declaring_method_id->fq_class_name,
                );
            } catch (InvalidArgumentException) {
                continue;
            }

            yield $method_name => [
                $declaring_method_id,
                $declaring_classlike_storage->methods[$declaring_method_id->method_name],
                $declaring_classlike_storage,
            ];
        }
    }

    /**
     * @param array<string, true> $dynamic_entry_nodes methods that may be called with a dynamic name
     * @return list<UnusedMember>
     */
    private function checkMethodReferences(
        ClassLikeStorage $classlike_storage,
        Methods $methods,
        array $dynamic_entry_nodes,
    ): array {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();
        $unused_members = [];

        foreach ($this->getOwnMethods($classlike_storage) as $method_name => $own_method) {
            [$method_id, $method_storage, $declaring_classlike_storage] = $own_method;
            $visibility = self::getWidestVisibility($classlike_storage, $method_name, $method_storage);

            if ($method_storage->public_api
                || $this->isPublicApiMember($classlike_storage, $visibility, $method_storage->internal)
            ) {
                continue;
            }

            if ($method_storage->location
                && !$project_analyzer->canReportIssues($method_storage->location->file_path)
                && !$codebase->analyzer->canReportIssues($method_storage->location->file_path)
            ) {
                continue;
            }

            $method_node = CodeUseGraph::functionLikeNode(strtolower((string) $method_id));
            $method_referenced = $codebase->code_use_graph->isUsed($method_node);

            if (!$method_referenced && $codebase->code_use_graph->isPossiblyUsed($method_node)) {
                // There is no weaker form of UnusedMethod to report a private
                // method that a dynamic call or a possibly used method may call.
                if ($visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                    continue;
                }

                // A method called by a possibly used method is as used as its
                // caller, but a dynamic entry point keeps its PossiblyUnusedMethod,
                // even when the methods of a recursive group call each other.
                if (!isset($dynamic_entry_nodes[$method_node])
                    && $codebase->code_use_graph->getPossiblyUsedReferencingNodes($method_node) !== []
                ) {
                    continue;
                }
            }

            // a private method that the code of its class may call is possibly used, see above
            if (!$method_referenced
                && $visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
                && UnanalyzedCodeReferences::mayUse(
                    $codebase,
                    $classlike_storage,
                    $method_name,
                    $visibility,
                )
            ) {
                continue;
            }

            if (!$method_referenced
                && $method_storage->location
            ) {
                $method_id = $classlike_storage->name . '::' . $method_storage->cased_name;

                if ($visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                    $has_parent_references = false;

                    if ($codebase->classImplements($classlike_storage->name, 'Serializable')
                        && ($method_name === 'serialize' || $method_name === 'unserialize')
                    ) {
                        continue;
                    }

                    if ($codebase->classImplements($classlike_storage->name, 'JsonSerializable')
                        && ($method_name === 'jsonserialize')
                    ) {
                        continue;
                    }

                    $has_variable_calls = $codebase->analyzer->hasMixedMemberName($method_name)
                        || self::hasVariableMemberAccess($codebase, $classlike_storage, '::');

                    if (isset($classlike_storage->overridden_method_ids[$method_name])) {
                        foreach ($classlike_storage->overridden_method_ids[$method_name] as $parent_method_id) {
                            $parent_method_storage = $methods->getStorage($parent_method_id);

                            if ($parent_method_storage->location
                                && !$project_analyzer->canReportIssues($parent_method_storage->location->file_path)
                            ) {
                                // here we just don’t know
                                $has_parent_references = true;
                                break;
                            }

                            $parent_method_referenced = $codebase->code_use_graph->isUsed(
                                CodeUseGraph::functionLikeNode(strtolower((string) $parent_method_id)),
                            );

                            if (!$parent_method_storage->abstract || $parent_method_referenced) {
                                $has_parent_references = true;
                                break;
                            }
                        }
                    }

                    foreach ($classlike_storage->class_implements as $fq_interface_name_lc => $_) {
                        try {
                            $interface_storage = $this->classlike_storage_provider->get($fq_interface_name_lc);
                        } catch (InvalidArgumentException) {
                            continue;
                        }

                        if (isset($interface_storage->methods[$method_name])) {
                            $interface_method_referenced = $codebase->code_use_graph->isUsed(
                                CodeUseGraph::functionLikeNode($fq_interface_name_lc . '::' . $method_name),
                            );

                            if ($interface_method_referenced) {
                                $has_parent_references = true;
                            }
                        }
                    }

                    if (!$has_parent_references) {
                        $issue = new PossiblyUnusedMethod(
                            'Cannot find ' . ($has_variable_calls ? 'explicit' : 'any')
                                . ' calls to method ' . $method_id
                                . ($has_variable_calls ? ' (but did find some potential callers)' : ''),
                            $method_storage->location,
                            $method_id,
                        );

                        // psalter never removes a constructor: it may initialize properties, or restrict `new`
                        $unused_members[] = self::getUnusedMember(
                            $method_node,
                            $issue,
                            $method_storage->suppressed_issues,
                            $method_storage->stmt_location,
                            !$declaring_classlike_storage->is_trait
                                && !$has_variable_calls
                                && $method_name !== '__construct',
                            'PossiblyUnusedMethod',
                        );
                    }
                } elseif ($method_name === '__construct'
                    && $method_storage->has_empty_body
                    && !$method_storage->params
                ) {
                    // a private constructor that does nothing is there to forbid `new`: removing it changes the class
                } elseif (!isset($classlike_storage->declaring_method_ids['__call'])) {
                    $has_variable_calls = $codebase->analyzer->hasMixedMemberName(
                        strtolower($classlike_storage->name . '::'),
                    ) || $codebase->analyzer->hasMixedMemberName($method_name);

                    $message = 'Cannot find ' . ($has_variable_calls ? 'explicit' : 'any')
                        . ' calls to private ' . ($method_name === '__construct' ? 'constructor' : 'method')
                        . ' ' . $method_id
                        . ($has_variable_calls ? ' (but did find some potential callers)' : '');
                    $issue = $method_name === '__construct'
                        ? new UnusedConstructor($message, $method_storage->location, $method_id)
                        : new UnusedMethod($message, $method_storage->location, $method_id);

                    // psalter never removes a private constructor: without it `new` works outside the class
                    $unused_members[] = self::getUnusedMember(
                        $method_node,
                        $issue,
                        $method_storage->suppressed_issues,
                        $method_storage->stmt_location,
                        !$declaring_classlike_storage->is_trait
                            && !$has_variable_calls
                            && $method_name !== '__construct',
                        'UnusedMethod',
                    );
                }
            } else {
                // methods only reached through an overridden parent or interface method
                // are called by code that doesn't know about them, so their return value
                // is only checked when they're called directly
                $directly_referenced = $codebase->code_use_graph->getUsedReferencingNodes(
                    $method_node,
                    CodeUseGraph::EDGE_USE,
                ) !== [];

                if ($directly_referenced
                    && $method_storage->return_type
                    && $method_storage->return_type_location
                    && !$method_storage->return_type->isVoid()
                    && !$method_storage->return_type->isNever()
                    && $method_id->method_name !== '__tostring'
                    && ($method_storage->is_static
                        || !($method_storage->probably_fluent
                            || ReturnAnalyzer::mustReturnThis($codebase, $method_storage, $method_id)))
                ) {
                    $method_return_referenced = $codebase->code_use_graph->isUsed(
                        CodeUseGraph::functionLikeReturnNode(strtolower((string) $method_id)),
                    ) || UnanalyzedCodeReferences::mayUse(
                        $codebase,
                        $classlike_storage,
                        $method_id->method_name,
                        $visibility,
                    );

                    if (!$method_return_referenced) {
                        $unused_members[] = [
                            $visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                                ? new UnusedReturnValue(
                                    'The return value for this private method is never used',
                                    $method_storage->return_type_location,
                                )
                                : new PossiblyUnusedReturnValue(
                                    'The return value for this method is never used',
                                    $method_storage->return_type_location,
                                ),
                            $method_storage->suppressed_issues,
                            null,
                            null,
                        ];
                    }
                }
            }
        }

        return $unused_members;
    }

    /**
     * The visibility of a method under the name that gives most access to it: `use T { foo as public bar; }` leaves
     * `foo()` as it is
     *
     * @param lowercase-string $method_name
     * @psalm-mutation-free
     */
    private static function getWidestVisibility(
        ClassLikeStorage $classlike_storage,
        string $method_name,
        MethodStorage $method_storage,
    ): int {
        $visibility = $classlike_storage->trait_visibility_map[$method_name] ?? $method_storage->visibility;

        if ($classlike_storage->trait_visibility_map === [] || isset($classlike_storage->methods[$method_name])) {
            return $visibility;
        }

        $declaring_method_id = (string) $classlike_storage->declaring_method_ids[$method_name];

        foreach ($classlike_storage->declaring_method_ids as $other_name => $other_method_id) {
            if ((string) $other_method_id === $declaring_method_id) {
                $visibility = min(
                    $visibility,
                    $classlike_storage->trait_visibility_map[$other_name] ?? $method_storage->visibility,
                );
            }
        }

        return $visibility;
    }

    private function checkMethodParamReferences(ClassLikeStorage $classlike_storage): void
    {
        if ($classlike_storage->is_interface) {
            return;
        }

        foreach ($this->getOwnMethods($classlike_storage) as $method_name => [$method_id, $method_storage]) {
            // FunctionLikeAnalyzer reports those of the private methods, and the body of a stubbed trait method is not
            // what runs
            if ($method_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                || $method_storage->stubbed
                || ($classlike_storage->overridden_method_ids[$method_name] ?? []) !== []
            ) {
                continue;
            }

            foreach ($method_storage->params as $offset => $param_storage) {
                if ($param_storage->location === null
                    || $param_storage->promoted_property
                    || $this->file_reference_provider->isMethodParamUsed(strtolower((string) $method_id), $offset)
                ) {
                    continue;
                }

                $message = 'Param #' . ($offset + 1) . ' is never referenced in this method';

                IssueBuffer::maybeAdd(
                    $method_storage->final
                        ? new UnusedParam($message, $param_storage->location)
                        : new PossiblyUnusedParam($message, $param_storage->location),
                    $method_storage->suppressed_issues,
                );
            }
        }
    }

    private function findPossibleMethodParamTypes(ClassLikeStorage $classlike_storage): void
    {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        foreach ($this->getOwnMethods($classlike_storage) as $method_name => $own_method) {
            [$method_id, $method_storage, $declaring_classlike_storage] = $own_method;

            if ($method_storage->location
                && !$project_analyzer->canReportIssues($method_storage->location->file_path)
                && !$codebase->analyzer->canReportIssues($method_storage->location->file_path)
            ) {
                continue;
            }

            if ($declaring_classlike_storage->is_trait) {
                continue;
            }

            $possible_param_types
                = $codebase->analyzer->possible_method_param_types[strtolower((string) $method_id)] ?? [];

            if ($method_storage->location === null || $possible_param_types === []) {
                continue;
            }

            // a call by a variable name may pass other types
            $has_variable_calls = $codebase->analyzer->hasMixedMemberName($method_name)
                || self::hasVariableMemberAccess($codebase, $classlike_storage, '::');

            foreach ($possible_param_types as $offset => $possible_type) {
                $param = $method_storage->params[$offset] ?? null;

                if ($param === null
                    || $param->type !== null
                    || $possible_type->hasMixed()
                    || $possible_type->isNull()
                ) {
                    continue;
                }

                if (!$codebase->shouldFixIssueType(
                    'MissingParamType',
                    $method_storage->location->file_path,
                    $method_storage->suppressed_issues,
                )) {
                    IssueBuffer::markIssueFixable('MissingParamType', $param->location);
                    continue;
                }

                $function_analyzer = $project_analyzer->getFunctionLikeAnalyzer(
                    $method_id,
                    $method_storage->location->file_path,
                );

                if (!$function_analyzer) {
                    continue;
                }

                $default_type = $param->resolveDefaultType($codebase->classlikes, null);

                if ($default_type !== null) {
                    $possible_type = Type::combineUnionTypes($possible_type, $default_type);
                }

                if ($has_variable_calls) {
                    $possible_type = $possible_type->setProperties(['from_docblock' => true]);
                }

                $param_type = TemplateInferredTypeReplacer::getWritableType($possible_type, $codebase);

                if ($param_type === null) {
                    continue;
                }

                $types = $param_type->getAtomicTypes();

                // the other bool value must not be rejected, and a generated template may hold this one until here
                if (isset($types['true']) || isset($types['false'])) {
                    unset($types['true'], $types['false']);
                    $types['bool'] = new TBool();
                    $param_type = $param_type->setTypes($types);
                }

                $function_analyzer->addOrUpdateParamType(
                    $project_analyzer,
                    $param->name,
                    $param_type,
                    $possible_type->from_docblock
                        && $project_analyzer->only_replace_php_types_with_non_docblock_types,
                );
            }
        }
    }

    /**
     * The issues of the members of each class whose members are checked, by its lowercase name, with what suppresses
     * them. An unused member comes with its node in the code-use graph, and its statement if psalter may remove it.
     *
     * @param array<string, true> $dynamic_entry_nodes methods that may be called with a dynamic name
     * @return array<lowercase-string, list<UnusedMember>>
     */
    private function getUnusedMembers(
        Methods $methods,
        CodeUseGraph $code_use_graph,
        array $dynamic_entry_nodes,
    ): array {
        $unused_members = [];
        $classes_by_constant = null;

        foreach ($this->getProjectClassLikes() as $fq_class_name_lc => $classlike_storage) {
            if ($classlike_storage->is_trait || $this->isReplacedByAlias($fq_class_name_lc)) {
                continue;
            }

            $class_node = CodeUseGraph::classNode($fq_class_name_lc);

            // a class that is only alive because of its own methods
            // still has its members unchecked
            if (($code_use_graph->isUsed($class_node) || $code_use_graph->isPossiblyUsed($class_node))
                && ($this->isPublicApi($classlike_storage) || $code_use_graph->isReferenced($class_node))
            ) {
                $unused_members[$fq_class_name_lc] = [
                    ...$this->checkMethodReferences($classlike_storage, $methods, $dynamic_entry_nodes),
                    ...$this->checkPropertyReferences($classlike_storage),
                    ...$this->checkClassConstantReferences(
                        $classlike_storage,
                        $classes_by_constant ??= $this->getClassesByConstant(),
                    ),
                ];
            }
        }

        return $unused_members;
    }

    /**
     * The statements of the unused members that psalter can remove, by the node of the member, without those that code
     * which stays needs: psalter keeps some unused code, like a constructor or the methods of an unused class
     *
     * @param array<lowercase-string, list<UnusedMember>> $unused_members
     * @return array<string, CodeLocation>
     * @psalm-capabilities read-props
     */
    private function getRemovableMembers(CodeUseGraph $code_use_graph, array $unused_members): array
    {
        $removable = [];

        foreach ($unused_members as $members) {
            foreach ($members as [, , $node_id, $stmt_location]) {
                if ($node_id !== null && $stmt_location !== null) {
                    $removable[$node_id] = $stmt_location;
                }
            }
        }

        if ($removable === []) {
            return [];
        }

        $removable = $code_use_graph->getMembersOnlyNeededByEachOther(
            array_diff_key($removable, $this->getPropertiesOfContracts()),
            $this->isAbstractMethod(...),
        );

        return array_filter(
            $removable,
            fn(CodeLocation $stmt_location, string $node_id): bool
                => !$this->declaresOtherProperty($node_id, $stmt_location, $removable),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @param list<UnusedMember> $unused_members
     * @param array<string, CodeLocation> $removable_members
     */
    private static function reportOrRemoveUnusedMembers(
        Codebase $codebase,
        array $unused_members,
        array $removable_members,
    ): void {
        foreach ($unused_members as [$issue, $suppressed_issues, $node_id]) {
            $stmt_location = $node_id === null ? null : $removable_members[$node_id] ?? null;

            if ($node_id === null || !$codebase->alter_code) {
                IssueBuffer::maybeAdd($issue, $suppressed_issues, $stmt_location !== null);
            } elseif ($stmt_location !== null) {
                FileManipulationBuffer::removeCodeLocation($stmt_location);
            }
        }
    }

    /**
     * The nodes of the properties that another one overrides, or that implement one of an interface or a trait
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private function getPropertiesOfContracts(): array
    {
        $property_nodes = [];

        foreach ($this->getProjectClassLikes() as $classlike_storage) {
            foreach ($classlike_storage->overridden_property_ids as $property_name => $overridden_property_ids) {
                if (($classlike_storage->appearing_property_ids[$property_name] ?? null)
                    !== $classlike_storage->name . '::$' . $property_name
                ) {
                    continue;
                }

                foreach ($overridden_property_ids as $overridden_property_id) {
                    [$fq_class_name] = Properties::splitPropertyId($overridden_property_id);
                    $property_nodes[CodeUseGraph::propertyNode(strtolower($fq_class_name), $property_name)] = true;
                }
            }

            // these don't count as overridden, and an inherited property may implement them
            foreach ($classlike_storage->class_implements + $classlike_storage->used_traits as $contract_lc => $_) {
                $contract_storage = $this->getStorageFor($contract_lc);

                foreach ($contract_storage->properties ?? [] as $property_name => $property_storage) {
                    $declaring_class = $classlike_storage->declaring_property_ids[$property_name] ?? null;

                    // a class may lack a property of its interface
                    if ($declaring_class !== null
                        && ($contract_storage?->is_interface || $property_storage->is_abstract)
                    ) {
                        $property_nodes[CodeUseGraph::propertyNode($contract_lc, $property_name)] = true;
                        $property_nodes[CodeUseGraph::propertyNode(strtolower($declaring_class), $property_name)]
                            = true;
                    }
                }
            }
        }

        return $property_nodes;
    }

    /**
     * Whether the node is the one of a method that the classes inheriting it have to implement
     *
     * @psalm-capabilities read-props
     */
    private function isAbstractMethod(string $node_id): bool
    {
        $class_storage = $this->getStorageFor(CodeUseGraph::getOwnerClass($node_id) ?? '');

        if ($class_storage === null) {
            return false;
        }

        $method_name = substr((string) strstr($node_id, '::'), 2);

        return $class_storage->is_interface || ($class_storage->methods[$method_name]->abstract ?? false);
    }

    /**
     * Whether the statement of a member declares a property that stays too, as in `public $a, $b;`
     *
     * @param array<string, CodeLocation> $removed_members
     * @psalm-capabilities read-props
     */
    private function declaresOtherProperty(string $node_id, CodeLocation $stmt_location, array $removed_members): bool
    {
        $fq_class_name_lc = (string) CodeUseGraph::getOwnerClass($node_id);

        foreach ($this->getStorageFor($fq_class_name_lc)->properties ?? [] as $property_name => $property_storage) {
            if ($property_storage->stmt_location?->getHash() === $stmt_location->getHash()
                && !isset($removed_members[CodeUseGraph::propertyNode($fq_class_name_lc, $property_name)])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * psalter removes the whole lines of a statement: whether, around the statement, they hold only whitespace
     * and comments
     */
    private static function isAloneOnItsLines(Codebase $codebase, CodeLocation $stmt_location): bool
    {
        $file_contents = $codebase->getFileContents($stmt_location->file_path);
        [$lines_start, $lines_end] = $stmt_location->getSnippetBounds();

        if ($lines_end <= $stmt_location->raw_file_end
            || ($lines_end < strlen($file_contents) && $file_contents[$lines_end] !== "\n")
        ) {
            return false;
        }

        $around = substr($file_contents, $lines_start, $stmt_location->raw_file_start - $lines_start)
            . "\n"
            . substr(
                $file_contents,
                $stmt_location->raw_file_end + 1,
                $lines_end - $stmt_location->raw_file_end - 1,
            );

        foreach (token_get_all('<?php ' . $around) as $i => $token) {
            if ($i === 0) {
                continue;
            }

            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return false;
            }

            // a comment that ends on a later line
            if (str_starts_with($token[1], '/*') && !str_ends_with(rtrim($token[1]), '*/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether code uses a member of this class, of a parent class or of an interface by a variable name
     *
     * @param '::'|'::$' $separator
     * @psalm-capabilities read-props
     */
    private static function hasVariableMemberAccess(
        Codebase $codebase,
        ClassLikeStorage $classlike_storage,
        string $separator,
    ): bool {
        if ($codebase->analyzer->hasMixedMemberName(strtolower($classlike_storage->name) . $separator)) {
            return true;
        }

        foreach ($classlike_storage->parent_classes + $classlike_storage->class_implements as $fq_class_name_lc => $_) {
            if ($codebase->analyzer->hasMixedMemberName($fq_class_name_lc . $separator)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The same suppressions apply to the report of a member and to its removal
     *
     * @param string $node_id the node of the member in the code-use graph
     * @param array<array-key, string> $suppressed_issues
     * @param bool $removable whether --alter can remove the statement, if there is one
     * @param string $issue_name the issue name that enables the removal under --alter
     * @return UnusedMember
     */
    private static function getUnusedMember(
        string $node_id,
        CodeIssue $issue,
        array $suppressed_issues,
        ?CodeLocation $stmt_location,
        bool $removable,
        string $issue_name,
    ): array {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        $is_removable = $removable
            && $stmt_location !== null
            && (!$codebase->alter_code || isset($project_analyzer->getIssuesToFix()[$issue_name]))
            && !IssueBuffer::isSuppressed($issue, $suppressed_issues)
            && self::isAloneOnItsLines($codebase, $stmt_location);

        return [$issue, $suppressed_issues, $node_id, $is_removable ? $stmt_location : null];
    }

    private function isPublicApi(ClassLikeStorage $classlike_storage): bool
    {
        if ($classlike_storage->public_api) {
            return true;
        }

        if (!$this->config->mark_all_non_internal_code_as_api
            || $classlike_storage->internal
            || !$classlike_storage->location
        ) {
            return false;
        }

        // code of the global namespace can't be internal
        return !$this->getUnshippedCode()->contains($classlike_storage->name, $classlike_storage->location->file_path);
    }

    private function getUnshippedCode(): UnshippedCode
    {
        return $this->unshipped_code ??= UnshippedCode::load($this->config->base_dir);
    }

    /**
     * Users of a project can't use the code it doesn't ship, so it is internal to the project's test code and tools.
     */
    public function markUnshippedCodeInternal(): void
    {
        $unshipped_classes = [];
        $namespaces = [];
        foreach ($this->classlike_storage_provider->getAll() as $storage) {
            $file_path = $storage->location?->file_path;
            if ($storage->populated
                || $storage->internal
                || $file_path === null
                || !$this->config->isInProjectDirs($file_path)
                || !$this->getUnshippedCode()->contains($storage->name, $file_path)
            ) {
                continue;
            }

            $namespace = strstr($storage->name, '\\', true);
            if ($namespace === false || $namespace === '') {
                continue;
            }

            $namespaces[$namespace] = $namespace;
            $unshipped_classes[] = $storage;
        }

        // unshipped code may use the unshipped code of every other namespace
        $namespaces = array_values($namespaces);
        // the storages are in the order the scanning processes finished in
        sort($namespaces, SORT_STRING);
        foreach ($unshipped_classes as $storage) {
            $storage->internal = $namespaces;
        }
    }

    /**
     * @param list<non-empty-string> $member_internal
     */
    private function isPublicApiMember(
        ClassLikeStorage $classlike_storage,
        int $visibility,
        array $member_internal,
    ): bool {
        return $this->isPublicApi($classlike_storage)
            && ($visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC
                || ($visibility === ClassLikeAnalyzer::VISIBILITY_PROTECTED && !$classlike_storage->final))
            && !($this->config->mark_all_non_internal_code_as_api && $member_internal);
    }

    /**
     * The project classes having each constant, declared or inherited, by where the constant is declared
     *
     * @return array<string, list<lowercase-string>>
     * @psalm-mutation-free
     */
    private function getClassesByConstant(): array
    {
        $classes_by_constant = [];

        foreach ($this->getProjectClassLikes() as $fq_class_name_lc => $classlike_storage) {
            foreach ($classlike_storage->constants as $const_storage) {
                if ($const_storage->location !== null) {
                    $classes_by_constant[self::getDeclarationKey($const_storage->location)][] = $fq_class_name_lc;
                }
            }
        }

        return $classes_by_constant;
    }

    /**
     * @psalm-pure
     */
    private static function getDeclarationKey(CodeLocation $location): string
    {
        return $location->file_path . ':' . $location->raw_file_start;
    }

    /**
     * @param array<string, list<lowercase-string>> $classes_by_constant
     * @return list<UnusedMember>
     */
    private function checkClassConstantReferences(
        ClassLikeStorage $classlike_storage,
        array $classes_by_constant,
    ): array {
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $unused_members = [];
        $fq_class_name_lc = strtolower($classlike_storage->name);
        $ancestors = $classlike_storage->parent_classes
            + $classlike_storage->class_implements
            + $classlike_storage->parent_interfaces;

        foreach ($classlike_storage->constants as $const_name => $const_storage) {
            $location = $const_storage->location;

            // a constant of a parent, an interface or a trait is checked where it is declared, if it is
            if ($location === null
                || $classlike_storage->stmt_location === null
                || $location->file_path !== $classlike_storage->stmt_location->file_path
                || $location->raw_file_start < $classlike_storage->stmt_location->raw_file_start
                || $location->raw_file_end > $classlike_storage->stmt_location->raw_file_end
                || $const_storage->public_api
                || $this->isPublicApiMember($classlike_storage, $const_storage->visibility, [])
                || $this->overridesConstant($ancestors, $const_name)
            ) {
                continue;
            }

            // the classes that inherit the constant, which name it to use it
            $classes = $classes_by_constant[self::getDeclarationKey($location)] ?? [];

            if ($this->isClassConstantUsed($codebase, $classes, $ancestors, $const_name)) {
                continue;
            }

            $const_id = $classlike_storage->name . '::' . $const_name;
            $suppressed_issues = $classlike_storage->suppressed_issues + $const_storage->suppressed_issues;

            $unused_members[] = [
                $const_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                    ? new UnusedClassConstant(
                        'Cannot find any references to private constant ' . $const_id,
                        $location,
                        $const_id,
                    )
                    : new PossiblyUnusedClassConstant(
                        'Cannot find any references to constant ' . $const_id,
                        $location,
                        $const_id,
                    ),
                $suppressed_issues,
                null,
                null,
            ];
        }

        if ($classlike_storage->enum_cases === []
            || $this->isPublicApiMember($classlike_storage, ClassLikeAnalyzer::VISIBILITY_PUBLIC, [])
        ) {
            return $unused_members;
        }

        // these name every case
        foreach (['cases', 'from', 'tryfrom'] as $method_name) {
            $method_node = CodeUseGraph::functionLikeNode($fq_class_name_lc . '::' . $method_name);

            if ($codebase->code_use_graph->isUsed($method_node)
                || $codebase->code_use_graph->isPossiblyUsed($method_node)
            ) {
                return $unused_members;
            }
        }

        foreach ($classlike_storage->enum_cases as $case_name => $case_storage) {
            if ($this->isClassConstantUsed($codebase, [$fq_class_name_lc], $ancestors, $case_name)) {
                continue;
            }

            $case_id = $classlike_storage->name . '::' . $case_name;

            $unused_members[] = [
                new PossiblyUnusedEnumCase(
                    'Cannot find any references to enum case ' . $case_id,
                    $case_storage->stmt_location,
                    $case_id,
                ),
                $classlike_storage->suppressed_issues + $case_storage->suppressed_issues,
                null,
                null,
            ];
        }

        return $unused_members;
    }

    /**
     * Whether code uses the constant through one of the classes inheriting it, or may use it through a variable
     * name. A use that is only possible is not reported either.
     *
     * @param list<lowercase-string> $classes
     * @param array<lowercase-string, string> $ancestors
     * @psalm-mutation-free
     */
    private static function isClassConstantUsed(
        Codebase $codebase,
        array $classes,
        array $ancestors,
        string $const_name,
    ): bool {
        $graph = $codebase->code_use_graph;
        $analyzer = $codebase->analyzer;

        if ($analyzer->hasMixedMemberName(self::ANY_CONSTANT . '::' . $const_name)) {
            return true;
        }

        foreach ($classes as $class_lc) {
            $node = CodeUseGraph::classConstantNode($class_lc, $const_name);

            if ($graph->isUsed($node)
                || $graph->isPossiblyUsed($node)
                || $analyzer->hasMixedMemberName(self::ANY_CONSTANT . $class_lc . '::')
            ) {
                return true;
            }
        }

        // `static::NAME` and `static::{$name}` in the code of a parent may name the constants of a child
        foreach ($ancestors as $ancestor_lc => $_) {
            $node = CodeUseGraph::missingClassConstantNode($ancestor_lc, $const_name);

            if ($graph->isUsed($node)
                || $graph->isPossiblyUsed($node)
                || $analyzer->hasMixedMemberName(self::ANY_CONSTANT . $ancestor_lc . '::')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the constant overrides one of a parent or an interface, whose uses may read it through `static::`
     *
     * @param array<lowercase-string, string> $ancestors
     * @psalm-mutation-free
     */
    private function overridesConstant(array $ancestors, string $const_name): bool
    {
        foreach ($ancestors as $ancestor_lc => $_) {
            $ancestor_constant = $this->getStorageFor($ancestor_lc)->constants[$const_name] ?? null;

            if ($ancestor_constant !== null
                && $ancestor_constant->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<UnusedMember>
     */
    private function checkPropertyReferences(ClassLikeStorage $classlike_storage): array
    {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();
        $unused_members = [];

        foreach ($classlike_storage->properties as $property_name => $property_storage) {
            if ($this->isPublicApiMember(
                $classlike_storage,
                $property_storage->visibility,
                $property_storage->internal,
            )) {
                continue;
            }

            $property_node = CodeUseGraph::propertyNode(strtolower($classlike_storage->name), $property_name);
            $property_referenced = $codebase->code_use_graph->isUsed($property_node);

            // Only read by possibly used code. There is no weaker form of
            // UnusedProperty for a private property, and PossiblyUnusedProperty
            // would claim that no reference was found, so report nothing.
            if ($codebase->code_use_graph->isPossiblyUsed($property_node)) {
                continue;
            }

            if (UnanalyzedCodeReferences::mayUse(
                $codebase,
                $classlike_storage,
                '$' . $property_name,
                $property_storage->visibility,
            )) {
                continue;
            }

            $property_constructor_referenced = false;
            if ($property_referenced && $property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                // a read by possibly used code also defeats the constructor-only heuristic
                $property_references = $codebase->code_use_graph->getUsedReferencingNodes(
                    $property_node,
                    CodeUseGraph::EDGE_USE,
                ) + $codebase->code_use_graph->getPossiblyUsedReferencingNodes(
                    $property_node,
                    CodeUseGraph::EDGE_USE,
                );

                if (count($property_references) === 1) {
                    $constructor_node = CodeUseGraph::functionLikeNode(
                        strtolower($classlike_storage->name) . '::__construct',
                    );

                    $property_constructor_referenced = isset($property_references[$constructor_node])
                        && !$property_storage->is_static;
                }
            }

            if ((!$property_referenced || $property_constructor_referenced)
                && $property_storage->location
            ) {
                $property_id = $classlike_storage->name . '::$' . $property_name;
                // PHP has no magic access to static properties
                $may_be_magic = !$property_storage->is_static
                    && isset($classlike_storage->declaring_method_ids['__get']);

                $suppressed_issues = $classlike_storage->suppressed_issues + $property_storage->suppressed_issues;

                // the docblock of the constructor is the nearest one of a promoted property without its own
                if ($property_storage->is_promoted
                    && ($constructor_id = $classlike_storage->declaring_method_ids['__construct'] ?? null)
                    && $codebase->methods->hasStorage($constructor_id)
                ) {
                    $constructor_storage = $codebase->methods->getStorage($constructor_id);

                    foreach ($constructor_storage->params as $param) {
                        if ($param->name === $property_name && $param->promoted_property) {
                            $suppressed_issues += $constructor_storage->suppressed_issues;
                        }
                    }
                }

                if ($property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC
                    || $property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PROTECTED
                ) {
                    $has_parent_references = isset($classlike_storage->overridden_property_ids[$property_name]);

                    $has_variable_calls = $codebase->analyzer->hasMixedMemberName('$' . $property_name)
                        || self::hasVariableMemberAccess($codebase, $classlike_storage, '::$');

                    if (!$has_parent_references
                        && ($property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC || !$may_be_magic)
                    ) {
                        $issue = new PossiblyUnusedProperty(
                            'Cannot find ' . ($has_variable_calls ? 'explicit' : 'any')
                                . ' references to property ' . $property_id
                                . ($has_variable_calls ? ' (but did find some potential references)' : ''),
                            $property_storage->location,
                            $property_id,
                        );

                        $unused_members[] = self::getUnusedMember(
                            $property_node,
                            $issue,
                            $suppressed_issues,
                            $property_storage->stmt_location,
                            !$has_variable_calls && !$property_storage->is_promoted,
                            'PossiblyUnusedProperty',
                        );
                    }
                } elseif (!$may_be_magic) {
                    $has_variable_calls = $codebase->analyzer->hasMixedMemberName('$' . $property_name)
                        || $codebase->analyzer->hasMixedMemberName(strtolower($classlike_storage->name) . '::$');

                    $issue = new UnusedProperty(
                        'Cannot find ' . ($has_variable_calls ? 'explicit' : 'any')
                            . ' references to private property ' . $property_id
                            . ($has_variable_calls ? ' (but did find some potential references)' : ''),
                        $property_storage->location,
                        $property_id,
                    );

                    $unused_members[] = self::getUnusedMember(
                        $property_node,
                        $issue,
                        $suppressed_issues,
                        $property_storage->stmt_location,
                        !$property_constructor_referenced
                            && !$has_variable_calls
                            && !$property_storage->is_promoted,
                        'UnusedProperty',
                    );
                }
            }
        }

        return $unused_members;
    }

    /**
     * @param lowercase-string $fq_classlike_name_lc
     * @psalm-external-mutation-free
     */
    public function registerMissingClassLike(string $fq_classlike_name_lc): void
    {
        $this->existing_classlikes_lc[$fq_classlike_name_lc] = false;
    }

    /**
     * @param lowercase-string $fq_classlike_name_lc
     * @psalm-mutation-free
     */
    public function isMissingClassLike(string $fq_classlike_name_lc): bool
    {
        return isset($this->existing_classlikes_lc[$fq_classlike_name_lc])
            && $this->existing_classlikes_lc[$fq_classlike_name_lc] === false;
    }

    /**
     * @param lowercase-string $fq_classlike_name_lc
     * @psalm-mutation-free
     */
    public function doesClassLikeExist(string $fq_classlike_name_lc): bool
    {
        return isset($this->existing_classlikes_lc[$fq_classlike_name_lc])
            && $this->existing_classlikes_lc[$fq_classlike_name_lc];
    }

    /**
     * @psalm-external-mutation-free
     */
    public function forgetMissingClassLikes(): void
    {
        $this->existing_classlikes_lc = array_filter($this->existing_classlikes_lc);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function removeClassLike(string $fq_class_name): void
    {
        $fq_class_name_lc = strtolower($fq_class_name);

        unset(
            $this->existing_classlikes_lc[$fq_class_name_lc],
            $this->classlike_kinds_lc[$fq_class_name_lc],
            $this->classlike_kinds[$fq_class_name],
            $this->trait_nodes[$fq_class_name_lc],
            $this->never_declared_classlikes[$fq_class_name_lc],
        );

        $this->scanner->removeClassLike($fq_class_name_lc);
    }

    /**
     * @return ClassLikesThreadData
     * @psalm-mutation-free
     */
    public function getThreadData(): array
    {
        return [
            $this->existing_classlikes_lc,
            $this->classlike_kinds_lc,
            $this->classlike_kinds,
            $this->classlike_aliases_map,
            $this->existing_classlike_aliases,
            $this->never_declared_classlikes,
        ];
    }

    /**
     * @param ClassLikesThreadData $thread_data
     * @psalm-external-mutation-free
     */
    public function addThreadData(array $thread_data): void
    {
        [
            $existing_classlikes_lc,
            $classlike_kinds_lc,
            $classlike_kinds,
            $classlike_aliases_map,
            $existing_classlike_aliases,
            $never_declared_classlikes,
        ] = $thread_data;

        $this->existing_classlikes_lc = self::mergeThreadData($existing_classlikes_lc, $this->existing_classlikes_lc);
        $this->classlike_kinds_lc = self::mergeKinds($classlike_kinds_lc, $this->classlike_kinds_lc);
        $this->classlike_kinds = self::mergeKinds($classlike_kinds, $this->classlike_kinds);
        $this->classlike_aliases_map += $classlike_aliases_map;
        $this->existing_classlike_aliases = self::mergeThreadData(
            $existing_classlike_aliases,
            $this->existing_classlike_aliases,
        );
        $this->never_declared_classlikes += $never_declared_classlikes;
    }

    /**
     * @template T as string|lowercase-string
     * @param array<T, bool> $old
     * @param array<T, bool> $new
     * @return array<T, bool>
     * @psalm-pure
     */
    private static function mergeThreadData(array $old, array $new): array
    {
        foreach ($new as $name => $value) {
            if (!isset($old[$name]) || (!$old[$name] && $value)) {
                $old[$name] = $value;
            }
        }
        return $old;
    }

    /**
     * @template T as string|lowercase-string
     * @param array<T, int-mask-of<self::KIND_*>> $old
     * @param array<T, int-mask-of<self::KIND_*>> $new
     * @return array<T, int-mask-of<self::KIND_*>>
     * @psalm-pure
     */
    private static function mergeKinds(array $old, array $new): array
    {
        foreach ($new as $name => $kinds) {
            $old[$name] = ($old[$name] ?? 0) | $kinds;
        }
        return $old;
    }

    /**
     * @psalm-mutation-free
     */
    public function getStorageFor(string $fq_class_name): ?ClassLikeStorage
    {
        $fq_class_name_lc = strtolower($fq_class_name);

        if (isset($this->classlike_aliases_map[$fq_class_name_lc])) {
            $fq_class_name_lc = strtolower($this->getUnAliasedName($fq_class_name));
        }

        /** @psalm-suppress ImpureStaticProperty Used only for caching */
        return ClassLikeStorageProvider::$storage[$fq_class_name_lc] ?? null;
    }

    /**
     * The class-likes extending or implementing the class-like, directly or through others
     *
     * @return array<lowercase-string, ClassLikeStorage>
     * @psalm-mutation-free
     */
    public function getDescendants(string $fq_class_name): array
    {
        $descendants = [];
        $names = array_keys($this->getStorageFor($fq_class_name)->dependent_classlikes ?? []);

        while ($names !== []) {
            $name = array_pop($names);
            $storage = isset($descendants[$name]) ? null : $this->getStorageFor($name);

            if ($storage !== null) {
                $descendants[$name] = $storage;
                array_push($names, ...array_keys($storage->dependent_classlikes));
            }
        }

        return $descendants;
    }

    /**
     * PHP converts the int value of a constant declared float (and not int) to a float
     *
     * @psalm-pure
     */
    private function convertIntForFloatConstant(Atomic $atomic, ?Union $signature_type): Atomic
    {
        if (!$atomic instanceof TInt
            || $signature_type === null
            || !$signature_type->hasFloat()
            || $signature_type->hasInt()
        ) {
            return $atomic;
        }

        return $atomic instanceof TLiteralInt ? new TLiteralFloat((float) $atomic->value) : new TFloat();
    }

    /**
     * Gives the constant the type of its value, when the value names other constants
     */
    public function resolveConstant(
        ClassConstantStorage $constant_storage,
        ?StatementsAnalyzer $statements_analyzer = null,
        array $visited_constant_ids = [],
    ): void {
        if (!$constant_storage->unresolved_node) {
            return;
        }

        $resolved_type = ConstantTypeResolver::resolveUnion(
            $this,
            $constant_storage->unresolved_node,
            $statements_analyzer,
            $visited_constant_ids,
        );

        if ($resolved_type->isMixed()) {
            // PHP checks the value against the native type
            $resolved_type = $constant_storage->signature_type ?? $resolved_type;
        }

        $resolved_atomics = [];
        foreach ($resolved_type->getAtomicTypes() as $resolved_atomic) {
            $resolved_atomics[] = $this->convertIntForFloatConstant(
                $resolved_atomic,
                $constant_storage->signature_type,
            );
        }

        /** @psalm-suppress InaccessibleProperty Lazy resolution */
        $constant_storage->inferred_type = new Union(
            $resolved_atomics,
            ['from_calculation' => $resolved_type->from_calculation],
        );

        if ($constant_storage->type === null || !$constant_storage->type->from_docblock) {
            /** @psalm-suppress InaccessibleProperty Lazy resolution */
            $constant_storage->type = $constant_storage->inferred_type;
        }
    }

    private function getConstantType(
        ClassLikeStorage $class_like_storage,
        string $constant_name,
        int $visibility,
        ?StatementsAnalyzer $statements_analyzer,
        array $visited_constant_ids,
        bool $late_static_binding,
    ): ?Union {
        $constant_resolver = new StorageByPatternResolver();
        $resolved_constants = $constant_resolver->resolveConstants(
            $class_like_storage,
            $constant_name,
        );

        $filtered_constants_by_visibility = array_filter(
            $resolved_constants,
            fn(ClassConstantStorage $resolved_constant): bool => $this->filterConstantNameByVisibility(
                $resolved_constant,
                $visibility,
            ),
        );

        if ($filtered_constants_by_visibility === []) {
            return null;
        }

        $new_atomic_types = [];
        $from_calculation = false;

        foreach ($filtered_constants_by_visibility as $filtered_constant_name => $constant_storage) {
            if (!isset($class_like_storage->constants[$filtered_constant_name])) {
                continue;
            }

            $this->resolveConstant($constant_storage, $statements_analyzer, $visited_constant_ids);

            // a subclass may give the constant another value, of its docblock or native type
            $constant_type = $late_static_binding
                ? ($constant_storage->type?->from_docblock
                    ? $constant_storage->type
                    : $constant_storage->signature_type ?? $constant_storage->type)
                // a value no inferrer understands still defines the constant
                : ($constant_storage->inferred_type ?? $constant_storage->type);

            if ($constant_type === null) {
                continue;
            }

            // `self` and `parent` in the type of a constant (a stub's `@var self::STATUS_*`) are those of the class
            // declaring it, wherever the type is read: in the value of another constant too
            $declaring_storage = $this->getConstantDeclaringStorage($class_like_storage, $filtered_constant_name);
            $constant_type = $constant_type->replaceClassLike('self', $declaring_storage->name);

            if ($declaring_storage->parent_class !== null) {
                $constant_type = $constant_type->replaceClassLike('parent', $declaring_storage->parent_class);
            }

            foreach ($constant_type->getAtomicTypes() as $atomic_type) {
                $new_atomic_types[] = $atomic_type;
            }
            $from_calculation = $from_calculation || $constant_type->from_calculation;
        }

        if ($new_atomic_types === []) {
            return null;
        }

        return new Union(
            TypeCombiner::combineSharingKey($new_atomic_types),
            ['from_calculation' => $from_calculation],
        );
    }

    /**
     * The class or interface $class_storage has the constant from: the classes inheriting a constant share its storage
     *
     * @param array<string, true> $visited the classes gone through, which may extend each other
     * @psalm-capabilities read-props
     */
    public function getConstantDeclaringStorage(
        ClassLikeStorage $class_storage,
        string $constant_name,
        array $visited = [],
    ): ClassLikeStorage {
        $constant_storage = $class_storage->constants[$constant_name] ?? null;

        if ($constant_storage === null) {
            return $class_storage;
        }

        $visited[$class_storage->name] = true;
        $ancestors = [
            ...$class_storage->parent_classes,
            ...$class_storage->class_implements,
            ...$class_storage->parent_interfaces,
        ];

        foreach ($ancestors as $ancestor) {
            $ancestor_storage = $this->getStorageFor($ancestor);

            if ($ancestor_storage !== null
                && !isset($visited[$ancestor_storage->name])
                && ($ancestor_storage->constants[$constant_name] ?? null) === $constant_storage
            ) {
                return $this->getConstantDeclaringStorage($ancestor_storage, $constant_name, $visited);
            }
        }

        return $class_storage;
    }

    /**
     * @psalm-mutation-free
     */
    private function getEnumType(
        ClassLikeStorage $class_like_storage,
        string $constant_name,
    ): ?Union {
        $constant_resolver = new StorageByPatternResolver();
        $resolved_enums = $constant_resolver->resolveEnums(
            $class_like_storage,
            $constant_name,
        );

        if ($resolved_enums === []) {
            return null;
        }

        $types = [];
        foreach ($resolved_enums as $enum_case_name => $_) {
            $types[$enum_case_name] = new TEnumCase($class_like_storage->name, $enum_case_name);
        }

        return new Union($types);
    }

    /**
     * @psalm-pure
     */
    private function filterConstantNameByVisibility(
        ClassConstantStorage $constant_storage,
        int $visibility,
    ): bool {

        if ($visibility === ReflectionProperty::IS_PUBLIC
            && $constant_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
        ) {
            return false;
        }

        if ($visibility === ReflectionProperty::IS_PROTECTED
            && $constant_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
            && $constant_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PROTECTED
        ) {
            return false;
        }

        return true;
    }
}
