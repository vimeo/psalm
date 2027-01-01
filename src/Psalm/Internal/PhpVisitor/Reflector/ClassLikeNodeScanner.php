<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use Closure;
use Exception;
use InvalidArgumentException;
use LogicException;
use PhpParser;
use PhpParser\Modifiers;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\InvalidClasslikeOverrideException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\Statements\Expression\SyntaxVersionAnalyzer;
use Psalm\Internal\Codebase\PropertyMap;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\ClassLikeDocblockComment;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Scanner\TemplateTag;
use Psalm\Internal\Scanner\UnresolvedConstant\TooDeepExpression;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateLowerBoundDeclaration;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeAlias\ClassTypeAlias;
use Psalm\Internal\Type\TypeAlias\InlineTypeAlias;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\FromDocblockSetter;
use Psalm\Internal\TypeVisitor\TypeAliasCollector;
use Psalm\Internal\TypeVisitor\TypeScanner;
use Psalm\Issue\ConstantDeclarationInTrait;
use Psalm\Issue\DuplicateClass;
use Psalm\Issue\DuplicateConstant;
use Psalm\Issue\DuplicateEnumCase;
use Psalm\Issue\DuplicateProperty;
use Psalm\Issue\InvalidAttribute;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\InvalidEnumBackingType;
use Psalm\Issue\InvalidEnumCaseValue;
use Psalm\Issue\InvalidTypeImport;
use Psalm\Issue\MissingClassConstType;
use Psalm\Issue\MissingPropertyType;
use Psalm\Issue\ParseError;
use Psalm\IssueBuffer;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\EnumCaseStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_column;
use function array_diff;
use function array_diff_key;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function end;
use function file_exists;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use function usort;
use function var_export;

/**
 * @internal
 */
final class ClassLikeNodeScanner
{
    private readonly string $file_path;

    private readonly Config $config;

    /**
     * @var array<string, InlineTypeAlias>
     */
    private array $classlike_type_aliases = [];

    /**
     * @var array<string, array<string, Union>>
     */
    public array $class_template_types = [];

    public ?ClassLikeStorage $storage = null;

    /**
     * @var array<string, TypeAlias>
     */
    public array $type_aliases = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly FileStorage $file_storage,
        private readonly FileScanner $file_scanner,
        private readonly Aliases $aliases,
        private readonly ?Name $namespace_name,
    ) {
        $this->file_path = $file_storage->file_path;
        $this->config = Config::getInstance();
    }

    /**
     * @return false|null
     * @psalm-suppress ComplexMethod
     */
    public function start(PhpParser\Node\Stmt\ClassLike $node): ?bool
    {
        $class_location = new CodeLocation($this->file_scanner, $node);
        $name_location = null;
        $docblock_location = $class_location;

        $storage = null;
        $replaced_storage = null;

        $is_classlike_overridden = false;
        $is_overriding_stub = false;
        $is_replacing_reflection = false;
        $is_stub_file = $this->codebase->register_stub_files
            && $this->codebase->scanner->isStubFile($this->file_path);
        $doc_comment = $node->getDocComment();

        if ($node->name === null) {
            if (!$node instanceof PhpParser\Node\Stmt\Class_) {
                throw new LogicException('Anonymous classes are always classes');
            }

            $fq_classlike_name = ClassAnalyzer::getAnonymousClassName($node, $this->aliases, $this->file_path);
            $fq_classlike_name_lc = strtolower($fq_classlike_name);
        } else {
            $name_location = new CodeLocation($this->file_scanner, $node->name);

            $fq_classlike_name =
                ($this->aliases->namespace ? $this->aliases->namespace . '\\' : '') . $node->name->name;
            $fq_classlike_name_lc = strtolower($fq_classlike_name);
            $docblock_location = $name_location;

            // A stub refines the native declaration, so the methods it leaves out still come from reflection
            if ($is_stub_file) {
                $this->codebase->scanner->registerReflectedClassLikeStorage($fq_classlike_name);
            }

            if ($this->codebase->classlike_storage_provider->has($fq_classlike_name_lc)) {
                $duplicate_storage = $this->codebase->classlike_storage_provider->get(
                    $fq_classlike_name_lc,
                );
                $replaced_storage = $duplicate_storage;

                // don't override data from files that are getting analyzed with data from stubs
                // if the stubs contain the same class
                if (($duplicate_storage->flags & ClassLikeStorage::STUBBED) === 0
                    && $this->codebase->register_stub_files
                    && $duplicate_storage->stmt_location
                    && $this->config->isInProjectDirs($duplicate_storage->stmt_location->file_path)) {
                    return false;
                }

                if (!$this->codebase->register_stub_files) {
                    // A native class stubbed with an `@since` newer than the analysed PHP version
                    // is not available there, so a project definition is a polyfill: it replaces
                    // the stub rather than duplicating it.
                    $is_polyfill = ($duplicate_storage->flags & ClassLikeStorage::STUBBED) !== 0
                        && $duplicate_storage->details?->since_php_version_id !== null
                        && $this->codebase->analysis_php_version_id < $duplicate_storage->details?->since_php_version_id;

                    if (!$is_polyfill && (!$duplicate_storage->stmt_location
                        || $duplicate_storage->stmt_location->file_path !== $this->file_path
                        || $class_location->getHash() !== $duplicate_storage->stmt_location->getHash())
                    ) {
                        // the declarations of a dependency are alternatives, one per PHP or dependency version
                        // (`if (!class_exists(...))`): the project's declaration replaces them, else the first one is
                        // kept. A dependency file dropped here is not cached, so that it declares the class again if
                        // the other file goes.
                        $analyzer = $this->codebase->analyzer;

                        if (!$analyzer->isOwnCodeFile($this->file_path)) {
                            $this->file_storage->setFlag(FileStorage::HAS_VISITOR_ISSUES, true);

                            return false;
                        }

                        if (($duplicate_storage->flags & ClassLikeStorage::STUBBED) !== 0
                            || !$duplicate_storage->location
                            || $analyzer->isOwnCodeFile($duplicate_storage->location->file_path)
                        ) {
                            IssueBuffer::maybeAdd(
                                new DuplicateClass(
                                    'Class ' . $fq_classlike_name . ' has already been defined'
                                    . ($duplicate_storage->location
                                        ? ' in ' . $duplicate_storage->location->file_path
                                        : ''),
                                    $name_location,
                                ),
                            );

                            $this->file_storage->setFlag(FileStorage::HAS_VISITOR_ISSUES, true);

                            $duplicate_storage->setFlag(ClassLikeStorage::HAS_VISITOR_ISSUES, true);

                            return false;
                        }
                    }
                } elseif (!$duplicate_storage->location
                    || $duplicate_storage->location->file_path !== $this->file_path
                    || $class_location->getHash() !== $duplicate_storage->location->getHash()
                ) {
                    $is_classlike_overridden = true;
                    $is_overriding_stub = ($duplicate_storage->flags & ClassLikeStorage::STUBBED) !== 0;
                    if ($is_stub_file && $is_overriding_stub && $doc_comment) {
                        $since_php_version_id = DocComment::parsePreservingLength($doc_comment, true)
                            ->parseSincePhpVersionId($this->file_path);

                        if ($since_php_version_id !== null
                            && $since_php_version_id > $this->codebase->analysis_php_version_id
                        ) {
                            return false;
                        }
                    }

                    // we're overwriting some methods
                    $storage = $duplicate_storage;
                    $this->storage = $duplicate_storage;
                    $this->codebase->classlike_storage_provider->makeNew($fq_classlike_name_lc);
                    $storage->setFlag(ClassLikeStorage::POPULATED, false);

                    // A stub keeps what it doesn't restate of the class. But reflection describes the class of the
                    // running PHP version, with the inherited interfaces among its own: a bundled stub, written for the
                    // analysed version, replaces that.
                    if (!$duplicate_storage->location
                        && (!$is_stub_file || $this->codebase->scanner->isBundledStubFile($this->file_path))
                    ) {
                        $is_replacing_reflection = true;
                        $storage->class_implements = [];
                        $storage->parent_interfaces = [];
                    }

                    $this->repopulateDescendants($storage);
                }
            }
        }

        $this->file_storage->classlikes_in_file[$fq_classlike_name_lc] = $fq_classlike_name;

        if (!$storage) {
            $this->storage = $this->codebase->classlike_storage_provider->create($fq_classlike_name);
            $storage = $this->storage;

            // the class-likes populated from the storage this one replaces recorded themselves on it (has_children,
            // dependent_classlikes)
            if ((($replaced_storage?->flags ?? 0) & ClassLikeStorage::POPULATED) !== 0) {
                $this->repopulateDescendants($replaced_storage);
            }
        }

        if ($node->name
            && isset($this->aliases->uses[strtolower($node->name->name)])
            && $this->aliases->uses[strtolower($node->name->name)] !== $fq_classlike_name
        ) {
            IssueBuffer::maybeAdd(
                new ParseError(
                    'Class name ' . $node->name->name . ' clashes with a use statement alias',
                    $docblock_location,
                ),
            );

            $storage->setFlag(ClassLikeStorage::HAS_VISITOR_ISSUES, true);
            $this->file_storage->setFlag(FileStorage::HAS_VISITOR_ISSUES, true);
        }

        $storage->stmt_location = $class_location;
        $storage->location = $name_location;
        if ($this->namespace_name) {
            $storage->namespace_name_location = new CodeLocation($this->file_scanner, $this->namespace_name);
        }
        // Real files scanned during stub registration keep real-class flags;
        // only a class a stub already defined keeps the stub flags.
        if ($is_stub_file || !$is_overriding_stub) {
            $storage->setFlag(ClassLikeStorage::USER_DEFINED, !$is_stub_file);
            $storage->setFlag(ClassLikeStorage::STUBBED, $is_stub_file);
        }
        $storage->aliases = $this->aliases;

        if ($node instanceof PhpParser\Node\Stmt\Class_) {
            $storage->setFlag(ClassLikeStorage::ABSTRACT, $node->isAbstract() || (($storage->flags & ClassLikeStorage::ABSTRACT) !== 0 && !$is_replacing_reflection));
            $storage->setFlag(ClassLikeStorage::FINAL, $node->isFinal() || (($storage->flags & ClassLikeStorage::FINAL) !== 0 && !$is_replacing_reflection));
            $storage->setFlag(ClassLikeStorage::FINAL_FROM_DOCBLOCK, ($storage->flags & ClassLikeStorage::FINAL_FROM_DOCBLOCK) !== 0 && !$node->isFinal());
            $storage->setFlag(ClassLikeStorage::ANONYMOUS, $node->name === null);
            $storage->setFlag(ClassLikeStorage::READONLY, $node->isReadonly() || ($storage->flags & ClassLikeStorage::READONLY) !== 0);

            $this->codebase->classlikes->addFullyQualifiedClassName($fq_classlike_name, $this->file_path);

            if ($node->extends) {
                $parent_fqcln = $this->getExtendedClassLike(
                    ClassLikeAnalyzer::getFQCLNFromNameObject($node->extends, $this->aliases),
                    $this->file_scanner->will_analyze,
                );
                $parent_fqcln_lc = strtolower($parent_fqcln);
                $storage->parent_class = $parent_fqcln;
                $storage->parent_classes[$parent_fqcln_lc] = $parent_fqcln;
                $this->file_storage->required_classes[$parent_fqcln_lc] = $parent_fqcln;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Interface_) {
            $storage->setFlag(ClassLikeStorage::IS_INTERFACE, true);
            $this->codebase->classlikes->addFullyQualifiedInterfaceName($fq_classlike_name, $this->file_path);

            foreach ($node->extends as $interface) {
                $interface_fqcln = $this->getExtendedClassLike(
                    ClassLikeAnalyzer::getFQCLNFromNameObject($interface, $this->aliases),
                );
                $interface_fqcln_lc = strtolower($interface_fqcln);
                $storage->parent_interfaces[$interface_fqcln_lc] = $interface_fqcln;
                $storage->ownDetails()->direct_interface_parents[$interface_fqcln_lc] = $interface_fqcln;
                $this->file_storage->required_interfaces[$interface_fqcln_lc] = $interface_fqcln;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Trait_) {
            $storage->setFlag(ClassLikeStorage::IS_TRAIT, true);
            $this->codebase->classlikes->addFullyQualifiedTraitName($fq_classlike_name, $this->file_path);
        } elseif ($node instanceof PhpParser\Node\Stmt\Enum_) {
            $storage->setFlag(ClassLikeStorage::IS_ENUM, true);
            $storage->setFlag(ClassLikeStorage::FINAL, true);

            if ($node->scalarType) {
                if ($node->scalarType->name === 'string' || $node->scalarType->name === 'int') {
                    $storage->setDetail('enum_type', $node->scalarType->name);
                    $storage->class_implements['backedenum'] = 'BackedEnum';
                    $storage->direct_class_interfaces['backedenum'] = 'BackedEnum';
                    $this->file_storage->required_interfaces['backedenum'] = 'BackedEnum';
                    $this->codebase->scanner->queueClassLikeForScanning('BackedEnum');
                    $storage->declaring_method_ids['from'] = new MethodIdentifier('BackedEnum', 'from');
                    $storage->appearing_method_ids['from'] = $storage->declaring_method_ids['from'];
                    $storage->declaring_method_ids['tryfrom'] = new MethodIdentifier(
                        'BackedEnum',
                        'tryfrom',
                    );
                    $storage->appearing_method_ids['tryfrom'] = $storage->declaring_method_ids['tryfrom'];
                } else {
                    IssueBuffer::maybeAdd(
                        new InvalidEnumBackingType(
                            'Enums cannot be backed by ' . $node->scalarType->name . ', string or int expected',
                            new CodeLocation($this->file_scanner, $node->scalarType),
                            $fq_classlike_name,
                        ),
                    );
                    $this->file_storage->setFlag(FileStorage::HAS_VISITOR_ISSUES, true);
                    $storage->setFlag(ClassLikeStorage::HAS_VISITOR_ISSUES, true);
                }
            }

            $this->codebase->scanner->queueClassLikeForScanning('UnitEnum');
            $storage->class_implements['unitenum'] = 'UnitEnum';
            $storage->direct_class_interfaces['unitenum'] = 'UnitEnum';
            $this->file_storage->required_interfaces['unitenum'] = 'UnitEnum';

            $storage->declaring_method_ids['cases'] = new MethodIdentifier(
                'UnitEnum',
                'cases',
            );
            $storage->appearing_method_ids['cases'] = $storage->declaring_method_ids['cases'];

            $this->codebase->classlikes->addFullyQualifiedEnumName($fq_classlike_name, $this->file_path);
        } else {
            throw new UnexpectedValueException('Unknown classlike type');
        }

        if ($node instanceof PhpParser\Node\Stmt\Class_ || $node instanceof PhpParser\Node\Stmt\Enum_) {
            foreach ($node->implements as $interface) {
                $interface_fqcln = ClassLikeAnalyzer::getFQCLNFromNameObject($interface, $this->aliases);
                $interface_fqcln_lc = strtolower($interface_fqcln);
                $this->codebase->scanner->queueClassLikeForScanning($interface_fqcln);
                $storage->class_implements[$interface_fqcln_lc] = $interface_fqcln;
                $storage->direct_class_interfaces[$interface_fqcln_lc] = $interface_fqcln;
                $this->file_storage->required_interfaces[$interface_fqcln_lc] = $interface_fqcln;
            }
        }

        $docblock_info = null;
        $report_error = static function (
            DocblockParseException $e,
        ) use (
            $storage,
            $fq_classlike_name,
            $docblock_location,
        ): void {
            self::addDocblockIssue($storage, $e, $fq_classlike_name, $docblock_location);
        };

        if ($doc_comment) {
            try {
                $docblock_info = ClassLikeDocblockParser::parse($doc_comment);

                foreach ($docblock_info->errors as $e) {
                    $report_error($e);
                }

                $this->type_aliases += $this->getImportedTypeAliases(
                    $docblock_info->imported_types,
                    $storage,
                    $fq_classlike_name,
                );
            } catch (DocblockParseException $e) {
                $report_error($e);
            }

            // Keep the stubbed definition loaded on every version for analysis, but record the
            // version that introduced the class (from an `@since x.y` tag in a stub file) so its
            // use is reported as undefined when analysing an older PHP version without a polyfill.
            if ($docblock_info && !$is_overriding_stub && $this->codebase->register_stub_files) {
                $storage->setDetail('since_php_version_id', DocComment::parsePreservingLength($doc_comment, true)
                    ->parseSincePhpVersionId($this->file_path) ?? $storage->details?->since_php_version_id);
            }
        }

        foreach ($node->getComments() as $comment) {
            if (!$comment instanceof PhpParser\Comment\Doc) {
                continue;
            }

            // like `@psalm-type`, an import is read from any docblock before the class, not only from the last one
            if ($comment !== $doc_comment
                && (str_contains($comment->getText(), '@psalm-import-type')
                    || str_contains($comment->getText(), '@phpstan-import-type'))
            ) {
                $this->type_aliases = self::addTypeAliases($this->type_aliases, $this->getImportedTypeAliases(
                    ClassLikeDocblockParser::getImportedTypes(
                        DocComment::parsePreservingLength($comment, true),
                        $comment,
                        $report_error,
                    ),
                    $storage,
                    $fq_classlike_name,
                ));
            }

            $class_line_location = new CodeLocation($this->file_scanner, $node, null, true);

            $type_aliases = self::getTypeAliasesFromComment(
                $comment,
                $this->aliases,
                $this->type_aliases,
                $fq_classlike_name,
                static function (DocblockParseException $e) use ($storage, $class_line_location): void {
                    $storage->ownDetails()->docblock_issues[] = new InvalidDocblock($e->getMessage(), $class_line_location);
                },
            );

            // a recursive alias, or one with templates, is named where it is used, like an imported one
            $used_type_aliases = $type_aliases;

            foreach ($type_aliases as $alias_name => $type_alias) {
                if ($type_alias->is_recursive || $type_alias->template_params !== []) {
                    $used_type_aliases[$alias_name] = new LinkableTypeAlias(
                        $fq_classlike_name,
                        $alias_name,
                        0,
                        0,
                        0,
                        null,
                        $type_alias->is_refused,
                    );
                }
            }

            $this->type_aliases = self::addTypeAliases($this->type_aliases, $used_type_aliases);
            $this->classlike_type_aliases = self::addTypeAliases($this->classlike_type_aliases, $type_aliases);
        }

        if ($docblock_info && $doc_comment) {
            if ($docblock_info->stub_override && !$is_classlike_overridden) {
                throw new InvalidClasslikeOverrideException(
                    'Class/interface/trait ' . $fq_classlike_name . ' is marked as stub override,'
                    . ' but no original counterpart found',
                );
            }

            if ($docblock_info->templates) {
                $this->declareTemplates($storage, $docblock_info, $fq_classlike_name, $docblock_location);
            }

            foreach ($docblock_info->template_extends as $extended_class_name) {
                $this->extendTemplatedType($storage, $node, $extended_class_name);
            }

            foreach ($docblock_info->template_implements as $implemented_class_name) {
                $this->implementTemplatedType($storage, $node, $implemented_class_name);
            }

            if ($docblock_info->yield) {
                try {
                    $yield_type = $this->parseDocblockType(
                        $docblock_info->yield,
                        $storage->template_types ?? [],
                        true,
                    );
                    /** @psalm-suppress UnusedMethodCall */
                    $yield_type->queueClassLikesForScanning(
                        $this->codebase,
                        $this->file_storage,
                        $storage->template_types ?: [],
                    );

                    $storage->setDetail('yield', $yield_type);
                } catch (TypeParseTreeException $e) {
                    self::addDocblockIssue($storage, $e, $fq_classlike_name, $docblock_location);
                }
            }

            if ($docblock_info->extension_requirement !== null) {
                try {
                    [$storage->ownDetails()->extension_requirement, $storage->ownDetails()->extension_requirement_type]
                        = $this->parseRequirement($docblock_info->extension_requirement);
                } catch (TypeParseTreeException $e) {
                    self::addDocblockIssue($storage, $e, $fq_classlike_name, $docblock_location);
                }
            }

            foreach ($docblock_info->implementation_requirements as $implementation_requirement) {
                try {
                    [$requirement_name, $requirement_type] = $this->parseRequirement($implementation_requirement);

                    $storage->ownDetails()->implementation_requirements[] = $requirement_name;

                    if ($requirement_type !== null) {
                        $storage->ownDetails()->implementation_requirement_types[$requirement_name] = $requirement_type;
                    }
                } catch (TypeParseTreeException $e) {
                    self::addDocblockIssue($storage, $e, $fq_classlike_name, $docblock_location);
                }
            }

            $storage->setMagic('sealed_properties', $docblock_info->sealed_properties ?? $storage->magic?->sealed_properties);
            $storage->setFlag(ClassLikeStorage::EXPLICITLY_SEALED_PROPERTIES, $docblock_info->explicitly_sealed_properties
                || (($storage->flags & ClassLikeStorage::EXPLICITLY_SEALED_PROPERTIES) !== 0 && $docblock_info->sealed_properties !== false));
            $storage->setMagic('sealed_methods', $docblock_info->sealed_methods ?? $storage->magic?->sealed_methods);
            $storage->setFlag(ClassLikeStorage::EXPLICITLY_SEALED_METHODS, $docblock_info->explicitly_sealed_methods
                || (($storage->flags & ClassLikeStorage::EXPLICITLY_SEALED_METHODS) !== 0 && $docblock_info->sealed_methods !== false));

            if ($docblock_info->inheritors) {
                try {
                    $storage->setDetail('inheritors', $this->parseDocblockType(
                        $docblock_info->inheritors,
                        $storage->template_types ?? [],
                        true,
                        $fq_classlike_name,
                    ));
                } catch (TypeParseTreeException $e) {
                    $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                        '@psalm-inheritors contains invalid reference:' . $e->getMessage(),
                        $docblock_location,
                    );
                }
            }

            foreach ($docblock_info->properties as $property) {
                try {
                    $pseudo_property_type = $this->parseDocblockType(
                        $property['type'],
                        $this->class_template_types,
                        true,
                        $fq_classlike_name,
                        $storage->parent_class,
                    );
                    /** @psalm-suppress UnusedMethodCall */
                    $pseudo_property_type->queueClassLikesForScanning(
                        $this->codebase,
                        $this->file_storage,
                        $storage->template_types ?: [],
                    );

                    if ($property['tag'] !== 'property-read') {
                        $storage->ownMagic()->pseudo_property_set_types[$property['name']] = $pseudo_property_type;
                        $storage->ownMagic()->declared_pseudo_property_set_names[$property['name']] = true;
                    }

                    if ($property['tag'] !== 'property-write') {
                        $storage->ownMagic()->pseudo_property_get_types[$property['name']] = $pseudo_property_type;
                        $storage->ownMagic()->declared_pseudo_property_get_names[$property['name']] = true;
                    }
                } catch (TypeParseTreeException $e) {
                    self::addDocblockIssue($storage, $e, $fq_classlike_name, $docblock_location);
                }
            }

            // of this docblock only: the `@method`s of a stub replace those of the class it stubs
            $seen_pseudo_methods = ['static' => [], 'instance' => []];

            $pseudo_methods = $this->parsePseudoMethods($node, $doc_comment, $docblock_info, $report_error);

            // a method whose tag can't be read would be undefined in a sealed class
            if ($pseudo_methods !== [] && count($pseudo_methods) === count($docblock_info->methods)) {
                $storage->ownMagic()->sealed_methods ??= true;
            }

            foreach ($pseudo_methods as [$method, $is_psalm_tag]) {
                $functionlike_node_scanner = new FunctionLikeNodeScanner(
                    $this->codebase,
                    $this->file_scanner,
                    $this->file_storage,
                    $this->aliases,
                    $this->type_aliases,
                    $this->storage,
                    [],
                );

                /** @var MethodStorage */
                $pseudo_method_storage = $functionlike_node_scanner->start($method, true);
                $lc_method_name = strtolower($method->name->name);

                // a pseudo-method is never analysed: its docblock issues are the class's
                $storage->setDetail('docblock_issues', [
                    ...($storage->details?->docblock_issues ?? []),
                    ...($pseudo_method_storage->details?->docblock_issues ?? []),
                ]);

                if (($pseudo_method_storage->flags & FunctionLikeStorage::IS_STATIC) !== 0) {
                    [$overloads, $seen_pseudo_methods['static']] = self::addPseudoMethodOverload(
                        $storage->magic?->pseudo_static_method_overloads ?? [],
                        $storage->magic?->pseudo_static_methods ?? [],
                        $seen_pseudo_methods['static'],
                        $lc_method_name,
                        $pseudo_method_storage,
                        $is_psalm_tag,
                    );
                    $storage->setMagic('pseudo_static_method_overloads', $overloads);

                    $storage->ownMagic()->pseudo_static_methods[$lc_method_name] = $pseudo_method_storage;
                    $storage->ownMagic()->declaring_pseudo_static_method_ids[$lc_method_name] = new MethodIdentifier(
                        $fq_classlike_name,
                        $lc_method_name,
                    );
                } else {
                    [$overloads, $seen_pseudo_methods['instance']] = self::addPseudoMethodOverload(
                        $storage->magic?->pseudo_method_overloads ?? [],
                        $storage->magic?->pseudo_methods ?? [],
                        $seen_pseudo_methods['instance'],
                        $lc_method_name,
                        $pseudo_method_storage,
                        $is_psalm_tag,
                    );
                    $storage->setMagic('pseudo_method_overloads', $overloads);

                    $storage->ownMagic()->pseudo_methods[$lc_method_name] = $pseudo_method_storage;
                    $storage->ownMagic()->declaring_pseudo_method_ids[$lc_method_name] = new MethodIdentifier(
                        $fq_classlike_name,
                        $lc_method_name,
                    );
                }
            }

            $storage->setFlag(ClassLikeStorage::DEPRECATED, $docblock_info->deprecated || ($storage->flags & ClassLikeStorage::DEPRECATED) !== 0);
            $storage->setDetail('named_arguments', $docblock_info->named_arguments ?? $storage->details?->named_arguments);

            if (count($docblock_info->psalm_internal) !== 0) {
                $storage->internal = $docblock_info->psalm_internal;
            } elseif ($docblock_info->internal && $this->aliases->namespace) {
                $storage->internal = [NamespaceAnalyzer::getNameSpaceRoot($this->aliases->namespace)];
            }

            if ($docblock_info->final && ($storage->flags & ClassLikeStorage::FINAL) === 0) {
                $storage->setFlag(ClassLikeStorage::FINAL, true);
                $storage->setFlag(ClassLikeStorage::FINAL_FROM_DOCBLOCK, true);
            }

            if ($docblock_info->consistent_constructor) {
                $storage->setFlag(ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE, true);
                $has_constructor = false;

                foreach ($node->stmts as $stmt) {
                    if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod
                        && $stmt->name->name === '__construct'
                    ) {
                        $has_constructor = true;
                        break;
                    }
                }

                if (!$has_constructor) {
                    self::registerEmptyConstructor($storage);
                }
            }

            $storage->setFlag(ClassLikeStorage::ENFORCE_TEMPLATE_INHERITANCE, $docblock_info->consistent_templates
                || ($storage->flags & ClassLikeStorage::ENFORCE_TEMPLATE_INHERITANCE) !== 0);

            foreach ($docblock_info->mixins as $mixin) {
                try {
                    $mixin_type = $this->parseDocblockType(
                        $mixin,
                        $this->class_template_types,
                        true,
                        $fq_classlike_name,
                    );
                } catch (TypeParseTreeException $e) {
                    self::addDocblockIssue($storage, $e, $fq_classlike_name, $docblock_location);

                    continue;
                }

                /** @psalm-suppress UnusedMethodCall */
                $mixin_type->queueClassLikesForScanning(
                    $this->codebase,
                    $this->file_storage,
                    $storage->template_types ?: [],
                );

                if ($mixin_type->isSingleAtomic()) {
                    $mixin_type = $mixin_type->getSingleAtomic();

                    if ($mixin_type instanceof TNamedObject) {
                        /** @psalm-suppress InaccessibleProperty We just created this type, which can't be a constant */
                        $mixin_type->offset_start = $mixin_type->offset_end = null;
                        $storage->ownMagic()->namedMixins[] = $mixin_type;
                        $storage->ownMagic()->declaredMixins[] = $mixin_type;
                    }

                    if ($mixin_type instanceof TTemplateParam) {
                        $storage->ownMagic()->templatedMixins[] = $mixin_type;
                        $storage->ownMagic()->declaredMixins[] = $mixin_type;
                    }
                }
            }

            $deferred_capabilities = [];

            foreach ($docblock_info->capabilities_expressions as $capabilities_expression) {
                try {
                    $resolved = CapabilitiesExpressionResolver::resolve(
                        $capabilities_expression,
                        $this->aliases,
                        $storage->template_types ?? [],
                        $this->type_aliases,
                        $fq_classlike_name,
                    );

                    if ($resolved instanceof Union) {
                        $deferred_capabilities[] = $resolved;
                    } else {
                        $docblock_info->capabilities |= $resolved;
                    }
                } catch (TypeParseTreeException $e) {
                    $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                        'Invalid @psalm-capabilities tag: ' . $e->getMessage() . ' in docblock for '
                        . $fq_classlike_name,
                        $docblock_location,
                    );
                }
            }

            if ($deferred_capabilities !== []) {
                // imported type aliases: the populator applies them to $storage->capabilities
                $storage->setDetail('capabilities_type', CapabilitiesExpressionResolver::deferred(
                    $docblock_info->capabilities,
                    $deferred_capabilities,
                ));
            } else {
                $storage->capabilities = $docblock_info->capabilities & $storage->capabilities;
            }
            $storage->setFlag(ClassLikeStorage::HAS_MUTATIONS_ANNOTATION, $docblock_info->has_mutations_annotation
                || ($storage->flags & ClassLikeStorage::HAS_MUTATIONS_ANNOTATION) !== 0);
            // `@psalm-capabilities pure` and `@psalm-capabilities read-props` are specialized like
            // the `@psalm-pure` and `@psalm-mutation-free` they spell
            $storage->setFlag(ClassLikeStorage::TAINT_SPECIALIZE, $docblock_info->taint_specialize || ($storage->flags & ClassLikeStorage::TAINT_SPECIALIZE) !== 0);
            $storage->setFlag(ClassLikeStorage::CLI_ONLY, $docblock_info->cli_only || ($storage->flags & ClassLikeStorage::CLI_ONLY) !== 0);

            if ($docblock_info->cli_only_instances) {
                if ($node instanceof PhpParser\Node\Stmt\Class_) {
                    $storage->setFlag(ClassLikeStorage::CLI_ONLY_INSTANCES, true);
                } else {
                    $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                        '@psalm-cli-only-instances is only allowed on a class, not on ' . $fq_classlike_name,
                        $docblock_location,
                    );
                }
            }
            $storage->setDetail('taint_property_bag', $docblock_info->taint_property_bag ?? $storage->details?->taint_property_bag);
            $storage->setFlag(ClassLikeStorage::SPECIALIZE_INSTANCE, ($storage->flags & ClassLikeStorage::SPECIALIZE_INSTANCE) !== 0
                || $docblock_info->taint_specialize
                || ($docblock_info->has_mutations_annotation
                    && $deferred_capabilities === []
                    && Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $docblock_info->capabilities)));

            $storage->setFlag(ClassLikeStorage::OVERRIDE_PROPERTY_VISIBILITY, $docblock_info->override_property_visibility
                || ($storage->flags & ClassLikeStorage::OVERRIDE_PROPERTY_VISIBILITY) !== 0);
            $storage->setFlag(ClassLikeStorage::OVERRIDE_METHOD_VISIBILITY, $docblock_info->override_method_visibility
                || ($storage->flags & ClassLikeStorage::OVERRIDE_METHOD_VISIBILITY) !== 0);

            $storage->setDetail('suppressed_issues', $docblock_info->suppressed_issues);
            $storage->setDetail('docblock_suppressed_issues', $docblock_info->suppressed_issues);

            if ($docblock_info->description) {
                $storage->description = $docblock_info->description;
            }

            $storage->setFlag(ClassLikeStorage::PUBLIC_API, $docblock_info->public_api || ($storage->flags & ClassLikeStorage::PUBLIC_API) !== 0);
        }

        foreach ($node->stmts as $node_stmt) {
            if ($node_stmt instanceof PhpParser\Node\Stmt\ClassConst) {
                $this->visitClassConstDeclaration($node_stmt, $storage, $fq_classlike_name);
            } elseif ($node_stmt instanceof PhpParser\Node\Stmt\EnumCase
                && $node instanceof PhpParser\Node\Stmt\Enum_
            ) {
                $this->visitEnumDeclaration(
                    $node_stmt,
                    $storage,
                    $fq_classlike_name,
                );
            }
        }

        if (($storage->flags & ClassLikeStorage::IS_ENUM) !== 0) {
            $name_types = [];
            $values_types = [];
            foreach ($storage->details?->enum_cases ?? [] as $name => $enum_case_storage) {
                $name_types[] = Type::getAtomicStringFromLiteral($name);
                if ($storage->details?->enum_type !== null
                    && $enum_case_storage->value !== null) {
                    if ($enum_case_storage->value instanceof UnresolvedConstantComponent) {
                        // backed enum with a type yet unknown
                        $values_types[] = new Type\Atomic\TMixed;
                    } else {
                        $values_types[] = $enum_case_storage->value;
                    }
                }
            }
            if ($name_types !== []) {
                $storage->declaring_property_ids['name'] = $storage->name;
                $storage->appearing_property_ids['name'] = "{$storage->name}::\$name";
                $storage->properties['name'] = new PropertyStorage();
                $storage->properties['name']->type = new Union($name_types);
            }
            if ($values_types !== []) {
                $storage->declaring_property_ids['value'] = $storage->name;
                $storage->appearing_property_ids['value'] = "{$storage->name}::\$value";
                $storage->properties['value'] = new PropertyStorage();
                $storage->properties['value']->type = new Union($values_types);
            }
        }

        foreach ($node->stmts as $node_stmt) {
            if ($node_stmt instanceof PhpParser\Node\Stmt\Property) {
                $this->visitPropertyDeclaration($node_stmt, $storage, $fq_classlike_name);
            }
        }

        $docblock_has_mutations_annotation = ($storage->flags & ClassLikeStorage::HAS_MUTATIONS_ANNOTATION) !== 0;

        foreach ($node->attrGroups as $attr_group) {
            foreach ($attr_group->attrs as $attr) {
                $attribute = AttributeResolver::resolve(
                    $this->codebase,
                    $this->file_scanner,
                    $this->file_storage,
                    $this->aliases,
                    $attr,
                    $storage->name,
                );

                if (AttributeResolver::isDeprecation($attribute->fq_class_name)) {
                    $storage->setFlag(ClassLikeStorage::DEPRECATED, true);
                }

                if ($attribute->fq_class_name === 'Deprecated') {
                    foreach ($attribute->args as $i => $arg) {
                        if (($arg->name ?? ($i === 0 ? 'message' : null)) === 'message'
                            && $arg->type instanceof Union
                            && $arg->type->isSingleStringLiteral()
                        ) {
                            $message = $arg->type->getSingleStringLiteral()->value;

                            if ($message !== '') {
                                $storage->setDetail('deprecated_message', $message);
                            }
                        }
                    }
                }

                if ($attribute->fq_class_name === 'Psalm\\Internal' && !$storage->internal) {
                    $storage->internal = [NamespaceAnalyzer::getNameSpaceRoot($fq_classlike_name)];
                }

                // the PhpStorm attribute gives way to a purity tag of the docblock
                if ($attribute->fq_class_name === 'Psalm\\Immutable'
                    || ($attribute->fq_class_name === 'JetBrains\\PhpStorm\\Immutable'
                        && !$docblock_has_mutations_annotation)
                ) {
                    $storage->capabilities = Capabilities::MUTATION_FREE & $storage->capabilities;
                    $storage->setFlag(ClassLikeStorage::HAS_MUTATIONS_ANNOTATION, true);
                }

                if ($attribute->fq_class_name === 'Psalm\\ExternalMutationFree') {
                    $storage->capabilities = Capabilities::EXTERNAL_MUTATION_FREE & $storage->capabilities;
                    $storage->setFlag(ClassLikeStorage::HAS_MUTATIONS_ANNOTATION, true);
                }

                if ($attribute->fq_class_name === 'AllowDynamicProperties' && ($storage->flags & ClassLikeStorage::READONLY) !== 0) {
                    $this->file_storage->scan_issues[] = new InvalidAttribute(
                        'Readonly classes cannot have dynamic properties',
                        new CodeLocation($this->file_scanner, $attr, null, true),
                    );
                    continue;
                }

                $storage->attributes[] = $attribute;
            }
        }

        return null;
    }

    private function declareTemplates(
        ClassLikeStorage $storage,
        ClassLikeDocblockComment $docblock_info,
        string $fq_classlike_name,
        CodeLocation $docblock_location,
    ): void {
        $storage->template_types = [];

        // purity templates come after the type templates, whatever their order in the
        // docblock: their arguments are written apart (`Foo[pure]<int>`) and appended
        $purity_templates = $docblock_info->purity_templates;
        usort(
            $docblock_info->templates,
            static fn(TemplateTag $l, TemplateTag $r): int
                => in_array($l->name, $purity_templates, true) <=> in_array($r->name, $purity_templates, true),
        );

        // but the bounds of the type templates may use them (`TIterator as Traversable[P]<K, V>`):
        // their own bounds are capability sets, which use no other template
        $purity_template_types = [];

        // a bound may name a template declared after it
        $declared_template_types = [];

        foreach ($docblock_info->templates as $template) {
            $declared_template_types[$template->name] = [$fq_classlike_name => Type::getMixed()];

            if (in_array($template->name, $purity_templates, true) && $template->upper_bound !== null) {
                try {
                    $purity_template_types[$template->name] = [
                        $fq_classlike_name => $this->parseDocblockType(
                            CommentAnalyzer::sanitizeDocblockType($template->upper_bound),
                            [],
                        ),
                    ];
                } catch (TypeParseTreeException) {
                    // reported below
                }
            }
        }

        $dependent_bounds = [];

        foreach ($docblock_info->templates as $i => $template) {
            $template_name = $template->name;

            $storage->ownDetails()->template_covariants[$i] = $template->variance === TemplateVariance::Covariant;

            if ($template->variance === TemplateVariance::Contravariant) {
                $storage->ownDetails()->template_contravariants[$i] = true;
            }

            if ($template->upper_bound === null) {
                $storage->template_types[$template_name][$fq_classlike_name] = Type::getMixed();
                continue;
            }

            // an invalid bound is reported, and the template stays declared with its default bound
            $storage->template_types[$template_name] = [
                $fq_classlike_name => in_array($template_name, $purity_templates, true)
                    ? Type::parseString('impure')
                    : Type::getMixed(),
            ];

            if (trim($template->upper_bound) === '') {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock('Template missing as type', $docblock_location);
                continue;
            }

            try {
                $type_string = ClassLikeDocblockParser::getTagType($template->upper_bound);
                $template_type = $this->parseDocblockType(
                    $type_string,
                    $storage->template_types + $purity_template_types + $declared_template_types,
                );
            } catch (DocblockParseException | TypeParseTreeException $e) {
                self::addDocblockIssue($storage, $e, $fq_classlike_name, $docblock_location);

                continue;
            }

            $template_type = FromDocblockSetter::markResources($template_type);

            $other_templates = array_map(
                preg_quote(...),
                array_diff(array_column($docblock_info->templates, 'name'), [$template_name]),
            );

            if ($other_templates !== []
                && preg_match('/\\b(?:' . implode('|', $other_templates) . ')\\b/', $type_string)
            ) {
                $dependent_bounds[$template_name] = $type_string;
            }

            // a class named only in the bound (`@template TArr of array{a: stdClass}`) is read where
            // the template is read through its bound
            (new TypeScanner(
                $this->codebase->scanner,
                $this->file_storage,
                $storage->template_types + $purity_template_types,
            ))->traverse($template_type);

            $storage->template_types[$template_name] = [
                $fq_classlike_name => $template_type,
            ];
        }

        // a bound read another template before that template's own bound was final
        for ($pass = count($dependent_bounds); $pass > 0; $pass--) {
            $settled = true;

            foreach ($dependent_bounds as $template_name => $type_string) {
                try {
                    $bound = $this->parseDocblockType($type_string, $storage->template_types + $purity_template_types);
                } catch (TypeParseTreeException) {
                    continue;
                }

                $bound = FromDocblockSetter::markResources($bound);

                if ($bound->getId() !== $storage->template_types[$template_name][$fq_classlike_name]->getId()) {
                    $storage->template_types[$template_name] = [$fq_classlike_name => $bound];
                    $settled = false;
                }
            }

            if ($settled) {
                break;
            }
        }

        $this->class_template_types = $storage->template_types;

        $storage->setDetail('purity_templates', array_fill_keys($purity_templates, true));

        [$storage->ownDetails()->template_defaults, $storage->ownDetails()->template_default_locations, $default_issues]
            = TemplateDefaults::parseDefaults(
                $docblock_info->templates,
                $storage->template_types,
                $storage->template_types,
                $storage->details?->purity_templates ?? [],
                $this->aliases,
                $this->type_aliases,
                $fq_classlike_name,
                $storage->parent_class,
                $docblock_location,
                $fq_classlike_name,
                new TypeScanner($this->codebase->scanner, $this->file_storage, $storage->template_types),
            );
        $storage->setDetail('docblock_issues', [...($storage->details?->docblock_issues ?? []), ...$default_issues]);

        // a stub declaring the templates of a class it overrides replaces their lower bounds too
        [$storage->ownDetails()->type_template_lower_bounds, $lower_bound_issues] = TemplateLowerBoundDeclaration::parse(
            $docblock_info->templates,
            $storage->template_types,
            $storage->template_types,
            $this->aliases,
            $this->type_aliases,
            $fq_classlike_name,
            $storage->parent_class,
            $docblock_location,
            $fq_classlike_name,
            new TypeScanner($this->codebase->scanner, $this->file_storage, $storage->template_types),
        );
        $storage->setDetail('docblock_issues', [...($storage->details?->docblock_issues ?? []), ...$lower_bound_issues]);

        foreach ($purity_templates as $purity_template) {
            try {
                $this->declarePurityTemplateBounds(
                    $storage,
                    $docblock_info,
                    $purity_template,
                    $fq_classlike_name,
                    $docblock_location,
                );
            } catch (TypeParseTreeException $e) {
                self::addDocblockIssue($storage, $e, $fq_classlike_name, $docblock_location);
            }
        }
    }

    /**
     * Checks the upper bound of a purity template, and records its lower bound and its default
     *
     * @throws TypeParseTreeException
     */
    private function declarePurityTemplateBounds(
        ClassLikeStorage $storage,
        ClassLikeDocblockComment $docblock_info,
        string $purity_template,
        string $fq_classlike_name,
        CodeLocation $docblock_location,
    ): void {
        $bound = $storage->template_types[$purity_template][$fq_classlike_name] ?? null;

        if ($bound !== null && !Capabilities::isPurityType($bound)) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                'The bound of the purity template ' . $purity_template . ' must be a set of'
                . ' capabilities (e.g. write-props|io), ' . $bound->getId() . ' given, in docblock for '
                . $fq_classlike_name,
                $docblock_location,
            );
        }

        if (isset($docblock_info->purity_template_lower_bounds[$purity_template])) {
            $lower = $this->parseDocblockType(
                $docblock_info->purity_template_lower_bounds[$purity_template],
                $this->class_template_types,
            );

            $lower_capabilities = Capabilities::fromType($lower);

            if (!Capabilities::isPurityType($lower)
                || ($bound !== null
                    && !Capabilities::allowsAnyOf(Capabilities::fromType($bound), $lower_capabilities))
            ) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    'The lower bound of the purity template ' . $purity_template . ' must be a set'
                    . ' of capabilities within its upper bound, ' . $lower->getId()
                    . ' given, in docblock for ' . $fq_classlike_name,
                    $docblock_location,
                );

                return;
            }

            $storage->ownDetails()->template_lower_bounds[$purity_template] = $lower_capabilities;
        }

        if (!isset($docblock_info->purity_template_defaults[$purity_template])) {
            // without a default, a purity argument left out (`Box<int>`) stands for the
            // template's upper bound
            if ($bound !== null && Capabilities::isPurityType($bound)) {
                $storage->ownDetails()->template_defaults[$purity_template] = $bound;
            }

            return;
        }

        $default = $this->parseDocblockType(
            $docblock_info->purity_template_defaults[$purity_template],
            $this->class_template_types,
        );

        if (!Capabilities::isPurityType($default)
            || ($bound !== null
                && !Capabilities::allowsAnyOf(
                    Capabilities::fromType($bound),
                    Capabilities::fromType($default),
                ))
            || !Capabilities::allowsAnyOf(
                Capabilities::fromType($default),
                $storage->details?->template_lower_bounds[$purity_template] ?? Capabilities::NONE,
            )
        ) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                'The default of the purity template ' . $purity_template . ' must be a set of'
                . ' capabilities within its bounds, ' . $default->getId() . ' given, in docblock for '
                . $fq_classlike_name,
                $docblock_location,
            );

            return;
        }

        $storage->ownDetails()->template_defaults[$purity_template] = $default;
    }

    /**
     * The `@method`s of the docblock of $node, and whether each is a `@psalm-method`
     *
     * @param Closure(DocblockParseException): void $report what to do with a malformed one
     * @return list<array{ClassMethod, bool}>
     */
    private function parsePseudoMethods(
        PhpParser\Node\Stmt\ClassLike $node,
        PhpParser\Comment\Doc $doc_comment,
        ClassLikeDocblockComment $docblock_info,
        Closure $report,
    ): array {
        if ($docblock_info->methods === []) {
            return [];
        }

        // the purity templates of the class, for `Closure[P]` in a signature: only their names matter here, the types
        // are printed back into the docblock of a pseudo-method
        $purity_template_map = array_fill_keys($docblock_info->purity_templates, ['' => Type::getImpure()]);
        // the class's other templates, for its parameter types
        $param_template_map = $purity_template_map
            + array_fill_keys(array_column($docblock_info->templates, 'name'), true);
        $type_alias_names = array_fill_keys(array_keys($this->type_aliases), true);

        $methods = [];

        foreach ($docblock_info->methods as ['entry' => $entry, 'offset' => $offset, 'psalm_tag' => $is_psalm_tag]) {
            try {
                $method = PseudoMethodParser::parse(
                    $this->codebase,
                    $this->aliases,
                    $node,
                    $doc_comment,
                    $entry,
                    $offset,
                    $purity_template_map,
                    $param_template_map,
                    $type_alias_names,
                );
            } catch (DocblockParseException $e) {
                $report($e);

                continue;
            }

            $methods[] = [$method, $is_psalm_tag];
        }

        return $methods;
    }

    private static function addDocblockIssue(
        ClassLikeStorage $storage,
        Exception $e,
        string $fq_classlike_name,
        CodeLocation $location,
    ): void {
        $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
            $e->getMessage() . ' in docblock for ' . $fq_classlike_name,
            $location,
        );
    }

    /**
     * The class-like an `extends` names, queued for scanning. A class_alias() that gives a name with a file of its own
     * to another class-like can only run where that file isn't loaded: which of the two exists is left to the
     * populator.
     */
    private function getExtendedClassLike(string $fq_classlike_name, bool $analyze_too = false): string
    {
        $aliased_classlike_name = $this->codebase->classlikes->getUnAliasedName($fq_classlike_name);

        if ($aliased_classlike_name !== $fq_classlike_name) {
            if (!isset($this->file_storage->details?->classlike_aliases[$fq_classlike_name])) {
                $this->codebase->scanner->doNotCacheCurrentFile();
            }
            $file_path = $this->codebase->config->getComposerFilePathForClassLike($fq_classlike_name);

            if ((is_string($file_path) && file_exists($file_path))
                || ($this->codebase->scanner->hasClassLikeFilePath(strtolower($fq_classlike_name))
                    && !$this->codebase->classlikes->isReplacedByAlias($fq_classlike_name))
            ) {
                $this->codebase->scanner->queueClassLikeForScanning($fq_classlike_name, $analyze_too);
                $this->codebase->scanner->queueClassLikeForScanning($aliased_classlike_name, $analyze_too, false);

                return $fq_classlike_name;
            }
        }

        $this->codebase->scanner->queueClassLikeForScanning($aliased_classlike_name, $analyze_too);

        return $aliased_classlike_name;
    }

    public function finish(PhpParser\Node\Stmt\ClassLike $node): ClassLikeStorage
    {
        if (!$this->storage) {
            throw new UnexpectedValueException(
                'Storage should exist in ' . $this->file_path . ' at ' . $node->getLine(),
            );
        }

        $classlike_storage = $this->storage;

        $fq_classlike_name = $classlike_storage->name;

        if (PropertyMap::inPropertyMap($fq_classlike_name)) {
            $mapped_properties = PropertyMap::getPropertyMap()[strtolower($fq_classlike_name)];

            foreach ($mapped_properties as $property_name => $public_mapped_property) {
                $property_storage = $classlike_storage->properties[$property_name] ??= new PropertyStorage();

                // Stubs are curated by hand and win over the map, like they do over the CallMap.
                // The map still corrects real sources (e.g. vendored php-parser nodes) and types merely
                // inferred from the constructor, which have no type location.
                $is_declared_by_stub = ($classlike_storage->flags & ClassLikeStorage::STUBBED) !== 0
                    && ($property_storage->type_location !== null || ($property_storage->flags & PropertyStorage::IS_PROMOTED) !== 0);
                $property_type = $is_declared_by_stub ? $property_storage->type : null;

                if ($property_type === null) {
                    $property_type = Type::parseString($public_mapped_property);

                    /** @psalm-suppress UnusedMethodCall */
                    $property_type->queueClassLikesForScanning($this->codebase, $this->file_storage);
                }

                $property_id = $fq_classlike_name . '::$' . $property_name;

                if ($property_id === 'DateInterval::$days') {
                    $property_type = $property_type->setProperties(['ignore_falsable_issues' => true]);
                }

                $property_storage->type = $property_type;

                $classlike_storage->declaring_property_ids[$property_name] = $fq_classlike_name;
                $classlike_storage->appearing_property_ids[$property_name] = $property_id;
            }
        }

        $converted_aliases = [];
        foreach ($this->classlike_type_aliases as $key => $type) {
            $used_type = $this->type_aliases[$key] ?? null;

            // the class uses an import of this name instead of a refused alias
            if ($type->is_refused && $used_type instanceof LinkableTypeAlias && $used_type->line_number !== 0) {
                continue;
            }

            try {
                $template_type_map = self::getTypeAliasTemplateTypeMap(
                    $type,
                    $fq_classlike_name,
                    $key,
                    $this->type_aliases,
                );
                $template_defining_class = ClassTypeAlias::getTemplateDefiningClass($fq_classlike_name, $key);
                $template_params = array_map(
                    static fn(array $bounds): Union => $bounds[$template_defining_class],
                    $template_type_map,
                );

                $union = TypeParser::parseTokens(
                    $type->replacement_tokens,
                    null,
                    $template_type_map,
                    $this->type_aliases,
                    true,
                );

                $converted_aliases[$key] = new ClassTypeAlias(
                    array_values($union->getAtomicTypes()),
                    $union->int_mask_bits,
                    $template_params,
                );
            } catch (TypeParseTreeException $e) {
                $classlike_storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    '@psalm-type ' . $key . ' contains invalid reference: ' . $e->getMessage(),
                    new CodeLocation($this->file_scanner, $node, null, true),
                );
            } catch (Exception) {
                $classlike_storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    '@psalm-type ' . $key . ' contains invalid references',
                    new CodeLocation($this->file_scanner, $node, null, true),
                );
            }
        }

        // `A = A|int` and `A = array<key-of<A>, int>` need the type they define
        $references = [];

        foreach ($converted_aliases as $key => $converted_alias) {
            $references[$key] = [];

            if ($converted_alias->replacement_atomic_types === []) {
                continue;
            }

            $aliases = TypeAliasCollector::getUnguardedTypeAliases($converted_alias->replacement_atomic_types);

            foreach ($aliases as $alias) {
                if ($alias->declaring_fq_classlike_name === $fq_classlike_name) {
                    $references[$key][$alias->alias_name] = true;
                }
            }
        }

        foreach (self::getSelfReferencingNames($references) as $key => $_) {
            $classlike_storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                'Invalid type alias ' . $key . ' provided: it can only refer to itself inside another type,'
                . ' like array<' . $key . '>',
                new CodeLocation($this->file_scanner, $node, null, true),
            );
        }

        $imports = [];

        foreach ($this->type_aliases as $alias_name => $type_alias) {
            // a recursive alias of the class itself is no import, and has no line
            if ($type_alias instanceof LinkableTypeAlias && $type_alias->line_number !== 0) {
                $this->file_storage->ownDetails()->type_imports[$fq_classlike_name][] = $type_alias;

                $import = new TTypeAlias($type_alias->declaring_fq_classlike_name, $type_alias->alias_name);
                $imports[$alias_name] = new ClassTypeAlias([$import], import: $import);
            }
        }

        $classlike_storage->setDetail('type_aliases', $converted_aliases + $imports + ($classlike_storage->details?->type_aliases ?? []));

        return $classlike_storage;
    }

    public function handleTraitUse(PhpParser\Node\Stmt\TraitUse $node): void
    {
        $storage = $this->storage;

        if (!$storage) {
            throw new UnexpectedValueException('bad');
        }

        foreach ($node->adaptations as $adaptation) {
            if ($adaptation instanceof PhpParser\Node\Stmt\TraitUseAdaptation\Precedence) {
                $method_name = strtolower($adaptation->method->name);

                foreach ($adaptation->insteadof as $excluded_trait) {
                    $excluded_fqcln = ClassLikeAnalyzer::getFQCLNFromNameObject($excluded_trait, $this->aliases);
                    $storage->ownDetails()->trait_excluded_methods[$method_name][strtolower($excluded_fqcln)] = true;
                }
            } elseif ($adaptation instanceof PhpParser\Node\Stmt\TraitUseAdaptation\Alias) {
                $old_name = strtolower($adaptation->method->name);
                $new_name = $old_name;

                if ($adaptation->newName) {
                    $new_name = strtolower($adaptation->newName->name);

                    if ($new_name !== $old_name) {
                        $storage->ownDetails()->trait_alias_map[$new_name] = $old_name;
                        $storage->ownDetails()->trait_alias_map_cased[$adaptation->newName->name] = $adaptation->method->name;

                        if ($adaptation->trait) {
                            $storage->ownDetails()->trait_alias_trait_map[$new_name] = strtolower(
                                ClassLikeAnalyzer::getFQCLNFromNameObject($adaptation->trait, $this->aliases),
                            );
                        }
                    }
                }

                $new_modifier = $adaptation->newModifier ?? 0;

                if (($new_modifier & Modifiers::VISIBILITY_MASK) !== 0) {
                    $storage->ownDetails()->trait_visibility_map[$new_name]
                        = PropertyVisibilityResolver::getVisibility($new_modifier);
                } elseif (($new_modifier & Modifiers::FINAL) !== 0) {
                    $storage->ownDetails()->trait_final_map[$new_name] = true;
                }
            }
        }

        foreach ($node->traits as $trait) {
            $trait_fqcln = ClassLikeAnalyzer::getFQCLNFromNameObject($trait, $this->aliases);
            $this->codebase->scanner->queueClassLikeForScanning($trait_fqcln, $this->file_scanner->will_analyze);
            $storage->used_traits[strtolower($trait_fqcln)] = $trait_fqcln;
            $this->file_storage->required_classes[strtolower($trait_fqcln)] = $trait_fqcln;
        }

        if ($node_comment = $node->getDocComment()) {
            $comments = DocComment::parsePreservingLength($node_comment, true);

            if (isset($comments->combined_tags['use'])) {
                foreach ($comments->combined_tags['use'] as $template_line) {
                    try {
                        $used_type = ClassLikeDocblockParser::getTagType($template_line);
                    } catch (DocblockParseException $e) {
                        self::addDocblockIssue(
                            $storage,
                            $e,
                            $storage->name,
                            new CodeLocation($this->file_scanner, $node, null, true),
                        );

                        continue;
                    }

                    $this->useTemplatedType($storage, $node, $used_type);
                }
            }

            if (isset($comments->combined_tags['extends']) || isset($comments->combined_tags['implements'])) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    'You must use @use or @template-use to parameterize traits',
                    new CodeLocation($this->file_scanner, $node, null, true),
                );
            }
        }
    }

    private function extendTemplatedType(
        ClassLikeStorage $storage,
        PhpParser\Node\Stmt\ClassLike $node,
        string $extended_class_name,
    ): void {
        $counts = $this->addTemplatedParents(
            $storage,
            $node,
            $extended_class_name,
            '@template-extends',
            'Extended class',
            'an extended class',
            $storage->parent_classes + $storage->parent_interfaces,
        );

        if ($counts !== []) {
            $storage->setDetail('template_type_extends_count', [...$storage->details?->template_type_extends_count ?? [], ...$counts]);
        }
    }

    private function implementTemplatedType(
        ClassLikeStorage $storage,
        PhpParser\Node\Stmt\ClassLike $node,
        string $implemented_class_name,
    ): void {
        $counts = $this->addTemplatedParents(
            $storage,
            $node,
            $implemented_class_name,
            '@template-implements',
            'Implemented class',
            'an implemented interface',
            $storage->class_implements,
        );

        if ($counts !== []) {
            $storage->setDetail('template_type_implements_count', [...$storage->details?->template_type_implements_count ?? [], ...$counts]);
        }
    }

    private function useTemplatedType(
        ClassLikeStorage $storage,
        PhpParser\Node\Stmt\TraitUse $node,
        string $used_class_name,
    ): void {
        $counts = $this->addTemplatedParents(
            $storage,
            $node,
            $used_class_name,
            '@template-use',
            'Used class',
            'a used trait',
            $storage->used_traits,
        );

        if ($counts !== []) {
            $storage->setDetail('template_type_uses_count', [...$storage->details?->template_type_uses_count ?? [], ...$counts]);
        }
    }

    /**
     * Records the type arguments given in `@extends`, `@implements` or `@use`, keyed by the lowercase name of the
     * parent class, interface or trait, and returns how many each one got
     *
     * @param array<lowercase-string, string> $related_classes the classlikes the tag may name
     * @return array<lowercase-string, int>
     */
    private function addTemplatedParents(
        ClassLikeStorage $storage,
        PhpParser\Node $node,
        string $written_type,
        string $tag,
        string $empty_name,
        string $related_name,
        array $related_classes,
    ): array {
        if (trim($written_type) === '') {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                $empty_name . ' cannot be empty in docblock for ' . $storage->name,
                new CodeLocation($this->file_scanner, $node, null, true),
            );

            return [];
        }

        try {
            $union_type = $this->parseDocblockType($written_type, $this->class_template_types, true);
        } catch (TypeParseTreeException $e) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                $e->getMessage() . ' in docblock for ' . $storage->name,
                new CodeLocation($this->file_scanner, $node, null, true),
            );

            return [];
        }

        // a union is still read member by member, so the parents it names don't also miss their arguments
        if (!$union_type->isSingleAtomic()) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                $tag . ' cannot be a union type',
                new CodeLocation($this->file_scanner, $node, null, true),
            );
        }

        /** @psalm-suppress UnusedMethodCall */
        $union_type->queueClassLikesForScanning(
            $this->codebase,
            $this->file_storage,
            $storage->template_types ?: [],
        );

        $counts = [];

        foreach ($union_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject
                && !isset($related_classes[strtolower($atomic_type->value)])
                && !isset($related_classes[
                    $this->codebase->classlikes->getUnAliasedNameLc($atomic_type->value)
                ])
            ) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    $tag . ' must include the name of ' . $related_name . ', got ' . $atomic_type->getId(),
                    new CodeLocation($this->file_scanner, $node, null, true),
                );

                continue;
            }

            if (!$atomic_type instanceof TGenericObject) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    $tag . ' has invalid class ' . $atomic_type->getId(),
                    new CodeLocation($this->file_scanner, $node, null, true),
                );

                continue;
            }

            $generic_class_lc = strtolower($atomic_type->value);

            // the argument is still the one the author gave, so the template is not missing
            $this->reportStarArgument($storage, $node, $atomic_type, $tag);

            $type_parameters = [];

            foreach ($atomic_type->type_params as $type_param) {
                $type_parameters[] = $type_param->replaceClassLike('self', $storage->name);
            }

            $storage->ownDetails()->template_extended_offsets[$generic_class_lc] = $type_parameters;

            $star_offsets = array_keys($atomic_type->getProjections(), TypeArgumentProjection::Star, true);

            if ($star_offsets !== []) {
                $storage->ownDetails()->template_extended_star_offsets[$generic_class_lc] = $star_offsets;
            } else {
                unset($storage->ownDetails()->template_extended_star_offsets[$generic_class_lc]);
            }

            $counts[$generic_class_lc] = count($atomic_type->type_params);
        }

        return $counts;
    }

    /**
     * Reports a `*`, `covariant` or `contravariant` argument, which cannot bind a template of the parent
     * (`@extends Box<*>`), as PHPStan does
     */
    private function reportStarArgument(
        ClassLikeStorage $storage,
        PhpParser\Node $node,
        TGenericObject $atomic_type,
        string $tag,
    ): void {
        if (!$atomic_type->hasUnknownArgument()) {
            return;
        }

        $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
            ($atomic_type->hasStarProjection() ? 'The * type argument' : 'The variance of a type argument')
                . ' of ' . $atomic_type->getId() . ' is not allowed in ' . $tag,
            new CodeLocation($this->file_scanner, $node, null, true),
        );
    }

    private static function registerEmptyConstructor(ClassLikeStorage $class_storage): void
    {
        $method_name_lc = '__construct';

        if (isset($class_storage->methods[$method_name_lc])) {
            return;
        }

        $storage = $class_storage->methods['__construct'] = new MethodStorage();

        $storage->cased_name = '__construct';
        $storage->defining_fqcln = $class_storage->name;

        $storage->capabilities = Capabilities::NONE;
        $storage->setFlag(FunctionLikeStorage::MUTATION_FREE_ASSUMED, true);

        $class_storage->declaring_method_ids['__construct'] = new MethodIdentifier(
            $class_storage->name,
            '__construct',
        );

        $class_storage->inheritable_method_ids['__construct']
            = $class_storage->declaring_method_ids['__construct'];
        $class_storage->appearing_method_ids['__construct']
            = $class_storage->declaring_method_ids['__construct'];
        $class_storage->overridden_method_ids['__construct'] = [];

        $storage->visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;
    }

    /**
     * The taints of `@psalm-taint-source` of a constant, an enum case or a property (see getDeclarationTaintSources())
     */
    private function getTaintSources(
        ParsedDocblock $docblock,
        ClassLikeStorage $storage,
        CodeLocation $location,
        string $declaration,
    ): ?int {
        $docblock_issues = $storage->details?->docblock_issues ?? [];
        $taints = FunctionLikeDocblockParser::getDeclarationTaintSources(
            $this->codebase,
            $docblock,
            $location,
            $declaration,
            $declaration === 'property',
            $docblock_issues,
            $this->file_storage->scan_issues,
        );
        $storage->setDetail('docblock_issues', $docblock_issues);

        return $taints;
    }

    /**
     * The class constants the value of a constant is made of, as classes and names
     *
     * @return list<array{string, string}>
     */
    private function getValueConstants(
        PhpParser\Node\Expr $value,
        string $fq_classlike_name,
        ?string $parent_class,
    ): array {
        if (ExpressionResolver::hasNoSubExpression($value)) {
            return [];
        }

        $constants = [];

        $fetches = (new NodeFinder())->findInstanceOf([$value], PhpParser\Node\Expr\ClassConstFetch::class);

        foreach ($fetches as $fetch) {
            if (!$fetch->class instanceof Name
                || !$fetch->name instanceof Identifier
                || $fetch->name->toLowerString() === 'class'
            ) {
                continue;
            }

            $class = match ($fetch->class->toLowerString()) {
                'self', 'static' => $fq_classlike_name,
                'parent' => $parent_class,
                default => ClassLikeAnalyzer::getFQCLNFromNameObject($fetch->class, $this->aliases),
            };

            if ($class !== null) {
                $constants[] = [$class, $fetch->name->name];
            }
        }

        return $constants;
    }

    private function visitClassConstDeclaration(
        PhpParser\Node\Stmt\ClassConst $stmt,
        ClassLikeStorage $storage,
        string $fq_classlike_name,
    ): void {
        if (($storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
            && StatementsProvider::getPhpVersionIdOfFile($this->codebase, $this->file_path) < 8_02_00
        ) {
            $this->file_storage->scan_issues[] = new ConstantDeclarationInTrait(
                'Traits cannot declare constants until PHP 8.2.0',
                new CodeLocation($this->file_scanner, $stmt),
            );
            return;
        }

        $existing_constants = $storage->constants;

        $comment = $stmt->getDocComment();
        $var_comment = null;
        $deprecated = false;
        $description = null;
        $since_php_version_id = null;
        $taint_source_types = 0;

        if ($comment && ($this->config->use_docblock_types || $this->config->use_docblock_property_types)) {
            $stmt_line_location = new CodeLocation($this->file_scanner, $stmt, null, true);

            // unknown @psalm- tags are reported by CommentAnalyzer::getTypeFromComment() below
            $comments = DocComment::parsePreservingLength($comment, true);

            if (isset($comments->tags['deprecated'])) {
                $deprecated = true;
            }

            $since_php_version_id = $comments->parseSincePhpVersionId($this->file_path);

            $description = $comments->description;

            $taint_source_types = $this->getTaintSources($comments, $storage, $stmt_line_location, 'constant') ?? 0;

            $var_comments = CommentAnalyzer::getTypeFromComment(
                $this->codebase,
                $comment,
                $this->file_scanner,
                $this->aliases,
                [],
                $this->type_aliases,
                static function (DocblockParseException $e) use ($storage, $stmt_line_location): void {
                    $storage->ownDetails()->docblock_issues[] = FunctionLikeDocblockParser::getDocblockIssue(
                        $e,
                        null,
                        $stmt_line_location,
                    );
                },
            );

            $var_comment = array_pop($var_comments);
        }

        // the value a stub gives to a constant is the one of the build it was written for: its docblock type is
        // what the constant holds (as for a global constant of a stub)
        $declared_by_stub = $var_comment !== null
            && $var_comment->type !== null
            && $this->codebase->register_stub_files
            && $this->codebase->scanner->isStubFile($this->file_path);

        $hints_php_version_id = StatementsProvider::getPhpVersionIdOfFile($this->codebase, $this->file_path);
        $typed_constant_message = $stmt->type === null ? null : SyntaxVersionAnalyzer::getMessage(
            SyntaxVersionAnalyzer::TYPED_CLASS_CONSTANT,
            $hints_php_version_id,
        );

        foreach ($stmt->consts as $const) {
            // a stub gives a reflected constant the type its docblock declares: the value is the one of the running PHP
            if ($declared_by_stub
                && isset($storage->constants[$const->name->name])
                && $storage->constants[$const->name->name]->location === null
            ) {
                unset($storage->constants[$const->name->name]);
            }

            if (isset($storage->constants[$const->name->name])
                || isset($storage->details?->enum_cases[$const->name->name])
            ) {
                $this->file_storage->scan_issues[] = new DuplicateConstant(
                    'Constant names should be unique',
                    new CodeLocation($this->file_scanner, $const),
                    $fq_classlike_name,
                );
                continue;
            }

            ExpressionResolver::registerConstantExpressionDependencies(
                $const->value,
                $this->aliases,
                $this->file_storage,
            );

            $inferred_type = SimpleTypeInferer::infer(
                $this->codebase,
                new NodeDataProvider(),
                $const->value,
                $this->aliases,
                null,
                $existing_constants,
                $fq_classlike_name,
            );

            $parser_const_type = $stmt->type;
            $signature_type = $parser_const_type === null ? null : TypeHintResolver::resolve(
                $parser_const_type,
                new CodeLocation($this->file_scanner, $parser_const_type),
                $this->codebase,
                $this->file_storage,
                $storage,
                $this->aliases,
                $hints_php_version_id,
            );

            if ($typed_constant_message !== null) {
                $storage->ownDetails()->docblock_issues[] = new ParseError(
                    $typed_constant_message . ', but ' . $fq_classlike_name . '::' . $const->name->name . ' uses it',
                    new CodeLocation($this->file_scanner, $const),
                );
            }

            if ($inferred_type) {
                $inferred_type = InstancePropertyAssignmentAnalyzer::getStoredType(
                    $this->codebase,
                    $inferred_type,
                    $signature_type,
                );
            }

            $const_type = $var_comment->type ?? $inferred_type;
            $type_location = $var_comment?->type ? $var_comment->getTypeLocation($this->file_scanner) : null;

            if ($declared_by_stub) {
                $inferred_type = $const_type;
            }

            $suppressed_issues = $var_comment ? $var_comment->suppressed_issues : [];

            $attributes = $this->getAttributes($stmt->attrGroups, $storage);

            foreach ($attributes as $attribute) {
                if (AttributeResolver::isDeprecation($attribute->fq_class_name)) {
                    $deprecated = true;
                }
            }

            // the resolver can't express some values, like a concat of a cast: the inferred type is all
            $unresolved_node = $inferred_type
                && !$this->hasOperationOfUnknownParts($const->value, $existing_constants, $fq_classlike_name)
                && !(($storage->flags & ClassLikeStorage::IS_TRAIT) !== 0 && self::dependsOnUsingClass($const->value, $existing_constants))
                ? null
                : ExpressionResolver::getUnresolvedClassConstExpr(
                    $const->value,
                    $this->aliases,
                    $fq_classlike_name,
                    $storage->parent_class,
                );

            if (!$inferred_type && !$unresolved_node) {
                $const_type ??= $signature_type ?? Type::getMixed();
            }

            $storage->constants[$const->name->name] = $constant_storage = new ClassConstantStorage(
                $const_type,
                $inferred_type,
                PropertyVisibilityResolver::getVisibility($stmt->flags),
                new CodeLocation(
                    $this->file_scanner,
                    $const->name,
                ),
                $type_location,
                new CodeLocation(
                    $this->file_scanner,
                    $const,
                ),
                $deprecated,
                $stmt->isFinal(),
                $unresolved_node,
                $attributes,
                $suppressed_issues,
                $description,
                $since_php_version_id,
                $signature_type,
                $taint_source_types,
                $this->getValueConstants($const->value, $fq_classlike_name, $storage->parent_class),
            );

            // a docblock type is declared too: an override is checked against it
            if ($this->codebase->analysis_php_version_id >= 8_03_00
                && ($storage->flags & ClassLikeStorage::FINAL) === 0
                && !$stmt->isFinal()
                && !$stmt->isPrivate()
                && $stmt->type === null
                && !($var_comment && $var_comment->type !== null)
            ) {
                $missing_type_issue = new MissingClassConstType(
                    sprintf(
                        'Class constant "%s::%s" should have a declared type.',
                        $storage->name,
                        $const->name->name,
                    ),
                    new CodeLocation($this->file_scanner, $const),
                );

                if (!IssueBuffer::isSuppressedInList(
                    $missing_type_issue,
                    $suppressed_issues + ($storage->details?->suppressed_issues ?? []),
                )) {
                    $this->file_storage->scan_issues[] = $missing_type_issue;
                }
            }

            if ($inferred_type && !$unresolved_node) {
                $existing_constants[$const->name->name] = $constant_storage;
            }
        }
    }

    /**
     * Whether a concat or a comparison in the expression has a part the scanner can't infer, like a constant of
     * another class: its result isn't a literal here, but may be once the constants it uses are known
     *
     * @param array<string, ClassConstantStorage> $existing_constants
     */
    private function hasOperationOfUnknownParts(
        PhpParser\Node\Expr $expr,
        array $existing_constants,
        string $fq_classlike_name,
    ): bool {
        if (ExpressionResolver::hasNoSubExpression($expr)) {
            return false;
        }

        $operations = (new NodeFinder())->find(
            $expr,
            static fn(PhpParser\Node $node): bool => $node instanceof Concat
                || ($node instanceof PhpParser\Node\Expr && BinaryOpAnalyzer::isComparison($node)),
        );

        foreach ($operations as $operation) {
            if (!$operation instanceof PhpParser\Node\Expr) {
                continue;
            }

            $type = SimpleTypeInferer::infer(
                $this->codebase,
                new NodeDataProvider(),
                $operation,
                $this->aliases,
                null,
                $existing_constants,
                $fq_classlike_name,
            );

            if (!$type) {
                return true;
            }

            if ($operation instanceof Concat) {
                if (!$type->isSingleStringLiteral()) {
                    return true;
                }
            } elseif (!$type->isTrue() && !$type->isFalse()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the expression of a trait constant has a `self::class`, itself or in another constant of the trait: the
     * class is only known where the trait is used
     *
     * @param array<string, ClassConstantStorage> $existing_constants
     */
    private static function dependsOnUsingClass(PhpParser\Node\Expr $expr, array $existing_constants): bool
    {
        return !ExpressionResolver::hasNoSubExpression($expr)
            && (new NodeFinder())->findFirst(
                $expr,
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\ClassConstFetch
                    && $node->class instanceof PhpParser\Node\Name
                    && $node->class->toString() === 'self'
                    && $node->name instanceof PhpParser\Node\Identifier
                    && ($node->name->toLowerString() === 'class'
                        || ($existing_constants[$node->name->name] ?? null)?->unresolved_node !== null),
            ) !== null;
    }

    private function visitEnumDeclaration(
        PhpParser\Node\Stmt\EnumCase $stmt,
        ClassLikeStorage $storage,
        string $fq_classlike_name,
    ): void {
        $existing_constant = $storage->constants[$stmt->name->name] ?? null;

        // A reflected constant has no location: a stub refining a natively reflected enum replaces
        // it with the declared case instead of losing the case
        if ($existing_constant !== null && $existing_constant->location === null) {
            unset($storage->constants[$stmt->name->name]);
        } elseif ($existing_constant !== null) {
            $this->file_storage->scan_issues[] = new DuplicateConstant(
                'Constant names should be unique',
                new CodeLocation($this->file_scanner, $stmt),
                $fq_classlike_name,
            );
            return;
        }

        $enum_value = null;
        $non_literal_value_type = null;

        $case_location = new CodeLocation($this->file_scanner, $stmt);

        if ($stmt->expr !== null) {
            ExpressionResolver::registerConstantExpressionDependencies(
                $stmt->expr,
                $this->aliases,
                $this->file_storage,
            );

            $case_type = SimpleTypeInferer::infer(
                $this->codebase,
                new NodeDataProvider(),
                $stmt->expr,
                $this->aliases,
                $this->file_scanner,
                $storage->constants,
                $fq_classlike_name,
            );

            if ($case_type
                && $stmt->expr instanceof PhpParser\Node\Expr\ClassConstFetch
                && $stmt->expr->name instanceof PhpParser\Node\Identifier
                && ($constant_storage = $storage->constants[$stmt->expr->name->name] ?? null)
                && $case_type === $constant_storage->type
                && $constant_storage->inferred_type
            ) {
                // the case holds the value of the constant, not the type it is annotated with
                $case_type = $constant_storage->inferred_type;
            }

            if ($case_type) {
                if ($case_type->isSingleIntLiteral()) {
                    $enum_value = $case_type->getSingleIntLiteral();
                } elseif ($case_type->isSingleStringLiteral()) {
                    $enum_value = $case_type->getSingleStringLiteral();
                } elseif ($case_type->isInt()) {
                    $non_literal_value_type = 'int';
                } elseif ($case_type->isString()) {
                    $non_literal_value_type = 'string';
                } else {
                    $this->file_storage->scan_issues[] = new InvalidEnumCaseValue(
                        'Case of a backed enum should have either string or int value',
                        $case_location,
                        $fq_classlike_name,
                    );
                }
            } elseif (StatementsProvider::isNestedDeeperThan([$stmt->expr], ExpressionResolver::MAX_NESTING)) {
                // the value is only known if all of the expression is
                $enum_value = new TooDeepExpression();
            } else {
                $enum_value = ExpressionResolver::getUnresolvedClassConstExpr(
                    $stmt->expr,
                    $this->aliases,
                    $fq_classlike_name,
                    $storage->parent_class,
                );
            }
        }

        if (!isset($storage->details?->enum_cases[$stmt->name->name])) {
            $deprecated = false;
            $taint_source_types = 0;

            $attrs = $this->getAttributes($stmt->attrGroups, $storage);

            foreach ($attrs as $attribute) {
                if (AttributeResolver::isDeprecation($attribute->fq_class_name)) {
                    $deprecated = true;
                    break;
                }
            }

            $comment = $stmt->getDocComment();
            if ($comment) {
                try {
                    $comments = DocComment::parsePreservingLength($comment);
                } catch (DocblockParseException $e) {
                    $storage->ownDetails()->docblock_issues[] = new InvalidDocblock($e->getMessage(), $case_location);
                    $comments = DocComment::parsePreservingLength($comment, true);
                }

                if (isset($comments->tags['deprecated'])) {
                    $deprecated = true;
                }

                $taint_source_types = $this->getTaintSources($comments, $storage, $case_location, 'constant') ?? 0;
            }
            $storage->ownDetails()->enum_cases[$stmt->name->name] = new EnumCaseStorage(
                $enum_value,
                $case_location,
                $deprecated,
                $attrs,
                $taint_source_types,
                $non_literal_value_type,
            );
        } else {
            $this->file_storage->scan_issues[] = new DuplicateEnumCase(
                'Enum case names should be unique',
                $case_location,
                $fq_classlike_name,
            );
        }
    }

    /**
     * @param array<PhpParser\Node\AttributeGroup> $attr_groups
     * @return list<AttributeStorage>
     */
    private function getAttributes(array $attr_groups, ClassLikeStorage $storage): array
    {
        return AttributeResolver::resolveGroups(
            $this->codebase,
            $this->file_scanner,
            $this->file_storage,
            $this->aliases,
            $attr_groups,
            $storage->name,
        );
    }

    /**
     * What `@internal` restricts a property to. The classes using a trait of the global namespace are outside it, so
     * its properties are not restricted.
     *
     * @return list<non-empty-string>
     * @psalm-mutation-free
     */
    public static function getInternalPropertyNamespace(ClassLikeStorage $storage): array
    {
        return $storage->name === '' || (($storage->flags & ClassLikeStorage::IS_TRAIT) !== 0 && !str_contains($storage->name, '\\'))
            ? []
            : [NamespaceAnalyzer::getNameSpaceRoot($storage->name)];
    }

    /**
     * @param non-empty-string $fq_classlike_name
     */
    private function visitPropertyDeclaration(
        PhpParser\Node\Stmt\Property $stmt,
        ClassLikeStorage $storage,
        string $fq_classlike_name,
    ): void {
        $comment = $stmt->getDocComment();
        $docblock = $comment ? DocComment::parsePreservingLength($comment, true) : null;
        $var_comment = null;
        $taint_source_types = null;

        $stmt_line_location = new CodeLocation($this->file_scanner, $stmt, null, true);

        // they apply whatever the config says of the docblock types, and when the type is invalid
        $suppressed_issues = DocblockParser::getSuppressedIssues($docblock->tags['psalm-suppress'] ?? []);
        $property_is_initialized = in_array('PropertyNotSetInConstructor', $suppressed_issues, true);

        $existing_constants = $storage->constants;

        if ($comment
            && $docblock
            && ($this->config->use_docblock_types || $this->config->use_docblock_property_types)
        ) {
            if (isset($docblock->tags['property'])) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    '@property is valid only in docblocks for class',
                    $stmt_line_location,
                );
            }

            $taint_source_types = $this->getTaintSources($docblock, $storage, $stmt_line_location, 'property');

            $var_comments = CommentAnalyzer::getTypeFromComment(
                $this->codebase,
                $comment,
                $this->file_scanner,
                $this->aliases,
                $this->class_template_types,
                $this->type_aliases,
                static function (DocblockParseException $e) use ($storage, $stmt_line_location): void {
                    $storage->ownDetails()->docblock_issues[] = FunctionLikeDocblockParser::getDocblockIssue(
                        $e,
                        null,
                        $stmt_line_location,
                    );
                },
            );

            $var_comment = array_pop($var_comments);

            // a static property is one slot for a class and its children, so no binding of a class template
            // holds for it
            if ($stmt->isStatic() && $var_comment->type && $this->class_template_types) {
                $bound_type = TemplateInferredTypeReplacer::replace(
                    $var_comment->type,
                    new TemplateResult([], $this->class_template_types),
                    null,
                );

                if ($bound_type->getId() !== $var_comment->type->getId()) {
                    $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                        'A class template cannot be used in the type of a static property: '
                            . 'the class declaring it shares it with its child classes',
                        $stmt_line_location,
                    );

                    $var_comment->type = $bound_type;
                }
            }
        }

        $hints_php_version_id = StatementsProvider::getPhpVersionIdOfFile($this->codebase, $this->file_path);
        $signature_type = null;
        $signature_type_location = null;

        if ($stmt->type) {
            $signature_type_location = new CodeLocation(
                $this->file_scanner,
                $stmt->type,
                null,
                false,
                CodeLocation::FUNCTION_RETURN_TYPE,
            );

            $signature_type = TypeHintResolver::resolve(
                $stmt->type,
                $signature_type_location,
                $this->codebase,
                $this->file_storage,
                $storage,
                $this->aliases,
                $hints_php_version_id,
            );
        }

        $docblock_type = $var_comment?->type;
        $since_php_version_id = $docblock?->parseSincePhpVersionId($this->file_path);

        foreach ($stmt->props as $property) {
            $property_id = $fq_classlike_name . '::$' . $property->name->name;
            $existing_property = $storage->properties[$property->name->name] ?? null;

            // only a property declared in the same file is a duplicate; stubs refine properties from reflection and
            // other stubs
            if ($existing_property
                && $existing_property->location
                && $existing_property->location->file_path === $this->file_path
            ) {
                $this->file_storage->scan_issues[] = new DuplicateProperty(
                    'Property ' . $property_id . ' has already been defined',
                    $stmt_line_location,
                    $property_id,
                );
            }

            $property_storage = $storage->properties[$property->name->name] = new PropertyStorage();
            $property_storage->is_static = $stmt->isStatic();
            $property_storage->type = $signature_type;
            $property_storage->signature_type = $signature_type;
            $property_storage->signature_type_location = $signature_type_location;
            $property_storage->type_location = $signature_type_location;
            $property_storage->setFlag(PropertyStorage::HAS_DOCBLOCK_TYPE, $docblock_type !== null);
            $property_storage->location = new CodeLocation($this->file_scanner, $property->name);
            $property_storage->stmt_location = new CodeLocation($this->file_scanner, $stmt);
            $property_storage->setFlag(PropertyStorage::HAS_DEFAULT, (bool)$property->default);
            $property_storage->literal_default = $property->default
                ? self::getLiteralDefaultId($property->default)
                : null;
            $property_storage->setFlag(PropertyStorage::DEPRECATED, $var_comment ? $var_comment->deprecated : false);
            $property_storage->setDetail('since_php_version_id', $since_php_version_id);
            $property_storage->setDetail('suppressed_issues', $suppressed_issues);
            $property_storage->internal = $var_comment ? $var_comment->psalm_internal : [];

            if ($property_storage->internal === [] && $var_comment?->internal) {
                $property_storage->internal = self::getInternalPropertyNamespace($storage);
            }

            $property_storage->setFlag(PropertyStorage::NATIVE_READONLY, ($storage->flags & ClassLikeStorage::READONLY) !== 0 || $stmt->isReadonly());
            $property_storage->setFlag(PropertyStorage::IS_ABSTRACT, $stmt->isAbstract());
            $property_storage->setFlag(PropertyStorage::READONLY, ($property_storage->flags & PropertyStorage::NATIVE_READONLY) !== 0
                || ($var_comment && $var_comment->readonly));
            $property_storage->setFlag(PropertyStorage::READONLY_DEFAULT, ($property_storage->flags & PropertyStorage::NATIVE_READONLY) !== 0
                && !$stmt->isStatic()
                && $property->default !== null);
            $property_storage->setFlag(PropertyStorage::ALLOW_PRIVATE_MUTATION, $var_comment ? $var_comment->allow_private_mutation : false);
            $property_storage->description = $var_comment ? $var_comment->description : null;
            $property_storage->setDetail('taint_source_types', $taint_source_types);

            if (!$signature_type && ($storage->flags & ClassLikeStorage::READONLY) !== 0) {
                $this->file_storage->scan_issues[] = new MissingPropertyType(
                    'Properties of readonly classes must have a type',
                    $stmt_line_location,
                    $property_id,
                );
            }

            if ($docblock_type) {
                $property_storage->type = $signature_type
                    ? TypeHintResolver::applyToDocblockType($signature_type, $docblock_type)
                    : $docblock_type;
                $property_storage->type_location = $var_comment?->getTypeLocation($this->file_scanner)
                    ?? $signature_type_location;

                /** @psalm-suppress UnusedMethodCall */
                $property_storage->type->queueClassLikesForScanning($this->codebase, $this->file_storage);
            } elseif (!$signature_type && $property->default) {
                $property_storage->setDetail('suggested_type', SimpleTypeInferer::infer(
                    $this->codebase,
                    new NodeDataProvider(),
                    $property->default,
                    $this->aliases,
                    null,
                    $existing_constants,
                    $fq_classlike_name,
                ));
            }

            if ($signature_type_location !== null && $hints_php_version_id < 7_04_00) {
                $storage->ownDetails()->docblock_issues[] = new ParseError(
                    'Typed properties are only available in PHP 7.4 and later, but ' . $property_id . ' uses one',
                    $signature_type_location,
                );
            }

            PropertyVisibilityResolver::resolve(
                $hints_php_version_id,
                $storage,
                $property_storage,
                $stmt->flags,
                $stmt_line_location,
                $property_id,
            );

            $storage->declaring_property_ids[$property->name->name] = $fq_classlike_name;
            $storage->appearing_property_ids[$property->name->name] = $property_id;

            $property_storage->setFlag(PropertyStorage::IS_VIRTUAL, self::isVirtualProperty($stmt, $property->name->name));

            if ($property_is_initialized || ($property_storage->flags & PropertyStorage::IS_VIRTUAL) !== 0) {
                $storage->initialized_properties[$property->name->name] = true;
            }

            if (!$stmt->isPrivate()) {
                $storage->inheritable_property_ids[$property->name->name] = $property_id;
            }

            foreach ($this->getAttributes($stmt->attrGroups, $storage) as $attribute) {
                if (AttributeResolver::isDeprecation($attribute->fq_class_name)) {
                    $property_storage->setFlag(PropertyStorage::DEPRECATED, true);
                }

                if ($attribute->fq_class_name === 'Psalm\\Internal' && !$property_storage->internal) {
                    $property_storage->internal = self::getInternalPropertyNamespace($storage);
                }

                if ($attribute->fq_class_name === 'Psalm\\Readonly') {
                    $property_storage->setFlag(PropertyStorage::READONLY, true);
                }

                $property_storage->ownDetails()->attributes[] = $attribute;
            }

            // a static property has no constructor to initialize it, so nothing could write it once
            if ($stmt->isStatic() && ($property_storage->flags & PropertyStorage::READONLY) !== 0 && ($property_storage->flags & PropertyStorage::NATIVE_READONLY) === 0) {
                $static_readonly_issue = new InvalidDocblock(
                    'A static property cannot be readonly',
                    $stmt_line_location,
                );

                if (!IssueBuffer::isSuppressedInList(
                    $static_readonly_issue,
                    ($property_storage->details?->suppressed_issues ?? []) + ($storage->details?->suppressed_issues ?? []),
                )) {
                    $storage->ownDetails()->docblock_issues[] = $static_readonly_issue;
                }

                $property_storage->setFlag(PropertyStorage::READONLY, false);
            }

            PropertyHookResolver::resolve(
                $stmt->hooks,
                $property_storage,
                $storage,
                $this->codebase,
                $this->file_scanner,
                $this->file_storage,
                $this->aliases,
                $stmt_line_location,
                $property_id,
            );

            // Validate interface properties
            if (($storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0 && $this->codebase->analysis_php_version_id >= 8_04_00) {
                if (!$property_storage->details?->hook_get && !$property_storage->details?->hook_set) {
                    $storage->ownDetails()->docblock_issues[] = new ParseError(
                        'Interface properties must have at least one hook',
                        $stmt_line_location,
                    );
                }

                if ($stmt->isStatic()) {
                    $storage->ownDetails()->docblock_issues[] = new ParseError(
                        'Interface properties cannot be static',
                        $stmt_line_location,
                    );
                }

                // Interface properties must be explicitly declared as public
                if (!$stmt->isPublic() || ($stmt->flags & Modifiers::VISIBILITY_MASK) === 0) {
                    $storage->ownDetails()->docblock_issues[] = new ParseError(
                        'Interface properties must be public',
                        $stmt_line_location,
                    );
                }
            }
        }
    }

    /**
     * A hooked property is virtual, and so has no value to initialize, when none of its hooks
     * reads or writes `$this->propertyName` outside a nested function or class.
     * A short `set => expr;` hook assigns to the property, so it makes the property backed.
     */
    private static function isVirtualProperty(PhpParser\Node\Stmt\Property $stmt, string $property_name): bool
    {
        if (!$stmt->hooks) {
            return false;
        }

        foreach ($stmt->hooks as $hook) {
            if ($hook->body instanceof PhpParser\Node\Expr && $hook->name->toLowerString() === 'set') {
                return false;
            }

            if ($hook->body !== null && self::nodesUseProperty([$hook->body], $property_name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $nodes
     */
    private static function nodesUseProperty(array $nodes, string $property_name): bool
    {
        foreach ($nodes as $node) {
            if (is_array($node)) {
                if (self::nodesUseProperty($node, $property_name)) {
                    return true;
                }

                continue;
            }

            if (!$node instanceof PhpParser\Node) {
                continue;
            }

            if (($node instanceof PhpParser\Node\Expr\PropertyFetch
                    || $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch)
                && $node->var instanceof PhpParser\Node\Expr\Variable
                && $node->var->name === 'this'
                && (($node->name instanceof Identifier && $node->name->name === $property_name)
                    || ($node->name instanceof PhpParser\Node\Scalar\String_ && $node->name->value === $property_name))
            ) {
                return true;
            }

            if ($node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike) {
                continue;
            }

            foreach ($node->getSubNodeNames() as $sub_node_name) {
                if (self::nodesUseProperty([$node->{$sub_node_name}], $property_name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Makes the descendants of the class-like populated again, from the storage of the class-like as scanned now
     */
    private function repopulateDescendants(ClassLikeStorage $storage): void
    {
        // without the taint analysis, dependent_classlikes only lists the direct ones
        $descendants = $storage->dependent_classlikes;
        $level = $descendants;

        while ($level !== []) {
            $next_level = [];

            foreach ($level as $descendant_name_lc => $_) {
                try {
                    $descendant_storage = $this->codebase->classlike_storage_provider->get($descendant_name_lc);
                } catch (InvalidArgumentException) {
                    continue;
                }
                $descendant_storage->setFlag(ClassLikeStorage::POPULATED, false);
                $this->codebase->classlike_storage_provider->makeNew($descendant_name_lc);
                $next_level += $descendant_storage->dependent_classlikes;
            }

            $level = array_diff_key($next_level, $descendants);
            $descendants += $level;
        }
    }

    /**
     * @param list<array{line_number: int, start_offset: int, end_offset: int, parts: list<string>}> $imported_types
     * @return array<string, LinkableTypeAlias>
     */
    private function getImportedTypeAliases(
        array $imported_types,
        ClassLikeStorage $storage,
        string $fq_classlike_name,
    ): array {
        /** @var array<string, LinkableTypeAlias> $results */
        $results = [];

        foreach ($imported_types as $import_type_entry) {
            $imported_type_data = $import_type_entry['parts'];
            $location = new DocblockTypeLocation(
                $this->file_scanner,
                $import_type_entry['start_offset'],
                $import_type_entry['end_offset'],
                $import_type_entry['line_number'],
            );
            $invalid_import = 'Invalid import in docblock for ' . $fq_classlike_name
                . ', expecting "<TypeName> from <ClassName>",'
                . ' got "' . implode(' ', array_slice($imported_type_data, 0, 3)) . '" instead.';

            // There are two valid forms:
            // @psalm-import Thing from Something
            // @psalm-import Thing from Something as Alias
            // but there could be leftovers after that
            if (count($imported_type_data) < 3
                || $imported_type_data[0] === ''
                || $imported_type_data[1] !== 'from'
                || $imported_type_data[2] === ''
            ) {
                $storage->ownDetails()->docblock_issues[] = new InvalidTypeImport($invalid_import, $location);
                continue;
            }

            $type_alias_name = $imported_type_data[0];
            $as_alias_name = $imported_type_data[0];
            $declaring_classlike_name = $imported_type_data[2];

            if (count($imported_type_data) >= 4 && $imported_type_data[3] === 'as') {
                // long form
                if (empty($imported_type_data[4])) {
                    $storage->ownDetails()->docblock_issues[] = new InvalidTypeImport(
                        'Invalid import in docblock for ' . $fq_classlike_name
                        . ', expecting "as <TypeName>", got "'
                        . $imported_type_data[3] . ' ' . ($imported_type_data[4] ?? '') . '" instead.',
                        $location,
                    );
                    continue;
                }

                $as_alias_name = $imported_type_data[4];
            }

            $declaring_fq_classlike_name = Type::getFQCLNFromString(
                $declaring_classlike_name,
                $this->aliases,
            );

            if (ltrim($declaring_fq_classlike_name, '\\') === '') {
                $storage->ownDetails()->docblock_issues[] = new InvalidTypeImport($invalid_import, $location);
                continue;
            }

            $this->codebase->scanner->queueClassLikeForScanning($declaring_fq_classlike_name);
            $this->file_storage->referenced_classlikes[strtolower($declaring_fq_classlike_name)]
                = $declaring_fq_classlike_name;
            $this->file_storage->ownDetails()->classlikes_used_in_declarations[strtolower($declaring_fq_classlike_name)]
                = $declaring_fq_classlike_name;

            $results[$as_alias_name] = new LinkableTypeAlias(
                $declaring_fq_classlike_name,
                $type_alias_name,
                $import_type_entry['line_number'],
                $import_type_entry['start_offset'],
                $import_type_entry['end_offset'],
                Type::getFQCLNFromString($as_alias_name, $this->aliases),
            );
        }

        return $results;
    }

    /**
     * The first declaration of a name wins, unless it was refused or uses a refused alias
     *
     * @template T as TypeAlias
     * @param array<string, T> $type_aliases
     * @param array<string, T> $new_type_aliases
     * @return array<string, T>
     * @psalm-pure
     */
    public static function addTypeAliases(array $type_aliases, array $new_type_aliases): array
    {
        foreach ($new_type_aliases as $name => $type_alias) {
            if (!isset($type_aliases[$name]) || self::isRefusedTypeAlias($type_aliases[$name])) {
                $type_aliases[$name] = $type_alias;
            }
        }

        return $type_aliases;
    }

    /**
     * @psalm-pure
     */
    public static function isRefusedTypeAlias(TypeAlias $type_alias): bool
    {
        return ($type_alias instanceof InlineTypeAlias || $type_alias instanceof LinkableTypeAlias)
            && $type_alias->is_refused;
    }

    /**
     * @param  array<string, TypeAlias> $type_aliases
     * @param Closure(DocblockParseException): void $report what to do with an unknown `@psalm-` tag or a refused
     *                                                        alias, which is mixed
     * @return array<string, InlineTypeAlias>
     */
    public static function getTypeAliasesFromComment(
        PhpParser\Comment\Doc $comment,
        Aliases $aliases,
        array $type_aliases,
        ?string $self_fqcln,
        Closure $report,
    ): array {
        $text = $comment->getText();

        // neither an alias nor an unrecognised @psalm- tag to report
        if (!str_contains($text, '@psalm-') && !str_contains($text, '@phpstan-type')) {
            return [];
        }

        try {
            $parsed_docblock = DocComment::parsePreservingLength($comment);
        } catch (DocblockParseException $e) {
            $report($e);
            $parsed_docblock = DocComment::parsePreservingLength($comment, true);
        }

        if (!isset($parsed_docblock->tags['psalm-type']) && !isset($parsed_docblock->tags['phpstan-type'])) {
            return [];
        }

        $type_alias_comment_lines = array_merge(
            $parsed_docblock->tags['phpstan-type'] ?? [],
            $parsed_docblock->tags['psalm-type'] ?? [],
        );

        $template_names = [];

        foreach (['template', 'template-covariant', 'template-contravariant'] as $template_tag) {
            foreach ($parsed_docblock->combined_tags[$template_tag] ?? [] as $template_line) {
                $template_name = DocblockParser::getFirstWord($template_line);

                if ($template_name !== '') {
                    $template_names[$template_name] = true;
                }
            }
        }

        return self::getTypeAliasesFromCommentLines(
            $type_alias_comment_lines,
            $aliases,
            $type_aliases,
            $self_fqcln,
            $template_names,
            $report,
        );
    }

    /**
     * @param array<string>    $type_alias_comment_lines
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, true> $template_names
     * @param Closure(DocblockParseException): void $report
     * @return array<string, InlineTypeAlias>
     */
    private static function getTypeAliasesFromCommentLines(
        array $type_alias_comment_lines,
        Aliases $aliases,
        array $type_aliases,
        ?string $self_fqcln,
        array $template_names,
        Closure $report,
    ): array {
        $declarations = [];
        $alias_template_params = [];
        $unreadable_types = [];

        foreach ($type_alias_comment_lines as $var_line) {
            $declaration = self::parseTypeAliasDeclarationLine($var_line, $report);

            if ($declaration !== null) {
                // Last declaration wins; dedupe before ordering so an earlier
                // declaration can't be reordered after the winner and overwrite it.
                $declarations[$declaration[0]] = $declaration[1];
                $alias_template_params[$declaration[0]] = $declaration[2];
                $unreadable_types[$declaration[0]] = $declaration[3];
            }
        }

        foreach ($declarations as $name => $_) {
            if (isset($type_aliases[$name]) && self::isRefusedTypeAlias($type_aliases[$name])) {
                unset($type_aliases[$name]);
            }
        }

        $recursive_names = [];
        $declarations = self::orderTypeAliasDeclarationsByDependency(
            $declarations,
            $alias_template_params,
            $aliases,
            $type_aliases,
            $self_fqcln,
            $recursive_names,
        );

        $type_alias_tokens = [];
        // a recursive alias, or one with templates, is named where it is used, and expanded as an imported one: with
        // its arguments if it has templates
        $linked_aliases = [];

        if ($self_fqcln !== null) {
            foreach ($recursive_names as $name => $_) {
                $linked_aliases[$name] = new LinkableTypeAlias($self_fqcln, $name, 0, 0, 0);
            }
        }

        foreach ($declarations as $type_alias => $type_string) {
            try {
                $own_template_params = $alias_template_params[$type_alias] ?? [];

                if ($own_template_params !== [] && $self_fqcln === null) {
                    throw new DocblockParseException(
                        'Type alias ' . $type_alias . ' has templates, which only a type alias of a class can have',
                    );
                }

                $previous_type_aliases = $type_alias_tokens + $type_aliases;
                $known_type_aliases = $linked_aliases + $previous_type_aliases;
                // what a refused alias stays
                $type_alias_tokens[$type_alias] = new InlineTypeAlias(
                    [['mixed', 0]],
                    isset($recursive_names[$type_alias]),
                    array_fill_keys(array_keys($own_template_params), [['mixed', 0]]),
                    true,
                );

                if ($own_template_params !== []) {
                    $linked_aliases[$type_alias] = new LinkableTypeAlias($self_fqcln, $type_alias, 0, 0, 0);

                    if (isset($recursive_names[$type_alias])) {
                        throw new DocblockParseException(
                            'Type alias ' . $type_alias . ' has templates, so it cannot refer to itself',
                        );
                    }
                }

                $template_param_tokens = [];

                try {
                    // a bound may use the templates before it
                    foreach ($own_template_params as $template_param => $bound) {
                        $template_param_tokens[$template_param] = TypeTokenizer::getFullyQualifiedTokens(
                            $bound,
                            $aliases,
                            $template_names + array_fill_keys(array_keys($template_param_tokens), true),
                            $known_type_aliases,
                            $self_fqcln,
                        );
                    }

                    $type_tokens = TypeTokenizer::getFullyQualifiedTokens(
                        $type_string,
                        $aliases,
                        $template_names + array_fill_keys(array_keys($own_template_params), true),
                        $known_type_aliases,
                        $self_fqcln,
                    );
                } catch (TypeParseTreeException $e) {
                    throw new DocblockParseException($type_string . ' is not a valid type: '.$e->getMessage(), 0, $e);
                }

                // the template a class-string-map binds (class-string-map<T as object, T>) is its own inside its
                // brackets
                $bound_templates = [];
                $depth = 0;

                // an alias can be imported into classes that don't have the template
                foreach ($type_tokens as $i => $type_token) {
                    if ($type_token[0] === '<') {
                        $depth++;
                        continue;
                    }

                    if ($type_token[0] === '>') {
                        $depth--;

                        while ($bound_templates !== [] && end($bound_templates)[1] > $depth) {
                            array_pop($bound_templates);
                        }

                        continue;
                    }

                    if (strtolower($type_token[0]) === 'class-string-map'
                        && ($type_tokens[$i + 1][0] ?? null) === '<'
                        && isset($type_tokens[$i + 2])
                    ) {
                        $bound_templates[] = [$type_tokens[$i + 2][0], $depth + 1];
                    }

                    if (isset($template_names[$type_token[0]])
                        && !array_key_exists($type_token[0], $own_template_params)
                        && !in_array($type_token[0], array_column($bound_templates, 0), true)
                        && !TypeTokenizer::isShapeKey($type_tokens, $i)
                    ) {
                        throw new DocblockParseException(
                            'Type alias ' . $type_alias . ' cannot use the template ' . $type_token[0]
                                . ' of its class',
                        );
                    }
                }

                $is_refused = $unreadable_types[$type_alias];

                foreach ([$type_tokens, ...array_values($template_param_tokens)] as $tokens) {
                    foreach ($tokens as $token) {
                        // the name of an alias, also where its type replaces it
                        $used_alias = $previous_type_aliases[$token[2] ?? ''] ?? null;
                        $is_refused = $is_refused
                            || ($used_alias !== null && self::isRefusedTypeAlias($used_alias));
                    }
                }

                $inline_type_alias = new InlineTypeAlias(
                    $type_tokens,
                    isset($recursive_names[$type_alias]),
                    $template_param_tokens,
                    $is_refused,
                );

                // finds issues, if there are any
                if ($self_fqcln === null) {
                    TypeParser::parseTokens($type_tokens);
                } else {
                    // `_` is checked where the alias is used
                    TypeParser::parseTokens(
                        $type_tokens,
                        null,
                        self::getTypeAliasTemplateTypeMap(
                            $inline_type_alias,
                            $self_fqcln,
                            $type_alias,
                            $known_type_aliases,
                        ),
                        $known_type_aliases,
                        false,
                        true,
                    );
                }

                $type_alias_tokens[$type_alias] = $inline_type_alias;
            } catch (DocblockParseException $e) {
                $report($e);
            } catch (TypeParseTreeException $e) {
                $report(new DocblockParseException($e->getMessage(), 0, $e));
            }
        }

        return $type_alias_tokens;
    }

    /**
     * The templates of `@psalm-type Name<T of bound> = ...` with their bounds, a bound may use the templates before it
     *
     * @param array<string, TypeAlias> $type_aliases
     * @return array<string, array<string, Union>>
     */
    private static function getTypeAliasTemplateTypeMap(
        InlineTypeAlias $type_alias,
        string $fq_classlike_name,
        string $alias_name,
        array $type_aliases,
    ): array {
        $template_type_map = [];
        $defining_class = ClassTypeAlias::getTemplateDefiningClass($fq_classlike_name, $alias_name);

        foreach ($type_alias->template_params as $template_param => $bound_tokens) {
            $template_type_map[$template_param] = [
                $defining_class => TypeParser::parseTokens(
                    $bound_tokens,
                    null,
                    $template_type_map,
                    $type_aliases,
                    true,
                ),
            ];
        }

        return $template_type_map;
    }

    /**
     * The name, the type and the templates of `@psalm-type Name<T, U of bound> = type`, with the bound of each
     * (`mixed` if it has none), and whether the type is unreadable, which makes it `mixed`
     *
     * @param Closure[_](DocblockParseException): void $report
     * @return array{string, string, array<string, string>, bool}|null
     * @psalm-pure
     */
    private static function parseTypeAliasDeclarationLine(string $var_line, Closure $report): ?array
    {
        $var_line = trim($var_line);
        $template_params = [];

        if (preg_match('/^([^ =<]++)</', $var_line, $matches)) {
            try {
                [$template_params, $end] = self::parseTypeAliasTemplateParams(
                    $matches[1],
                    $var_line,
                    strlen($matches[1]),
                );
            } catch (DocblockParseException $e) {
                $report($e);

                return null;
            }

            $var_line = $matches[1] . ' ' . ltrim(substr($var_line, $end + 1));
        }

        // `Alias = type`, where the `=` is optional
        if (!preg_match('/^(=|[^ =]++) *+=?+ *+(.+)$/s', $var_line, $matches)) {
            return null;
        }

        [, $type_alias, $type_string] = $matches;

        // the type may start on the next line, after its `*` margin, or with a wildcard: `*_SUFFIX`
        $type_string = ltrim((string) preg_replace('/^\s*\n[ \t]*\*/', '', $type_string));
        try {
            $type_string = CommentAnalyzer::splitDocLine($type_string)[0];
        } catch (DocblockParseException $e) {
            $report(new DocblockParseException($type_string . ' is not a valid type: '.$e->getMessage(), 0, $e));

            return [$type_alias, 'mixed', $template_params, true];
        }

        return [$type_alias, CommentAnalyzer::sanitizeDocblockType($type_string), $template_params, false];
    }

    /**
     * The templates between the `<` at $start and the `>` closing it, with their bounds, and the offset of the `>`
     *
     * @return array{array<string, string>, int}
     * @throws DocblockParseException
     * @psalm-pure
     */
    private static function parseTypeAliasTemplateParams(string $type_alias, string $var_line, int $start): array
    {
        $depth = 0;
        $params = [];
        $param_start = $start + 1;

        for ($i = $start, $l = strlen($var_line); $i < $l; $i++) {
            $char = $var_line[$i];

            // a bracket or a comma of a string literal in a bound
            if ($char === '\'' || $char === '"') {
                $i = TypeTokenizer::findClosingQuote($var_line, $i);
                continue;
            }

            if ($char === '<' || $char === '{' || $char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === '>' || $char === '}' || $char === ')' || $char === ']') {
                $depth--;
            }

            if (($depth === 1 && $char === ',') || $depth === 0) {
                $params[] = trim(substr($var_line, $param_start, $i - $param_start));
                $param_start = $i + 1;
            }

            if ($depth === 0) {
                break;
            }
        }

        if ($depth !== 0) {
            throw new DocblockParseException('The templates of type alias ' . $type_alias . ' are not closed');
        }

        $template_params = [];

        foreach ($params as $param) {
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*+)(?:\s++(?:of|as)\s++(.++))?$/s', $param, $matches)) {
                throw new DocblockParseException(
                    'Type alias ' . $type_alias . ' has an invalid template ' . ($param === '' ? '(empty)' : $param),
                );
            }

            if (isset($template_params[$matches[1]])) {
                throw new DocblockParseException(
                    'Type alias ' . $type_alias . ' declares the template ' . $matches[1] . ' twice',
                );
            }

            $template_params[$matches[1]] = isset($matches[2]) ? trim($matches[2]) : 'mixed';
        }

        return [$template_params, $i];
    }

    /**
     * The names that lead back to themselves through the names each one refers to
     *
     * @param array<string, array<string, true>> $references
     * @return array<string, true>
     * @psalm-pure
     */
    private static function getSelfReferencingNames(array $references): array
    {
        $self_referencing = [];

        foreach ($references as $name => $_) {
            $reached = [];
            $queue = [$name];

            while (($next = array_shift($queue)) !== null) {
                foreach ($references[$next] ?? [] as $reference => $_) {
                    if (!isset($reached[$reference])) {
                        $reached[$reference] = true;
                        $queue[] = $reference;
                    }
                }
            }

            if (isset($reached[$name])) {
                $self_referencing[$name] = true;
            }
        }

        return $self_referencing;
    }

    /**
     * Marker spliced in place of a local alias reference by the placeholder pass in
     * getLocalTypeAliasReferences(); never appears in real docblock type strings.
     */
    private const LOCAL_ALIAS_DEP_MARKER = "\0psalm-local-alias-dep\0";

    /**
     * Orders declarations so that each alias comes after the same-docblock aliases
     * it references, in its type or in the bounds of its templates, keeping declaration order otherwise.
     *
     * @param  array<string, string> $declarations alias name => type string
     * @param  array<string, array<string, string>> $template_params alias name => its templates with their bounds
     * @param  array<string, TypeAlias>|null $type_aliases
     * @param  array<string, true> $recursive_names
     * @param-out array<string, true> $recursive_names
     * @return array<string, string>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function orderTypeAliasDeclarationsByDependency(
        array $declarations,
        array $template_params,
        Aliases $aliases,
        ?array $type_aliases,
        ?string $self_fqcln,
        array &$recursive_names,
    ): array {
        // Names already resolvable through $type_aliases (imports, aliases from
        // preceding comments) aren't dependencies: references to them keep binding
        // to whatever was in scope at their textual position.
        $placeholders = [];

        foreach ($declarations as $name => $_) {
            if (!isset($type_aliases[$name])) {
                $placeholders[$name] = new InlineTypeAlias([[self::LOCAL_ALIAS_DEP_MARKER . $name, 0]]);
            }
        }

        $dependencies = [];

        foreach ($declarations as $name => $type_string) {
            $dependencies[$name] = [];

            foreach ([$type_string, ...$template_params[$name] ?? []] as $type) {
                $dependencies[$name] += self::getLocalTypeAliasReferences(
                    $type,
                    $aliases,
                    $placeholders,
                    $type_aliases,
                    $self_fqcln,
                );
            }
        }

        $recursive_names = self::getSelfReferencingNames($dependencies);

        // a recursive alias is named where it is used, whatever the order
        foreach ($dependencies as $name => $names) {
            $dependencies[$name] = array_diff_key($names, $recursive_names);
        }

        $ordered = [];

        do {
            $remaining_count = count($declarations);

            foreach ($declarations as $name => $type_string) {
                if (!array_diff_key($dependencies[$name], $ordered)) {
                    $ordered[$name] = $type_string;
                    unset($declarations[$name]);
                }
            }
        } while (count($declarations) < $remaining_count);

        return $ordered + $declarations;
    }

    /**
     * Returns the locally-declared aliases (represented by $placeholders) a type
     * string binds to. Runs the real tokenizer substitution instead of copying its
     * rules (keyed-array keys, `Name(` callables, `$param` suffixes, `::` constants):
     * a placeholder's marker survives only where the alias would be spliced in.
     *
     * @param  array<string, InlineTypeAlias> $placeholders
     * @param  array<string, TypeAlias>|null $type_aliases
     * @return array<string, true>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getLocalTypeAliasReferences(
        string $type_string,
        Aliases $aliases,
        array $placeholders,
        ?array $type_aliases,
        ?string $self_fqcln,
    ): array {
        try {
            // A malformed type is reported with its full message by the real
            // tokenization pass; here it just has no detectable dependencies.
            $type_tokens = TypeTokenizer::getFullyQualifiedTokens(
                $type_string,
                $aliases,
                null,
                $placeholders + $type_aliases,
                $self_fqcln,
            );
        } catch (TypeParseTreeException) {
            return [];
        }

        $referenced_names = [];
        $marker_length = strlen(self::LOCAL_ALIAS_DEP_MARKER);

        foreach ($type_tokens as $token) {
            if (str_starts_with($token[0], self::LOCAL_ALIAS_DEP_MARKER)) {
                $referenced_names[substr($token[0], $marker_length)] = true;
            }
        }

        return $referenced_names;
    }

    /**
     * `@psalm-method` replaces the `@method`s of its name; the `@method`s (or `@psalm-method`s) of one name are the
     * overloads of the method
     *
     * @param array<lowercase-string, non-empty-list<MethodStorage>> $overloads
     * @param array<lowercase-string, MethodStorage> $declared
     * @param array<lowercase-string, bool> $seen whether a `@psalm-method` was seen for each name seen
     * @param lowercase-string $name
     * @return array{array<lowercase-string, non-empty-list<MethodStorage>>, array<lowercase-string, bool>}
     * @psalm-pure
     */
    private static function addPseudoMethodOverload(
        array $overloads,
        array $declared,
        array $seen,
        string $name,
        MethodStorage $method,
        bool $is_psalm_tag,
    ): array {
        $psalm_tag_seen = $seen[$name] ?? false;

        if (!isset($seen[$name], $declared[$name]) || ($is_psalm_tag && !$psalm_tag_seen)) {
            unset($overloads[$name]);
        } else {
            $overloads[$name] = [...($overloads[$name] ?? [$declared[$name]]), $method];
        }

        $seen[$name] = $is_psalm_tag || $psalm_tag_seen;

        return [$overloads, $seen];
    }

    /**
     * The class or interface named by a `@psalm-require-extends` or `@psalm-require-implements` type, and that type if
     * it has arguments: they don't change which class is required
     *
     * @return array{string, ?TGenericObject}
     * @throws TypeParseTreeException
     */
    private function parseRequirement(string $docblock_type): array
    {
        $type = $this->parseDocblockType($docblock_type, $this->class_template_types);
        $atomic_type = $type->isSingleAtomic() ? $type->getSingleAtomic() : null;

        return [
            $atomic_type instanceof TNamedObject ? $atomic_type->value : (string) $type,
            $atomic_type instanceof TGenericObject ? $atomic_type : null,
        ];
    }

    /**
     * @param array<string, array<string, Union>> $template_types
     * @throws TypeParseTreeException
     */
    private function parseDocblockType(
        string $type,
        array $template_types,
        bool $from_docblock = false,
        ?string $self_fqcln = null,
        ?string $parent_fqcln = null,
    ): Union {
        return TypeParser::parseTokens(
            TypeTokenizer::getFullyQualifiedTokens(
                $type,
                $this->aliases,
                $template_types,
                $this->type_aliases,
                $self_fqcln,
                $parent_fqcln,
            ),
            null,
            $template_types,
            $this->type_aliases,
            $from_docblock,
        );
    }

    /**
     * @psalm-mutation-free
     */
    private static function getLiteralDefaultId(PhpParser\Node\Expr $expr): ?string
    {
        if ($expr instanceof PhpParser\Node\Scalar\String_) {
            return 's' . strlen($expr->value) . ':' . $expr->value;
        }

        if ($expr instanceof PhpParser\Node\Scalar\Int_) {
            return 'i:' . $expr->value;
        }

        if ($expr instanceof PhpParser\Node\Scalar\Float_) {
            return self::getFloatId($expr->value);
        }

        if ($expr instanceof PhpParser\Node\Expr\UnaryMinus) {
            if ($expr->expr instanceof PhpParser\Node\Scalar\Int_) {
                return 'i:' . -$expr->expr->value;
            }

            if ($expr->expr instanceof PhpParser\Node\Scalar\Float_) {
                return self::getFloatId(-$expr->expr->value);
            }
        }

        if ($expr instanceof PhpParser\Node\Expr\ConstFetch) {
            $name = strtolower($expr->name->toString());

            return in_array($name, ['true', 'false', 'null'], true) ? $name : null;
        }

        if (!$expr instanceof PhpParser\Node\Expr\Array_) {
            return null;
        }

        $items = [];

        foreach ($expr->items as $item) {
            $value = $item->unpack || $item->byRef ? null : self::getLiteralDefaultId($item->value);

            if ($value === null) {
                return null;
            }

            if ($item->key === null) {
                $items[] = $value;
            } elseif ($item->key instanceof PhpParser\Node\Scalar\String_
                || $item->key instanceof PhpParser\Node\Scalar\Int_
            ) {
                $items[$item->key->value] = $value;
            } else {
                return null;
            }
        }

        $id = '[';

        foreach ($items as $key => $value) {
            $id .= (is_int($key) ? 'i' . $key : 's' . strlen($key) . ':' . $key) . '=>' . $value . ',';
        }

        return $id . ']';
    }

    /**
     * @psalm-pure
     */
    private static function getFloatId(float $value): string
    {
        // PHP folds -0.0 into 0.0
        return 'f:' . var_export($value === 0.0 ? 0.0 : $value, true);
    }
}
