<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use LogicException;
use PhpParser;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\DocComment;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Exception\DocblockParseException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\NativeClassTaintAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\Statements\ReturnAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\MethodSignatureInheritor;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\AssignmentMapVisitor;
use Psalm\Internal\PhpVisitor\FuncGetArgsVisitor;
use Psalm\Internal\PhpVisitor\KeptReferenceVisitor;
use Psalm\Internal\PhpVisitor\ThisReturnVisitor;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\FunctionDocblockComment;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Scanner\VarDocblockComment;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\TypeVisitor\FunctionPurityTemplateReplacer;
use Psalm\Issue\DuplicateFunction;
use Psalm\Issue\DuplicateMethod;
use Psalm\Issue\DuplicateParam;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\MissingPropertyType;
use Psalm\Issue\ParseError;
use Psalm\Issue\PrivateFinalMethod;
use Psalm\IssueBuffer;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\NamedArguments;
use Psalm\Storage\Possibilities;
use Psalm\Storage\PropertyStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;
use ReflectionFunction;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_fill_keys;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_values;
use function count;
use function end;
use function in_array;
use function is_array;
use function is_string;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function trim;

/**
 * @internal
 */
final class FunctionLikeNodeScanner
{
    private readonly string $file_path;

    private readonly Config $config;

    public ?FunctionLikeStorage $storage = null;

    /**
     * @param array<string, non-empty-array<string, Union>> $existing_function_template_types
     * @param array<string, TypeAlias> $type_aliases
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly FileScanner $file_scanner,
        private readonly FileStorage $file_storage,
        private readonly Aliases $aliases,
        private readonly array $type_aliases,
        private readonly ?ClassLikeStorage $classlike_storage,
        private readonly array $existing_function_template_types,
    ) {
        $this->file_path = $file_storage->file_path;
        $this->config = Config::getInstance();
    }

    /**
     * @param list<array{entry: string, offset: int}> $overloads
     */
    private function addOverloads(
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        PhpParser\Comment\Doc $doc_comment,
        array $overloads,
        string $cased_function_id,
    ): void {
        // the templates of the class and of the function itself, which the overload's parameter types may use
        $template_types = [
            ...$this->existing_function_template_types,
            ...($this->classlike_storage->template_types ?? []),
            ...($storage->template_types ?? []),
        ];
        $template_map = array_fill_keys(array_keys($template_types), true);

        $type_alias_map = array_fill_keys(array_keys($this->type_aliases), true);

        foreach ($overloads as ['entry' => $entry, 'offset' => $offset]) {
            try {
                $overload_node = PseudoMethodParser::parse(
                    $this->codebase,
                    $this->aliases,
                    $stmt,
                    $doc_comment,
                    'overload' . $entry,
                    $offset,
                    [],
                    $template_map,
                    $type_alias_map,
                );
            } catch (DocblockParseException $e) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    '@psalm-overload ' . trim($entry) . ' is not a valid overload'
                        . ($e->getPrevious() !== null ? ': ' . $e->getPrevious()->getMessage() : '')
                        . ' in docblock for ' . $cased_function_id,
                    new CodeLocation($this->file_scanner, $stmt, null, true),
                );

                continue;
            }

            $overload_scanner = new self(
                $this->codebase,
                $this->file_scanner,
                $this->file_storage,
                $this->aliases,
                $this->type_aliases,
                null,
                $template_types,
            );

            /** @var MethodStorage $overload_storage */
            $overload_storage = $overload_scanner->start($overload_node, true);

            $storage->setDetail('docblock_issues', [...($storage->details?->docblock_issues ?? []), ...($overload_storage->details?->docblock_issues ?? [])]);
            $storage->ownDetails()->overloads[] = $overload_storage;
        }
    }

    /**
     * @param  bool $fake_method in the case of @method annotations we do something a little strange
     * @return FunctionStorage|MethodStorage|false false if the function-like is declared already, or not at the
     *     analysed PHP version
     */
    public function start(
        PhpParser\Node\FunctionLike $stmt,
        bool $fake_method = false,
        ?PhpParser\Comment\Doc $doc_comment = null,
    ): FunctionStorage|MethodStorage|false {
        if ($stmt instanceof PhpParser\Node\Expr\Closure
            || $stmt instanceof PhpParser\Node\Expr\ArrowFunction
        ) {
            $this->codebase->scanner->queueClassLikeForScanning('Closure');
        }

        $functionlike_info = $this->createStorageForFunctionLike($stmt, $fake_method);

        if ($functionlike_info === false) {
            return false;
        }

        [$cased_function_id, $storage, $function_id, $is_functionlike_override, $docblock_info] = $functionlike_info;

        // only for the methods the class declares, not for its pseudo-methods, nor the closures and hooks in it
        $classlike_storage = $stmt instanceof PhpParser\Node\Stmt\ClassMethod && !$fake_method
            ? $this->classlike_storage
            : null;

        if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
            $storage->cased_name = $stmt->name->name;
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Function_) {
            $storage->cased_name = $cased_function_id;
        }

        $storage->location = new CodeLocation(
            $this->file_scanner,
            $stmt instanceof PhpParser\Node\Stmt\ClassMethod || $stmt instanceof PhpParser\Node\Stmt\Function_
                ? $stmt->name
                : $stmt,
            null,
            true,
        );
        $storage->stmt_location = new CodeLocation($this->file_scanner, $stmt);

        $existing_params = $this->addParams(
            $stmt,
            $storage,
            $cased_function_id,
            $fake_method,
            $classlike_storage?->name,
            $is_functionlike_override,
        );

        if ($stmt instanceof PhpParser\Node\PropertyHook) {
            $this->addPropertyTypeToHook($stmt, $storage);
        }

        if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod
            && $storage instanceof MethodStorage
            && $stmt->stmts
        ) {
            $this->inferFromMethodBody($stmt, $stmt->stmts, $storage, $classlike_storage);
        }

        if (($stmt instanceof PhpParser\Node\Stmt\Function_ || $stmt instanceof PhpParser\Node\Stmt\ClassMethod)
            && $stmt->stmts
            && str_starts_with($stmt->name->name, 'assert')
        ) {
            $storage->setDetail('assertions', $this->inferAssertions($stmt->stmts, $storage, $existing_params));
        }

        // the calls in the body of a file to analyze are scanned, see ExpressionScanner
        if (!$this->file_scanner->will_analyze
            && $this->file_scanner->may_call_func_get_args
            && FuncGetArgsVisitor::callsFuncGetArgs($stmt->getStmts() ?? [])
        ) {
            $storage->setFlag(FunctionLikeStorage::VARIADIC, true);
        }

        $parser_return_type = $stmt->getReturnType();

        if ($parser_return_type) {
            $storage->return_type_location = new CodeLocation($this->file_scanner, $parser_return_type);
            $storage->return_type = $this->resolveTypeHint($parser_return_type, $storage->return_type_location, $stmt);

            if ($stmt->returnsByRef()) {
                /** @psalm-suppress InaccessibleProperty We just created this type */
                $storage->return_type->by_ref = true;
            }

            $storage->signature_return_type = $storage->return_type;
            $storage->signature_return_type_location = $storage->return_type_location;
        }

        if ($stmt->returnsByRef()) {
            $storage->setFlag(FunctionLikeStorage::RETURNS_BY_REF, true);
        }

        $own_doc_comment = $stmt->getDocComment();

        if ($own_doc_comment !== null && $doc_comment !== null) {
            // a closure assigned to a variable may carry annotations both on the
            // variable's docblock and inline on the closure itself; merge them so
            // that everything declared on the variable (e.g. an auto-added purity
            // annotation) still applies to the closure. Tags appearing in both
            // are kept, so a genuine conflict is reported as a duplicate tag.
            $doc_comment = self::mergeDocComments($own_doc_comment, $doc_comment);
        } else {
            $doc_comment = $own_doc_comment ?? $doc_comment;
        }

        if ($classlike_storage && ($classlike_storage->flags & ClassLikeStorage::IS_TRAIT) === 0) {
            $storage->internal = [...$classlike_storage->internal, ...$storage->internal];
        }

        // private methods are only called by their class, except in traits where the using classes call them
        if ($classlike_storage
            && ($classlike_storage->details?->named_arguments === NamedArguments::NOT_ALLOWED
                || !$stmt instanceof PhpParser\Node\Stmt\ClassMethod
                || !$stmt->isPrivate()
                || ($classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0)
        ) {
            $storage->setDetail('named_arguments', $classlike_storage->details?->named_arguments);
        }

        if ($doc_comment) {
            $code_location = new CodeLocation($this->file_scanner, $stmt, null, true);

            if ($docblock_info === null) {
                try {
                    $docblock_info = FunctionLikeDocblockParser::parse(
                        $this->codebase,
                        $doc_comment,
                        $code_location,
                        $cased_function_id,
                    );
                } catch (DocblockParseException $e) {
                    $storage->ownDetails()->docblock_issues[] = FunctionLikeDocblockParser::getDocblockIssue(
                        $e,
                        $cased_function_id,
                        $code_location,
                    );
                }
            }

            if ($docblock_info) {
                if ($docblock_info->since_php_version_id !== null && !$this->aliases->namespace) {
                    $previous_function = $stmt instanceof PhpParser\Node\Stmt\Function_ && $function_id !== null
                        ? ($this->file_storage->functions[$function_id] ?? null)
                        : null;

                    // Only the first declaration dates the function, even when its signature changes.
                    $storage->setDetail('since_php_version_id', $previous_function
                        ? $previous_function->details?->since_php_version_id
                        : $docblock_info->since_php_version_id);
                }

                FunctionLikeDocblockScanner::addDocblockInfo(
                    $this->codebase,
                    $this->file_scanner,
                    $this->file_storage,
                    $this->aliases,
                    $this->type_aliases,
                    $this->classlike_storage,
                    $this->existing_function_template_types,
                    $storage,
                    $stmt,
                    $docblock_info,
                    $code_location,
                    $is_functionlike_override,
                    $fake_method,
                    $cased_function_id,
                );

                if ($stmt instanceof PhpParser\Node\PropertyHook && $stmt->name->toLowerString() === 'get') {
                    $this->addIgnoredReturnIssuesToProperty($stmt, $storage);
                }

                if ($docblock_info->overloads !== []
                    && ($stmt instanceof PhpParser\Node\Stmt\Function_ || $classlike_storage)
                ) {
                    $this->addOverloads($storage, $stmt, $doc_comment, $docblock_info->overloads, $cased_function_id);
                }
            }
        }

        // register the functionlike once the @since check has been completed
        if ($stmt instanceof PhpParser\Node\Stmt\Function_
            && $function_id !== null
            && $storage instanceof FunctionStorage
        ) {
            $this->registerFunction($function_id, $storage);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\ClassMethod
            && $classlike_storage
            && $storage instanceof MethodStorage
        ) {
            self::registerMethod($stmt, $storage, $classlike_storage);

            if ($stmt->name->toLowerString() === '__construct') {
                $this->addPromotedProperties($stmt, $storage, $classlike_storage, $cased_function_id);

                if ($this->config->infer_property_types_from_constructor) {
                    $this->inferPropertyTypeFromConstructor($stmt, $storage, $classlike_storage);
                }
            }
        }

        $this->applyAttributes($stmt, $storage, $classlike_storage);

        if ($stmt instanceof PhpParser\Node\PropertyHook) {
            // what the property suppresses is suppressed in its hooks
            $storage->setDetail('suppressed_issues', ($storage->details?->suppressed_issues ?? []) + ($this->getHookPropertyStorage($stmt)->details?->suppressed_issues ?? []));
        }

        return $storage;
    }

    /**
     * What the shape of the body of a method tells: whether it is the getter of a property, and whether it returns
     * `$this`
     *
     * @param non-empty-array<PhpParser\Node\Stmt> $stmts
     */
    private function inferFromMethodBody(
        PhpParser\Node\Stmt\ClassMethod $stmt,
        array $stmts,
        MethodStorage $storage,
        ?ClassLikeStorage $classlike_storage,
    ): void {
        $last_stmt = end($stmts);
        $returned = $last_stmt instanceof PhpParser\Node\Stmt\Return_ ? $last_stmt->expr : null;

        if ($classlike_storage
            && $returned
            && count($stmts) === 1
            && !$stmt->params
            && !$classlike_storage->isMutationFree()
        ) {
            $property_name = StringStartScanner::getOwnPropertyName($returned);
            $property = $property_name !== null ? $classlike_storage->properties[$property_name] ?? null : null;

            if ($property?->type && !$property->details?->hook_get) {
                if ($this->config->assume_getters_mutation_free) {
                    $storage->capabilities = Capabilities::MUTATION_FREE & $storage->capabilities;
                    $storage->setFlag(FunctionLikeStorage::MUTATION_FREE_ASSUMED, !$stmt->isFinal() && ($classlike_storage->flags & ClassLikeStorage::FINAL) === 0);
                }

                $property->getter_method = $stmt->name->toLowerString();
            }
        }

        if ($returned instanceof PhpParser\Node\Expr\Variable && $returned->name === 'this') {
            $storage->setFlag(FunctionLikeStorage::PROBABLY_FLUENT, true);
        } elseif ($last_stmt instanceof PhpParser\Node\Stmt\Return_) {
            return;
        }

        // the body only proves what the method returns if no override can replace it; a `void` or `never`
        // method can't return `$this`
        if (($storage->flags & FunctionLikeStorage::IS_STATIC) === 0
            && (($storage->flags & FunctionLikeStorage::FINAL) !== 0 || $storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE)
            && !($stmt->returnType instanceof PhpParser\Node\Identifier
                && in_array($stmt->returnType->toLowerString(), ['void', 'never'], true))
            && ThisReturnVisitor::returnsOnlyThis($stmts)
        ) {
            $storage->setFlag(FunctionLikeStorage::RETURNS_THIS, true);
        }
    }

    private function registerFunction(string $function_id, FunctionStorage $storage): void
    {
        if ($this->codebase->register_stub_files) {
            $this->codebase->functions->addGlobalFunction($function_id, $storage);
        } else {
            $this->codebase->functions->addGlobalFunctionOfCode(
                $function_id,
                $storage,
                $this->file_path,
                $this->codebase,
            );
        }

        $this->file_storage->functions[$function_id] = $storage;
        $this->file_storage->declaring_function_ids[$function_id] = strtolower($this->file_path);
    }

    private static function registerMethod(
        PhpParser\Node\Stmt\ClassMethod $stmt,
        MethodStorage $storage,
        ClassLikeStorage $classlike_storage,
    ): void {
        $method_name_lc = $stmt->name->toLowerString();
        $method_id = new MethodIdentifier($classlike_storage->name, $method_name_lc);

        $classlike_storage->methods[$method_name_lc] = $storage;

        $classlike_storage->declaring_method_ids[$method_name_lc]
            = $classlike_storage->appearing_method_ids[$method_name_lc]
            = $method_id;

        if (!$stmt->isPrivate()
            || $method_name_lc === '__construct'
            || $method_name_lc === '__clone'
            || ($classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
        ) {
            $classlike_storage->inheritable_method_ids[$method_name_lc] = $method_id;
        }

        $classlike_storage->overridden_method_ids[$method_name_lc] ??= [];

        if (($storage->flags & FunctionLikeStorage::FINAL) !== 0 && $method_name_lc === '__construct') {
            // a bit of a hack, but makes sure that `new static` works for these classes
            $classlike_storage->setFlag(ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE, true);
        }
    }

    /**
     * Declares the properties the constructor $stmt promotes its parameters to
     */
    private function addPromotedProperties(
        PhpParser\Node\Stmt\ClassMethod $stmt,
        MethodStorage $storage,
        ClassLikeStorage $classlike_storage,
        string $cased_function_id,
    ): void {
        foreach ($stmt->params as $param) {
            if (!$param->isPromoted()
                || !$param->var instanceof PhpParser\Node\Expr\Variable
                || !is_string($param->var->name)
            ) {
                continue;
            }

            $param_offset = $storage->getParamOffset($param->var->name);

            if ($param_offset === null) {
                continue;
            }

            $param_storage = $storage->params[$param_offset];

            $existing_property = $classlike_storage->properties[$param_storage->name] ?? null;

            // only a property declared in the same file clashes; stubs refine properties from reflection and
            // other stubs
            if ($existing_property
                && $existing_property->location
                && $existing_property->location->file_path === $this->file_path
                && $param_storage->location
            ) {
                IssueBuffer::maybeAdd(
                    new ParseError(
                        'Promoted property ' . $param_storage->name . ' clashes with an existing property',
                        $param_storage->location,
                    ),
                );

                $storage->setFlag(FunctionLikeStorage::HAS_VISITOR_ISSUES, true);
                $this->file_storage->setFlag(FileStorage::HAS_VISITOR_ISSUES, true);
                continue;
            }

            $var_comment = $this->getPromotedPropertyComment(
                $param,
                $classlike_storage,
                $storage,
                $cased_function_id,
            );
            $var_comment_type = $var_comment?->type;

            //both way to document type were used
            if ($param_storage->type && $param_storage->type->from_docblock && $var_comment_type) {
                $this->file_storage->scan_issues[] = new InvalidDocblock(
                    'Param ' . $param_storage->name . ' of ' . $cased_function_id .
                    ' should be documented as a param or a property, not both',
                    new CodeLocation($this->file_scanner, $param, null, true),
                );
            }

            //no docblock type was provided for param but we have one for property
            if ($var_comment !== null && $var_comment_type) {
                $param_storage->type = $param_storage->signature_type
                    ? TypeHintResolver::applyToDocblockType($param_storage->signature_type, $var_comment_type)
                    : $var_comment_type;
                $param_storage->type_location = $var_comment->getTypeLocation($this->file_scanner)
                    ?? $param_storage->type_location;
                /** @psalm-suppress UnusedMethodCall */
                $var_comment_type->queueClassLikesForScanning($this->codebase, $this->file_storage);
            }

            $property_storage = $classlike_storage->properties[$param_storage->name] = new PropertyStorage();
            $property_storage->is_static = false;
            $property_storage->type = $param_storage->type;

            if ($property_storage->type) {
                // `@param Closure[P](): int $f`: the property holds closures of any purity P allows
                (new FunctionPurityTemplateReplacer())->traverse($property_storage->type);
            }

            $property_storage->signature_type = $param_storage->signature_type;
            $property_storage->signature_type_location = $param_storage->signature_type_location;
            $property_storage->type_location = $param_storage->type_location;
            $property_storage->setFlag(PropertyStorage::HAS_DOCBLOCK_TYPE, ($param_storage->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) !== 0 || $var_comment_type !== null);
            $property_storage->location = $param_storage->location;
            $property_storage->stmt_location = new CodeLocation($this->file_scanner, $param);
            $property_storage->setFlag(PropertyStorage::HAS_DEFAULT, (bool)$param->default);
            $property_storage->setFlag(PropertyStorage::NATIVE_READONLY, $param->isReadonly() || ($classlike_storage->flags & ClassLikeStorage::READONLY) !== 0);
            $property_storage->setFlag(PropertyStorage::READONLY, ($property_storage->flags & PropertyStorage::NATIVE_READONLY) !== 0);
            $property_storage->setDetail('attributes', $param_storage->details?->attributes ?? []);
            // a promoted property is a source if the docblock of its parameter says so, a name in the docblock of
            // the constructor only makes the parameter one
            $property_storage->setDetail('taint_source_types', $this->getTaintSources($param, $storage));
            $param_storage->setDetail('taint_source_types', ($param_storage->details?->taint_source_types ?? 0) | ($property_storage->details?->taint_source_types ?? 0));
            self::applyPromotedPropertyDocblockAndAttributes($property_storage, $classlike_storage, $var_comment);
            $param_storage->setFlag(FunctionLikeParameter::PROMOTED_PROPERTY, true);
            $property_storage->setFlag(PropertyStorage::IS_PROMOTED, true);

            $property_id = $classlike_storage->name . '::$' . $param_storage->name;

            $param_location = new CodeLocation($this->file_scanner, $param, null, true);

            if (($classlike_storage->flags & ClassLikeStorage::READONLY) !== 0 && !$property_storage->signature_type) {
                $this->file_storage->scan_issues[] = new MissingPropertyType(
                    'Properties of readonly classes must have a type',
                    $param_location,
                    $property_id,
                );
            }

            $hints_php_version_id = StatementsProvider::getPhpVersionIdOfFile($this->codebase, $this->file_path);

            if ($hints_php_version_id < 8_00_00) {
                $classlike_storage->ownDetails()->docblock_issues[] = new ParseError(
                    'Constructor property promotion is only available in PHP 8.0 and later, but '
                        . $property_id . ' uses it',
                    $param_location,
                );
            }

            PropertyVisibilityResolver::resolve(
                $hints_php_version_id,
                $classlike_storage,
                $property_storage,
                $param->flags,
                $param_location,
                $property_id,
            );

            PropertyHookResolver::resolve(
                $param->hooks,
                $property_storage,
                $classlike_storage,
                $this->codebase,
                $this->file_scanner,
                $this->file_storage,
                $this->aliases,
                $param_location,
                $property_id,
            );

            if ($property_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                $classlike_storage->inheritable_property_ids[$param_storage->name] = $property_id;
            }

            $classlike_storage->declaring_property_ids[$param_storage->name] = $classlike_storage->name;
            $classlike_storage->appearing_property_ids[$param_storage->name] = $property_id;
            $classlike_storage->initialized_properties[$param_storage->name] = true;
        }
    }

    private function applyAttributes(
        PhpParser\Node\FunctionLike $stmt,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $classlike_storage,
    ): void {
        $docblock_has_mutations_annotation = ($storage->flags & FunctionLikeStorage::HAS_MUTATIONS_ANNOTATION) !== 0;
        $internal_to = $classlike_storage->name ?? $this->aliases->namespace ?? '';

        foreach ($this->getAttributes($stmt->getAttrGroups()) as $attribute) {
            // like `@pure`, the PhpStorm attribute gives way to a purity tag of the docblock
            if ($attribute->fq_class_name === 'Psalm\\Pure'
                || ($attribute->fq_class_name === 'JetBrains\\PhpStorm\\Pure'
                    && !$docblock_has_mutations_annotation)
            ) {
                $storage->setFlag(FunctionLikeStorage::SPECIALIZE_CALL, true);
                $storage->capabilities = Capabilities::NONE;
                $storage->setFlag(FunctionLikeStorage::HAS_MUTATIONS_ANNOTATION, true);

                if ($storage instanceof MethodStorage) {
                    $storage->setFlag(FunctionLikeStorage::MUTATION_FREE_ASSUMED, false);
                }
            }

            if ($attribute->fq_class_name === 'NoDiscard') {
                $storage->setFlag(FunctionLikeStorage::NO_DISCARD, true);
            }

            if (AttributeResolver::isDeprecation($attribute->fq_class_name)) {
                $storage->deprecated = true;
            }

            if ($attribute->fq_class_name === 'Psalm\\Internal' && !$storage->internal && $internal_to !== '') {
                $storage->internal = [NamespaceAnalyzer::getNameSpaceRoot($internal_to)];
            }

            if ($attribute->fq_class_name === 'Psalm\\ExternalMutationFree') {
                if ($storage instanceof MethodStorage && ($storage->flags & FunctionLikeStorage::MUTATION_FREE_ASSUMED) !== 0) {
                    // like an annotation in the docblock, it replaces what a getter is assumed to do
                    $storage->capabilities = Capabilities::ALL;
                    $storage->setFlag(FunctionLikeStorage::MUTATION_FREE_ASSUMED, false);
                }

                $storage->capabilities = $storage->capabilities & Capabilities::EXTERNAL_MUTATION_FREE;
                $storage->setFlag(FunctionLikeStorage::HAS_MUTATIONS_ANNOTATION, true);
            }

            if ($attribute->fq_class_name === 'JetBrains\\PhpStorm\\NoReturn') {
                $storage->return_type = Type::getNever();
            }

            $storage->ownDetails()->attributes[] = $attribute;
        }
    }

    /**
     * @param array<PhpParser\Node\AttributeGroup> $attr_groups
     * @return list<AttributeStorage>
     */
    private function getAttributes(array $attr_groups): array
    {
        return AttributeResolver::resolveGroups(
            $this->codebase,
            $this->file_scanner,
            $this->file_storage,
            $this->aliases,
            $attr_groups,
            $this->classlike_storage->name ?? null,
        );
    }

    /**
     * @param Identifier|IntersectionType|Name|NullableType|UnionType $hint
     */
    private function resolveTypeHint(
        PhpParser\NodeAbstract $hint,
        CodeLocation $location,
        PhpParser\Node\FunctionLike $stmt,
    ): Union {
        return TypeHintResolver::resolve(
            $hint,
            $location,
            $this->codebase,
            $this->file_storage,
            $this->classlike_storage,
            $this->aliases,
            StatementsProvider::getPhpVersionIdOfFile($this->codebase, $this->file_path),
            $stmt instanceof PhpParser\Node\Expr\Closure || $stmt instanceof PhpParser\Node\Expr\ArrowFunction,
        );
    }

    /**
     * Gives the constructor $stmt scanned (see start()), if it is unannotated and trivial, what it needs (see
     * getTrivialConstructorCapabilities()). The body of a stubbed constructor is not what runs, so it is never trivial.
     */
    public function applyTrivialConstructorCapabilities(PhpParser\Node\FunctionLike $stmt): void
    {
        $storage = $this->storage;
        $classlike_storage = $this->classlike_storage;

        if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod
            && $storage instanceof MethodStorage
            && ($storage->flags & FunctionLikeStorage::STUBBED) === 0
            && $classlike_storage !== null
            && ($classlike_storage->flags & ClassLikeStorage::IS_TRAIT) === 0
            && strtolower($stmt->name->name) === '__construct'
            && ($storage->flags & FunctionLikeStorage::HAS_MUTATIONS_ANNOTATION) === 0
            && ($storage->details?->purity_from_templates ?? []) === []
            && ($storage->details?->conditional_capabilities ?? []) === []
            && $storage->details?->capabilities_type === null
            && $storage->capabilities === Capabilities::ALL
        ) {
            $trivial = self::getTrivialConstructorCapabilities($stmt, $classlike_storage);

            if ($trivial !== null) {
                [$storage->capabilities, $storage->ownMethodDetails()->trivial_constructor_properties] = $trivial;
            }
        }
    }

    /**
     * What a constructor without a purity annotation needs, if it is trivial: it only assigns its parameters or
     * constant values to properties its class declares before it (or promotes), without hooks. It needs nothing
     * if it does nothing, else write-this-props: it can't keep a reference to the new object anywhere, so `new`
     * gives a fresh object (see NewAnalyzer). Decided from the constructor's own syntax only, so it is the same
     * whatever else is scanned. Anything else (a call, `parent::__construct()` included, a by-reference
     * parameter, a default making an object or calling something, an undeclared or hooked property, `$this`
     * stored anywhere) makes it non-trivial: null. Also returns the properties it assigns, which a class
     * extending its class may redeclare with hooks (see NewAnalyzer).
     *
     * @return array{Capabilities::NONE|Capabilities::WRITE_THIS_PROPS, list<string>}|null
     * @psalm-mutation-free
     */
    private static function getTrivialConstructorCapabilities(
        PhpParser\Node\Stmt\ClassMethod $stmt,
        ClassLikeStorage $classlike_storage,
    ): ?array {
        if ($stmt->stmts === null) {
            return null;
        }

        $param_names = [];
        $assigned = [];

        foreach ($stmt->params as $param) {
            if ($param->byRef
                || !$param->var instanceof PhpParser\Node\Expr\Variable
                || !is_string($param->var->name)
                || ($param->default !== null && !self::isConstantValue($param->default))
                || $param->hooks !== []
            ) {
                return null;
            }

            $param_names[$param->var->name] = true;

            if ($param->flags !== 0) {
                $assigned[] = $param->var->name;
            }
        }

        foreach ($stmt->stmts as $inner_stmt) {
            if (!$inner_stmt instanceof PhpParser\Node\Stmt\Expression
                || !$inner_stmt->expr instanceof PhpParser\Node\Expr\Assign
            ) {
                return null;
            }

            $property_name = StringStartScanner::getOwnPropertyName($inner_stmt->expr->var);
            $property = $property_name !== null ? $classlike_storage->properties[$property_name] ?? null : null;
            $value = $inner_stmt->expr->expr;

            if ($property_name === null
                || $property === null
                || $property->is_static
                || $property->details?->hook_get !== null
                || $property->details?->hook_set !== null
                || !($value instanceof PhpParser\Node\Expr\Variable
                    ? is_string($value->name) && isset($param_names[$value->name])
                    : self::isConstantValue($value))
            ) {
                return null;
            }

            $assigned[] = $property_name;
        }

        return [$assigned !== [] ? Capabilities::WRITE_THIS_PROPS : Capabilities::NONE, $assigned];
    }

    /**
     * The taints of `@psalm-taint-source` in the docblock of $param, the property of a promoted one taking `none`
     */
    private function getTaintSources(PhpParser\Node\Param $param, FunctionLikeStorage $storage): ?int
    {
        $doc_comment = $param->getDocComment();

        if ($doc_comment === null || !str_contains($doc_comment->getText(), '@psalm-taint-source')) {
            return null;
        }

        $docblock_issues = $storage->details?->docblock_issues ?? [];
        $taint_sources = FunctionLikeDocblockParser::getDeclarationTaintSources(
            $this->codebase,
            DocComment::parsePreservingLength($doc_comment, true),
            new CodeLocation($this->file_scanner, $param, null, true),
            $param->isPromoted() ? 'property' : 'parameter',
            $param->isPromoted(),
            $docblock_issues,
            $this->file_storage->scan_issues,
        );
        $storage->setDetail('docblock_issues', $docblock_issues);

        return $taint_sources;
    }

    private static function isDeprecated(PhpParser\Node\Param $param): bool
    {
        $doc_comment = $param->getDocComment();

        return $doc_comment !== null
            && str_contains($doc_comment->getText(), '@deprecated')
            && isset(DocComment::parsePreservingLength($doc_comment, true)->tags['deprecated']);
    }

    /**
     * The `@var` docblock of a promoted parameter, which documents its property
     */
    private function getPromotedPropertyComment(
        PhpParser\Node\Param $param,
        ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        string $cased_function_id,
    ): ?VarDocblockComment {
        $doc_comment = $param->getDocComment();

        if (!$doc_comment) {
            return null;
        }

        $template_types = $this->existing_function_template_types + ($classlike_storage->template_types ?: []);

        $location = new CodeLocation($this->file_scanner, $param, null, true);

        $var_comments = CommentAnalyzer::getTypeFromComment(
            $this->codebase,
            $doc_comment,
            $this->file_scanner,
            $this->aliases,
            $template_types,
            $this->type_aliases,
            static function (DocblockParseException $e) use ($storage, $cased_function_id, $location): void {
                $storage->ownDetails()->docblock_issues[] = FunctionLikeDocblockParser::getDocblockIssue(
                    $e,
                    $cased_function_id,
                    $location,
                );
            },
        );

        return array_pop($var_comments);
    }

    /**
     * Applies the docblock and the attributes of a promoted property the way a declared property's are applied
     */
    private static function applyPromotedPropertyDocblockAndAttributes(
        PropertyStorage $property_storage,
        ClassLikeStorage $classlike_storage,
        ?VarDocblockComment $var_comment,
    ): void {
        $internal = ClassLikeNodeScanner::getInternalPropertyNamespace($classlike_storage);

        if ($var_comment !== null) {
            $property_storage->setFlag(PropertyStorage::READONLY, ($property_storage->flags & PropertyStorage::READONLY) !== 0 || $var_comment->readonly);
            $property_storage->setFlag(PropertyStorage::ALLOW_PRIVATE_MUTATION, $var_comment->allow_private_mutation);
            $property_storage->setDetail('suppressed_issues', $var_comment->suppressed_issues);
            $property_storage->setFlag(PropertyStorage::DEPRECATED, $var_comment->deprecated);
            $property_storage->description = $var_comment->description;
            $property_storage->internal = $var_comment->psalm_internal;

            if ($property_storage->internal === [] && $var_comment->internal) {
                $property_storage->internal = $internal;
            }
        }

        foreach ($property_storage->details?->attributes ?? [] as $attribute) {
            if (AttributeResolver::isDeprecation($attribute->fq_class_name)) {
                $property_storage->setFlag(PropertyStorage::DEPRECATED, true);
            }

            if ($attribute->fq_class_name === 'Psalm\\Internal' && !$property_storage->internal) {
                $property_storage->internal = $internal;
            }

            if ($attribute->fq_class_name === 'Psalm\\Readonly') {
                $property_storage->setFlag(PropertyStorage::READONLY, true);
            }
        }
    }

    /**
     * Whether $expr is a constant value, which evaluating can't do anything: a scalar without variables,
     * a constant, or an array of those
     *
     * @psalm-mutation-free
     */
    private static function isConstantValue(PhpParser\Node\Expr $expr): bool
    {
        if (ExpressionResolver::hasNoSubExpression($expr)
            || ($expr instanceof PhpParser\Node\Expr\ClassConstFetch
                && $expr->class instanceof PhpParser\Node\Name
                && $expr->name instanceof PhpParser\Node\Identifier)
        ) {
            return true;
        }

        if ($expr instanceof PhpParser\Node\Expr\UnaryMinus || $expr instanceof PhpParser\Node\Expr\UnaryPlus) {
            return self::isConstantValue($expr->expr);
        }

        if ($expr instanceof PhpParser\Node\Expr\Array_) {
            foreach ($expr->items as $item) {
                if ($item->byRef
                    || $item->unpack
                    || ($item->key !== null && !self::isConstantValue($item->key))
                    || !self::isConstantValue($item->value)
                ) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Merges two docblocks into one by unioning their tags. Used to combine a
     * closure's own inline docblock (primary) with the docblock of the variable
     * it is assigned to (secondary), so annotations declared on the variable
     * still apply to the closure. Tags are not deduplicated, so a tag present in
     * both — e.g. a conflicting @param or @return — survives into the merged
     * docblock and is reported by the usual duplicate-tag detection. The result
     * keeps the primary's source position so any reported docblock issue still
     * points at real code.
     */
    private static function mergeDocComments(
        PhpParser\Comment\Doc $primary,
        PhpParser\Comment\Doc $secondary,
    ): PhpParser\Comment\Doc {
        $primary_parsed = DocComment::parsePreservingLength($primary, true);
        $secondary_parsed = DocComment::parsePreservingLength($secondary, true);

        // The tags of both docblocks are unioned rather than deduplicated: a tag
        // that appears in both (e.g. a conflicting @param or @return) is kept so
        // that the duplicate-tag detection in FunctionLikeDocblockParser fires on
        // the merged docblock, just as it would within a single docblock.
        // parsePreservingLength pads the tag text to keep source offsets, so the
        // lines are trimmed before being re-rendered.
        $tags = [];

        foreach ([$primary_parsed->tags, $secondary_parsed->tags] as $parsed_tags) {
            foreach ($parsed_tags as $type => $lines) {
                foreach ($lines as $line) {
                    $tags[$type][] = trim($line);
                }
            }
        }

        $description = $primary_parsed->description !== ''
            ? $primary_parsed->description
            : $secondary_parsed->description;

        $merged = new ParsedDocblock($description, $tags);

        return new PhpParser\Comment\Doc(
            $merged->render(''),
            $primary->getStartLine(),
            $primary->getStartFilePos(),
            $primary->getStartTokenPos(),
            $primary->getEndLine(),
            $primary->getEndFilePos(),
            $primary->getEndTokenPos(),
        );
    }

    /**
     * What an `assert*` function made only of `if (...) { throw ...; }` statements proves once it returns
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param array<string, int> $existing_params the offsets of the parameters by variable id
     * @return list<Possibilities>
     */
    private function inferAssertions(array $stmts, FunctionLikeStorage $storage, array $existing_params): array
    {
        // the conditions that are false once the function returns, and the branches that may run between them
        $steps = [];
        $may_have_returned = false;

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Nop) {
                continue;
            }

            if (!$stmt instanceof PhpParser\Node\Stmt\If_ || !self::alwaysThrows($stmt->stmts)) {
                return [];
            }

            if ($may_have_returned) {
                continue;
            }

            $steps[] = $stmt->cond;
            $has_other_branch = false;

            foreach ([...$stmt->elseifs, ...($stmt->else ? [$stmt->else] : [])] as $branch) {
                if (!self::alwaysThrows($branch->stmts)) {
                    $has_other_branch = true;
                    $may_have_returned = $may_have_returned
                        || ScopeAnalyzer::getControlActions($branch->stmts, null, [], false)
                            !== [ScopeAnalyzer::ACTION_NONE];
                } elseif ($branch instanceof PhpParser\Node\Stmt\Else_) {
                    continue;
                }

                // the condition of an `elseif` is not checked after another branch
                $steps[] = $branch instanceof PhpParser\Node\Stmt\ElseIf_ && !$has_other_branch
                    ? $branch->cond
                    : $branch;
            }
        }

        $assertions = [];

        // from where a condition assigns a parameter, what is said of it is no longer about the argument; what
        // is said of a property of $this still holds for the caller
        $assigned_var_ids = [];
        $class_name = $this->classlike_storage->name ?? null;

        foreach ($steps as $step) {
            if (!$step instanceof PhpParser\Node\Expr) {
                $written_var_ids = FormulaGenerator::getRootVarIds(
                    FormulaGenerator::getWrittenExprs([$step], false),
                    $class_name,
                );
                $assigned_var_ids += $written_var_ids;
                $assertions = self::getLastingAssertions(
                    $assertions,
                    $storage,
                    $existing_params,
                    // with what the branch gives to calls, which may write it
                    $written_var_ids + AssignmentMapVisitor::collect([$step], $class_name)->getAssignedVarIds(),
                );

                continue;
            }

            $condition = $step;
            $cond_id = spl_object_id($condition);

            $if_clauses = FormulaGenerator::getFormula(
                $cond_id,
                $cond_id,
                $condition,
                $class_name,
                $this->file_scanner,
                null,
            );

            $assigned_by_condition = FormulaGenerator::getAssignedVarIds($condition, $class_name, null);
            $assigned_var_ids += $assigned_by_condition;

            try {
                $negated_formula = FormulaGenerator::getNegatedFormula(
                    $if_clauses,
                    $condition,
                    $cond_id,
                    $class_name,
                    $this->file_scanner,
                    null,
                );
            } catch (ComplicatedExpressionException) {
                $negated_formula = [];
            }

            $truths = Algebra::getTruthsFromFormula($negated_formula);
            $is_understood = $truths !== [];
            $new_assertions = [];

            foreach ($truths as $var_id => $rule) {
                $param_offset = $existing_params[$var_id] ?? null;

                if ($param_offset !== null
                    ? isset($assigned_var_ids[$var_id])
                    : !str_starts_with($var_id, '$this->')
                ) {
                    continue;
                }

                foreach ($rule as $rule_part) {
                    if (count($rule_part) > 1) {
                        // one of several assertions is true, but not which one
                        $is_understood = false;
                    } else {
                        $new_assertions[$var_id][] = new Possibilities($param_offset ?? $var_id, $rule_part);
                    }
                }
            }

            $assertions = self::getLastingAssertions(
                $assertions,
                $storage,
                $existing_params,
                $is_understood ? $assigned_by_condition : null,
            );

            foreach ($new_assertions as $var_id => $var_assertions) {
                $assertions[$var_id] = [...$assertions[$var_id] ?? [], ...$var_assertions];
            }
        }

        return array_merge(...array_values($assertions));
    }

    /**
     * The assertions that still hold after code that assigns $assigned_var_ids, or that may do anything if it is null:
     * the caller sees the changes of the properties and of the parameters taken by reference
     *
     * @param array<string, list<Possibilities>> $assertions
     * @param array<string, int> $existing_params
     * @param array<string, true>|null $assigned_var_ids
     * @return array<string, list<Possibilities>>
     * @psalm-capabilities read-props
     */
    private static function getLastingAssertions(
        array $assertions,
        FunctionLikeStorage $storage,
        array $existing_params,
        ?array $assigned_var_ids,
    ): array {
        foreach ($assertions as $var_id => $_) {
            $param_offset = $existing_params[$var_id] ?? null;

            if (($param_offset === null || ($storage->params[$param_offset]->flags & FunctionLikeParameter::BY_REF) !== 0)
                && ($assigned_var_ids === null || FormulaGenerator::isChangedByAnyAssigned($var_id, $assigned_var_ids))
            ) {
                unset($assertions[$var_id]);
            }
        }

        return $assertions;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @psalm-capabilities read-props
     */
    private static function alwaysThrows(array $stmts): bool
    {
        return ScopeAnalyzer::getControlActions($stmts, null, [], false) === [ScopeAnalyzer::ACTION_END];
    }

    /**
     * Whether a call of the body uses `new static` whatever happens: before any statement that may leave the body or
     * skip it, not in a branch of an expression, and not in a generator, which doesn't run when called
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    private static function alwaysInstantiatesStatic(array $stmts): bool
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Nop) {
                continue;
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Expression) {
                $exprs = [$stmt->expr];
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Return_) {
                $exprs = $stmt->expr !== null ? [$stmt->expr] : [];
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Echo_) {
                $exprs = $stmt->exprs;
            } else {
                return false;
            }

            foreach ($exprs as $expr) {
                if (self::alwaysEvaluatesNewStatic($expr)) {
                    return !self::hasOutsideFunctions(
                        $stmts,
                        [PhpParser\Node\Expr\Yield_::class, PhpParser\Node\Expr\YieldFrom::class],
                    );
                }

                if (self::hasOutsideFunctions(
                    [$expr],
                    [PhpParser\Node\Expr\Throw_::class, PhpParser\Node\Expr\Exit_::class],
                )) {
                    return false;
                }
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Return_) {
                return false;
            }
        }

        return false;
    }

    private static function alwaysEvaluatesNewStatic(PhpParser\Node $node): bool
    {
        if ($node instanceof PhpParser\Node\Expr\New_
            && $node->class instanceof PhpParser\Node\Name
            && $node->class->toLowerString() === 'static'
        ) {
            return true;
        }

        if ($node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike) {
            return false;
        }

        // only the first operand of what may skip the others
        if ($node instanceof PhpParser\Node\Expr\Ternary || $node instanceof PhpParser\Node\Expr\Match_) {
            return self::alwaysEvaluatesNewStatic($node->cond);
        }

        if ($node instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $node instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
            || $node instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
        ) {
            return self::alwaysEvaluatesNewStatic($node->left);
        }

        if ($node instanceof PhpParser\Node\Expr\AssignOp\Coalesce) {
            return self::alwaysEvaluatesNewStatic($node->var);
        }

        // a nullsafe access skips the rest of its chain
        if (($node instanceof PhpParser\Node\Expr\MethodCall
                || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall
                || $node instanceof PhpParser\Node\Expr\PropertyFetch
                || $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $node instanceof PhpParser\Node\Expr\ArrayDimFetch)
            && ReturnAnalyzer::isNullsafeChain($node)
        ) {
            return self::alwaysEvaluatesNewStatic($node->var);
        }

        if ($node instanceof PhpParser\Node\Expr\StaticCall
            && $node->class instanceof PhpParser\Node\Expr
            && ReturnAnalyzer::isNullsafeChain($node)
        ) {
            return self::alwaysEvaluatesNewStatic($node->class);
        }

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $sub_node a sub node, a list of them or a scalar */
            $sub_node = $node->{$name};

            /** @var mixed $item */
            foreach (is_array($sub_node) ? $sub_node : [$sub_node] as $item) {
                if ($item instanceof PhpParser\Node && self::alwaysEvaluatesNewStatic($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the nodes hold one of the classes, not counting the functions and classes they declare
     *
     * @param array<PhpParser\Node> $nodes
     * @param list<class-string<PhpParser\Node>> $classes
     */
    private static function hasOutsideFunctions(array $nodes, array $classes): bool
    {
        foreach ($nodes as $node) {
            foreach ($classes as $class) {
                if ($node instanceof $class) {
                    return true;
                }
            }

            if ($node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike) {
                continue;
            }

            foreach ($node->getSubNodeNames() as $name) {
                /** @var mixed $sub_node a sub node, a list of them or a scalar */
                $sub_node = $node->{$name};
                $sub_nodes = [];

                /** @var mixed $item */
                foreach (is_array($sub_node) ? $sub_node : [$sub_node] as $item) {
                    if ($item instanceof PhpParser\Node) {
                        $sub_nodes[] = $item;
                    }
                }

                if (self::hasOutsideFunctions($sub_nodes, $classes)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function inferPropertyTypeFromConstructor(
        PhpParser\Node\Stmt\ClassMethod $stmt,
        MethodStorage $storage,
        ClassLikeStorage $classlike_storage,
    ): void {
        if (!$stmt->stmts) {
            return;
        }

        $assigned_properties = [];

        foreach ($stmt->stmts as $function_stmt) {
            if (!$function_stmt instanceof PhpParser\Node\Stmt\Expression
                || !$function_stmt->expr instanceof PhpParser\Node\Expr\Assign
                || !$function_stmt->expr->expr instanceof PhpParser\Node\Expr\Variable
                || !is_string($function_stmt->expr->expr->name)
            ) {
                return;
            }

            $property_name = StringStartScanner::getOwnPropertyName($function_stmt->expr->var);
            $param_index = $storage->getParamOffset($function_stmt->expr->expr->name);

            if ($property_name === null
                || $param_index === null
                || !isset($classlike_storage->properties[$property_name])
            ) {
                return;
            }

            $param_name = $function_stmt->expr->expr->name;
            $param = $storage->params[$param_index];

            if ($classlike_storage->properties[$property_name]->type
                || !$storage->param_lookup[$param_name]
                || !$param->type
            ) {
                continue;
            }

            $assigned_properties[$property_name] = ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0
                ? new Union([new TArray([Type::getInt(), $param->type])])
                : $param->type;
        }

        if ($assigned_properties === []) {
            return;
        }

        foreach ($assigned_properties as $property_name => $property_type) {
            $classlike_storage->properties[$property_name]->type = $property_type;
        }

        if (($storage->flags & FunctionLikeStorage::HAS_MUTATIONS_ANNOTATION) !== 0) {
            // an explicit annotation replaces what the constructor is assumed to do
            return;
        }

        $storage->capabilities = Capabilities::EXTERNAL_MUTATION_FREE & $storage->capabilities;

        $storage->setFlag(FunctionLikeStorage::MUTATION_FREE_ASSUMED, true);
    }

    private function getTranslatedFunctionParam(
        PhpParser\Node\Param $param,
        PhpParser\Node\FunctionLike $stmt,
        bool $fake_method,
        ?string $fq_classlike_name,
    ): FunctionLikeParameter {
        $param_type = null;

        $is_nullable = $param->default instanceof PhpParser\Node\Expr\ConstFetch &&
            $param->default->name->toLowerString() === 'null';

        $type_location = null;

        if ($param->type) {
            $type_location = new CodeLocation($this->file_scanner, $param->type);
            $param_type = $this->resolveTypeHint($param->type, $type_location, $stmt);

            if ($param_type->isMixed()) {
                $is_nullable = false;
            } elseif ($is_nullable) {
                $param_type = $param_type->getBuilder()->addType(new TNull)->freeze();
            } else {
                $is_nullable = $param_type->isNullable();
            }
        }

        if ($param->var instanceof PhpParser\Node\Expr\Error || !is_string($param->var->name)) {
            throw new UnexpectedValueException('Not expecting param name to be non-string');
        }

        $default_type = null;

        if ($param->default) {
            ExpressionResolver::registerConstantExpressionDependencies(
                $param->default,
                $this->aliases,
                $this->file_storage,
            );

            $default_type = SimpleTypeInferer::infer(
                $this->codebase,
                new NodeDataProvider(),
                $param->default,
                $this->aliases,
                null,
                null,
                $fq_classlike_name,
            );

            if (!$default_type) {
                $default_type = ExpressionResolver::getUnresolvedClassConstExpr(
                    $param->default,
                    $this->aliases,
                    $fq_classlike_name,
                );
            }
        }

        return new FunctionLikeParameter(
            $param->var->name,
            $param->byRef,
            $param_type,
            $param_type,
            new CodeLocation(
                $this->file_scanner,
                $fake_method ? $stmt : $param->var,
                null,
                false,
                !$fake_method
                    ? CodeLocation::FUNCTION_PARAM_VAR
                    : CodeLocation::FUNCTION_PHPDOC_METHOD,
            ),
            $type_location !== null && $fake_method
                ? new CodeLocation(
                    $this->file_scanner,
                    $stmt,
                    null,
                    false,
                    CodeLocation::FUNCTION_PHPDOC_METHOD,
                )
                : $type_location,
            $param->default !== null,
            $is_nullable,
            $param->variadic,
            $default_type,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getHookPropertyStorage(PhpParser\Node\PropertyHook $hook): ?PropertyStorage
    {
        /** @var mixed $property_name */
        $property_name = $hook->getAttribute('propertyName');

        return is_string($property_name)
            ? $this->classlike_storage->properties[$property_name] ?? null
            : null;
    }

    /**
     * A hook has no signature of its own: `get` returns a value of the type of the property, and `set` takes a
     * value of that type unless its parameter has a type.
     */
    private function addPropertyTypeToHook(PhpParser\Node\PropertyHook $hook, FunctionLikeStorage $storage): void
    {
        $property_storage = $this->getHookPropertyStorage($hook);

        if ($hook->name->toLowerString() === 'get') {
            $storage->return_type = $property_storage->type ?? Type::getMixed();
            $storage->return_type_location = $property_storage?->type_location;
            $storage->signature_return_type = $property_storage?->signature_type;
            $storage->signature_return_type_location = $property_storage?->signature_type_location;

            return;
        }

        $storage->return_type = Type::getVoid();

        // what the `get` hook ignores is only for who reads the property
        $value_type = $property_storage?->type?->setProperties([
            'ignore_nullable_issues' => false,
            'ignore_falsable_issues' => false,
        ]);

        $value_param = $storage->params[0] ?? null;

        if ($value_param !== null && $value_param->type === null && $value_type !== null) {
            $storage->setParams([$value_param->setType($value_type)]);
        }

        if (!$hook->params) {
            $storage->setParams([
                new FunctionLikeParameter(
                    'value',
                    false,
                    $value_type ?? Type::getMixed(),
                    $property_storage?->signature_type,
                    null,
                    null,
                    false,
                ),
            ]);
        }
    }

    /**
     * A read of the property gives what its `get` hook returns, so it ignores the same issues
     */
    private function addIgnoredReturnIssuesToProperty(
        PhpParser\Node\PropertyHook $hook,
        FunctionLikeStorage $storage,
    ): void {
        $property_storage = $this->getHookPropertyStorage($hook);

        if ($property_storage?->type === null || $storage->return_type === null) {
            return;
        }

        $property_type = $property_storage->type->setProperties([
            'ignore_nullable_issues' => $storage->return_type->ignore_nullable_issues,
            'ignore_falsable_issues' => $storage->return_type->ignore_falsable_issues,
        ]);

        // the same instance tells that no docblock declares the type of the property
        if ($property_storage->signature_type === $property_storage->type) {
            $property_storage->signature_type = $property_type;
        }

        $property_storage->type = $property_type;
    }

    /**
     * @return array{
     *     string,
     *     FunctionStorage|MethodStorage,
     *     ?lowercase-string,
     *     bool,
     *     ?FunctionDocblockComment,
     * }|false the name of the function-like in issues, its storage, its id if it is a function, whether the storage is
     *     that of a stub it declares again, and its docblock if it had to be parsed
     */
    private function createStorageForFunctionLike(PhpParser\Node\FunctionLike $stmt, bool $fake_method): array|false
    {
        if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
            if (!$fake_method) {
                return $this->createMethodStorage($stmt);
            }

            $storage = new MethodStorage();
            $this->storage = $storage;
            $storage->setFlag(FunctionLikeStorage::STUBBED, $this->codebase->register_stub_files
                && $this->codebase->scanner->isStubFile($this->file_path));
            $storage->defining_fqcln = '';
            $storage->setFlag(FunctionLikeStorage::IS_STATIC, $stmt->isStatic());
            $storage->setFlag(FunctionLikeStorage::FINAL, $this->classlike_storage && ($this->classlike_storage->flags & ClassLikeStorage::FINAL) !== 0);
            $storage->setFlag(FunctionLikeStorage::FINAL_FROM_DOCBLOCK, $this->classlike_storage && ($this->classlike_storage->flags & ClassLikeStorage::FINAL_FROM_DOCBLOCK) !== 0);
            $storage->visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;

            return ['@method ' . $stmt->name->name, $storage, null, false, null];
        }

        if ($stmt instanceof PhpParser\Node\Stmt\Function_) {
            return $this->createFunctionStorage($stmt);
        }

        // the body of a hook is analysed as a closure bound to the object, see ClassAnalyzer::analyzePropertyHooks()
        $function_id = strtolower($this->file_path)
            . ':' . $stmt->getStartLine()
            . ':' . (int)$stmt->getAttribute('startFilePos') . ':-:closure';

        $storage = $this->storage = $this->file_storage->functions[$function_id] = new FunctionStorage();

        if ($stmt instanceof PhpParser\Node\Expr\Closure || $stmt instanceof PhpParser\Node\Expr\ArrowFunction) {
            $storage->setFlag(FunctionLikeStorage::IS_STATIC, $stmt->static);
            $storage->defining_fqcln = $this->classlike_storage?->name;
            self::addCapturedVars($stmt, $storage);
        } elseif (!$stmt instanceof PhpParser\Node\PropertyHook) {
            throw new UnexpectedValueException('Unrecognized functionlike of type ' . $stmt::class);
        }

        return [$function_id, $storage, null, false, null];
    }

    private static function addCapturedVars(
        PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction $stmt,
        FunctionStorage $storage,
    ): void {
        if (!$stmt->static) {
            $storage->captured_vars['this'] = true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Closure) {
            foreach ($stmt->uses as $closure_use) {
                if (is_string($closure_use->var->name)) {
                    $storage->captured_vars[$closure_use->var->name] = true;

                    if ($closure_use->byRef) {
                        $storage->byref_uses[$closure_use->var->name] = true;
                    }
                }
            }
        } else {
            $param_names = [];

            foreach ($stmt->params as $param) {
                if ($param->var instanceof PhpParser\Node\Expr\Variable && is_string($param->var->name)) {
                    $param_names[$param->var->name] = true;
                }
            }

            foreach ((new PhpParser\NodeFinder())->findInstanceOf(
                $stmt->expr,
                PhpParser\Node\Expr\Variable::class,
            ) as $variable) {
                if (is_string($variable->name)
                    && $variable->name !== 'this'
                    && !isset($param_names[$variable->name])
                ) {
                    $storage->captured_vars[$variable->name] = true;
                }
            }
        }
    }

    /**
     * @return array{string, FunctionStorage, lowercase-string, false, null}|false false if the function is declared
     *     already
     */
    private function createFunctionStorage(PhpParser\Node\Stmt\Function_ $stmt): array|false
    {
        $cased_function_id = ($this->aliases->namespace ? $this->aliases->namespace . '\\' : '') . $stmt->name->name;
        $function_id = strtolower($cased_function_id);
        $declared_storage = $this->file_storage->functions[$function_id] ?? null;

        if ($this->codebase->register_stub_files
            || $this->codebase->register_autoload_files
            || $this->codebase->all_functions_global
        ) {
            if ($declared_storage
                && ($this->codebase->register_stub_files
                    || !$this->codebase->functions->hasStubbedFunction($function_id))
            ) {
                $doc_comment = $stmt->getDocComment();
                $since_php_version_id = $doc_comment
                    && $this->codebase->register_stub_files
                    && $this->codebase->scanner->isStubFile($this->file_path)
                    ? DocComment::parsePreservingLength($doc_comment, true)
                        ->parseSincePhpVersionId($this->file_path)
                    : null;

                if ($since_php_version_id === null
                    || $since_php_version_id > $this->codebase->analysis_php_version_id
                ) {
                    // see the polyfill rule of Functions::addGlobalFunctionOfCode()
                    if ($this->codebase->register_stub_files
                        || !InternalCallMapHandler::isNativeFunction($function_id)
                    ) {
                        $this->codebase->functions->addGlobalFunction($function_id, $declared_storage);
                    }

                    $this->storage = $declared_storage;

                    return false;
                }
            }
        } elseif ($declared_storage) {
            // the same declaration may be scanned twice
            if ($declared_storage->location?->getLineNumber() !== $stmt->getLine()) {
                IssueBuffer::maybeAdd(
                    new DuplicateFunction(
                        'Method ' . $function_id . ' has already been defined'
                        . ($declared_storage->location ? ' in ' . $declared_storage->location->file_path : ''),
                        new CodeLocation($this->file_scanner, $stmt, null, true),
                    ),
                );

                $this->file_storage->setFlag(FileStorage::HAS_VISITOR_ISSUES, true);
                $declared_storage->setFlag(FunctionLikeStorage::HAS_VISITOR_ISSUES, true);
            }

            $this->storage = $declared_storage;

            return false;
        } elseif (isset($this->config->getPredefinedFunctions()[$function_id])
            // a core function the analysed PHP version predates can be polyfilled
            && InternalCallMapHandler::getIntroducingPhpVersionId($function_id) === null
        ) {
            /** @psalm-suppress ArgumentTypeCoercion */
            $reflection_function = new ReflectionFunction($function_id);

            if ($reflection_function->getFileName() !== $this->file_path) {
                $this->file_storage->scan_issues[] = new DuplicateFunction(
                    'Method ' . $function_id . ' has already been defined as a core function',
                    new CodeLocation($this->file_scanner, $stmt, null, true),
                );
            }
        }

        $storage = new FunctionStorage();
        $this->storage = $storage;

        return [$cased_function_id, $storage, $function_id, false, null];
    }

    /**
     * @return array{string, MethodStorage, null, bool, ?FunctionDocblockComment}|false false if the class declares the
     *     method already, or if the method of a stub is not for the analysed PHP version
     */
    private function createMethodStorage(PhpParser\Node\Stmt\ClassMethod $stmt): array|false
    {
        $classlike_storage = $this->classlike_storage;

        if (!$classlike_storage) {
            throw new LogicException('$this->classlike_storage should not be null');
        }

        $fq_classlike_name = $classlike_storage->name;
        $method_name_lc = $stmt->name->toLowerString();
        $method_id = new MethodIdentifier($fq_classlike_name, $method_name_lc);
        $cased_function_id = $fq_classlike_name . '::' . $stmt->name->name;
        $docblock_info = null;
        $declared_storage = $classlike_storage->methods[$method_name_lc] ?? null;

        if ($declared_storage) {
            if (!$this->codebase->register_stub_files) {
                IssueBuffer::maybeAdd(
                    new DuplicateMethod(
                        'Method ' . (string) $method_id . ' has already been defined'
                        . ($declared_storage->location
                            ? ' in ' . $declared_storage->location->file_path
                            : ''),
                        new CodeLocation($this->file_scanner, $stmt, null, true),
                    ),
                );

                $this->file_storage->setFlag(FileStorage::HAS_VISITOR_ISSUES, true);

                $declared_storage->setFlag(FunctionLikeStorage::HAS_VISITOR_ISSUES, true);

                return false;
            }

            // skip methods based on @since docblock tag: version-specific stubs declare the
            // same method more than once with per-version signatures, and only the one whose
            // @since matches the analysed version must be registered (registering the others
            // would collide).
            $doc_comment = $stmt->getDocComment();

            if ($doc_comment) {
                try {
                    $code_location = new CodeLocation($this->file_scanner, $stmt, null, true);
                    $docblock_info = FunctionLikeDocblockParser::parse(
                        $this->codebase,
                        $doc_comment,
                        $code_location,
                        $cased_function_id,
                    );
                } catch (DocblockParseException) {
                    // start() reports it
                }

                if ($docblock_info?->since_php_version_id !== null
                    && !$this->aliases->namespace
                    && $docblock_info->since_php_version_id > $this->codebase->analysis_php_version_id
                ) {
                    return false;
                }
            }

            $storage = $declared_storage;
            $this->storage = $declared_storage;
            MethodSignatureInheritor::resetMethod($storage);

            // the `$this` return and the overloads refine the return type, so a docblock declaring the result
            // replaces them
            if ($docblock_info !== null
                && ($docblock_info->return_type !== null || $docblock_info->overloads !== [])
            ) {
                $storage->setFlag(FunctionLikeStorage::RETURNS_THIS, false);
                $storage->setDetail('overloads', []);
            }
        } else {
            $storage = new MethodStorage();
            $this->storage = $storage;
        }

        // a real file can be scanned during stub registration (a stub extending one of its classes)
        $storage->setFlag(FunctionLikeStorage::STUBBED, $this->codebase->register_stub_files
            && $this->codebase->scanner->isStubFile($this->file_path));
        $storage->defining_fqcln = $fq_classlike_name;

        // the constructor of a class of the global namespace may be the method of its name
        if ($this->codebase->analysis_php_version_id <= 7_04_00
            && $method_name_lc === strtolower($fq_classlike_name)
            && !isset($classlike_storage->methods['__construct'])
        ) {
            $this->codebase->methods->setDeclaringMethodId(
                $fq_classlike_name,
                '__construct',
                $fq_classlike_name,
                $method_name_lc,
            );

            $this->codebase->methods->setAppearingMethodId(
                $fq_classlike_name,
                '__construct',
                $fq_classlike_name,
                $method_name_lc,
            );
        }

        $storage->setFlag(FunctionLikeStorage::IS_STATIC, $stmt->isStatic());
        $storage->setFlag(FunctionLikeStorage::ABSTRACT, $stmt->isAbstract());
        $storage->setFlag(FunctionLikeStorage::HAS_EMPTY_BODY, $stmt->stmts !== null && array_all(
            $stmt->stmts,
            static fn(PhpParser\Node\Stmt $s): bool => $s instanceof PhpParser\Node\Stmt\Nop,
        ));
        $storage->setFlag(FunctionLikeStorage::INSTANTIATES_STATIC, $stmt->isStatic()
            && $stmt->stmts !== null
            && self::alwaysInstantiatesStatic($stmt->stmts));
        $storage->setMethodDetail('only_this_properties_used', $stmt->stmts !== null
            && ($storage->flags & FunctionLikeStorage::STUBBED) === 0
            && NativeClassTaintAnalyzer::isObjectFlowMethod($method_name_lc)
            ? $this->getOnlyThisPropertiesUsed($stmt->stmts)
            : null);

        $is_private_final = $stmt->isPrivate() && $stmt->isFinal() && $method_name_lc !== '__construct';

        if ($is_private_final) {
            $this->file_storage->scan_issues[] = new PrivateFinalMethod(
                'Private methods cannot be final',
                new CodeLocation($this->file_scanner, $stmt, null, true),
                (string) $method_id,
            );
        }

        // PHP 8 ignores `final` on a private method
        $storage->setFlag(FunctionLikeStorage::FINAL, ($classlike_storage->flags & ClassLikeStorage::FINAL) !== 0
            || ($stmt->isFinal() && (!$is_private_final || $this->codebase->analysis_php_version_id < 8_00_00)));
        // a method declared final is final natively, even in a class that is final only in its docblock
        $storage->setFlag(FunctionLikeStorage::FINAL_FROM_DOCBLOCK, ($classlike_storage->flags & ClassLikeStorage::FINAL_FROM_DOCBLOCK) !== 0
            && (!$stmt->isFinal() || $is_private_final));
        $storage->visibility = PropertyVisibilityResolver::getVisibility($stmt->flags);

        return [$cased_function_id, $storage, null, $declared_storage !== null, $docblock_info];
    }

    /**
     * Sets the parameters of $storage from those of $stmt
     *
     * @return array<string, int> the offsets of the parameters by variable id
     */
    private function addParams(
        PhpParser\Node\FunctionLike $stmt,
        FunctionLikeStorage $storage,
        string $cased_function_id,
        bool $fake_method,
        ?string $fq_classlike_name,
        bool $is_functionlike_override,
    ): array {
        $required_param_count = 0;
        $i = 0;
        $has_optional_param = false;

        $existing_params = [];

        // A stub redeclaring a method an earlier stub declared reuses its storage, and its parameters are built
        // again from this declaration. The taint annotations of the earlier declaration still hold for the
        // parameters this one redeclares, as its function-level ones do (the docblock scanner merges those).
        $overridden_params = [];
        if ($is_functionlike_override) {
            foreach ($storage->params as $overridden_param) {
                $overridden_params[$overridden_param->name] = $overridden_param;
            }

            $storage->setParams([]);
        }

        foreach ($stmt->getParams() as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Error) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    'Param' . ($i + 1) . ' of ' . $cased_function_id . ' has invalid syntax',
                    new CodeLocation($this->file_scanner, $param, null, true),
                );

                ++$i;

                continue;
            }

            $param_storage = $this->getTranslatedFunctionParam($param, $stmt, $fake_method, $fq_classlike_name);

            $param_storage->setFlag(FunctionLikeParameter::MAY_KEEP_REFERENCE, KeptReferenceVisitor::mayKeepReference($stmt, $param));

            // the docblock of a promoted parameter is its property's, see addPromotedProperties()
            if (!$param->isPromoted()) {
                $param_storage->setDetail('taint_source_types', $this->getTaintSources($param, $storage) ?? 0);
                $param_storage->setFlag(FunctionLikeParameter::DEPRECATED, self::isDeprecated($param));
            }

            if (isset($overridden_params[$param_storage->name])) {
                $overridden_param = $overridden_params[$param_storage->name];
                $param_storage->setDetail('sinks', $overridden_param->details?->sinks ?? 0);
                $param_storage->setDetail('value_sinks', $overridden_param->details?->value_sinks ?? 0);
                $param_storage->setDetail('key_sinks', $overridden_param->details?->key_sinks ?? []);
                $param_storage->setFlag(FunctionLikeParameter::DECLARES_SINKS, ($overridden_param->flags & FunctionLikeParameter::DECLARES_SINKS) !== 0);
                $param_storage->setFlag(FunctionLikeParameter::ASSERT_UNTAINTED, ($overridden_param->flags & FunctionLikeParameter::ASSERT_UNTAINTED) !== 0);
                $param_storage->setFlag(FunctionLikeParameter::DEPRECATED, ($param_storage->flags & FunctionLikeParameter::DEPRECATED) !== 0 || ($overridden_param->flags & FunctionLikeParameter::DEPRECATED) !== 0);
            }

            $param_storage->setDetail('attributes', $this->getAttributes($param->attrGroups));

            if ($param_storage->name === 'haystack'
                && in_array($this->file_path, $this->codebase->config->internal_stubs, true)
            ) {
                $param_storage->setFlag(FunctionLikeParameter::EXPECT_VARIABLE, true);
            }

            if (isset($existing_params['$' . $param_storage->name])) {
                $storage->ownDetails()->docblock_issues[] = new DuplicateParam(
                    'Duplicate param $' . $param_storage->name . ' in docblock for ' . $cased_function_id,
                    new CodeLocation($this->file_scanner, $param, null, true),
                );

                ++$i;

                continue;
            }

            $existing_params['$' . $param_storage->name] = $i;
            $storage->addParam($param_storage, (bool)$param->type);

            if (($param_storage->flags & FunctionLikeParameter::IS_OPTIONAL) === 0 && ($param_storage->flags & FunctionLikeParameter::IS_VARIADIC) === 0) {
                $required_param_count = $i + 1;

                if ($has_optional_param) {
                    foreach ($storage->params as $param) {
                        $param->setFlag(FunctionLikeParameter::IS_OPTIONAL, false);
                    }
                }
            } else {
                $has_optional_param = true;
            }

            ++$i;
        }

        $storage->required_param_count = $required_param_count;

        return $existing_params;
    }

    /**
     * Marks the function-like scanned by start() as a builtin if it is declared by one of Psalm's stubs. A stub of a
     * builtin replaces its call map entry, but not the taint sinks of its parameters (see
     * dictionaries/InternalTaintSinkMap.php): adds them to it.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals
     */
    public function addInternalTaintSinks(): void
    {
        if ($this->storage === null
            || $this->storage->cased_name === null
            || !in_array($this->file_path, $this->codebase->config->internal_stubs, true)
        ) {
            return;
        }

        $this->storage->setFlag(FunctionLikeStorage::BUILTIN, true);

        $function_id = $this->classlike_storage !== null
            ? $this->classlike_storage->name . '::' . $this->storage->cased_name
            : $this->storage->cased_name;

        foreach ($this->storage->params as $offset => $param) {
            $param->setDetail('sinks', ($param->details?->sinks ?? 0) | InternalCallMapHandler::getParamTaintSinks($function_id, $offset));
        }
    }

    /**
     * The names of the properties of `$this` the body of a method uses, or null if it may use the object otherwise,
     * and so what a parent class keeps in it: `$this` itself, a property of a name not known statically, included code,
     * or a call that can give `$this` to a method of a parent class, as static calls and those of callables do
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @return ?list<string>
     */
    private function getOnlyThisPropertiesUsed(array $stmts): ?array
    {
        $property_names = [];
        $property_objects = [];

        $other_use = (new PhpParser\NodeFinder())->findFirst(
            $stmts,
            function (PhpParser\Node $node) use (&$property_names, &$property_objects): bool {
                if ($node instanceof PhpParser\Node\Expr\PropertyFetch
                    && ($property_name = StringStartScanner::getOwnPropertyName($node)) !== null
                ) {
                    $property_names[] = $property_name;
                    $property_objects[spl_object_id($node->var)] = true;

                    return false;
                }

                if ($node instanceof PhpParser\Node\Expr\FuncCall) {
                    return !$node->name instanceof PhpParser\Node\Name
                        || $this->mayCallACallable($node->name);
                }

                return $node instanceof PhpParser\Node\Expr\StaticCall
                    || $node instanceof PhpParser\Node\Expr\Include_
                    || $node instanceof PhpParser\Node\Expr\Eval_
                    || ($node instanceof PhpParser\Node\Expr\Variable
                        && $node->name === 'this'
                        && !isset($property_objects[spl_object_id($node)]));
            },
        );

        return $other_use === null ? $property_names : null;
    }

    /**
     * Whether the name may be that of a builtin function that takes a callable, which it calls with the `$this` of its
     * caller
     */
    private function mayCallACallable(PhpParser\Node\Name $name): bool
    {
        return array_any(
            ExpressionScanner::getFunctionIds($name, $this->aliases),
            static fn(string $function_id): bool => array_any(
                InternalCallMapHandler::getCallablesFromCallMap($function_id) ?? [],
                static fn(TCallable $callable): bool => array_any(
                    $callable->params ?? [],
                    static fn(FunctionLikeParameter $param): bool
                        => str_contains($param->type?->getId() ?? '', 'callable'),
                ),
            ),
        );
    }
}
