<?php declare(strict_types=1);

namespace Psalm\Internal\Stubs\Generator;

use Psalm\Codebase;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TParamDefault;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Atomic\Scalar;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use PhpParser;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Node\Expr\VirtualArray;
use Psalm\Node\VirtualArrayItem;
use Psalm\Node\Expr\VirtualClassConstFetch;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualNew;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\Scalar\VirtualFloat;
use Psalm\Node\Scalar\VirtualInt;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Node\Stmt\VirtualFunction;
use Psalm\Node\Stmt\VirtualNamespace;
use Psalm\Node\VirtualConst;
use Psalm\Node\Stmt\VirtualConst as StmtVirtualConst_;
use Psalm\Node\VirtualIdentifier;
use Psalm\Node\VirtualName;
use Psalm\Node\VirtualNullableType;
use Psalm\Node\VirtualParam;
use Psalm\Node\VirtualUnionType;
use Psalm\Type;
use Psalm\Type\Union;

use UnexpectedValueException;
use function array_diff_key;
use function array_values;
use function count;
use function dirname;
use function explode;
use function is_int;
use function reset;
use function rtrim;
use function strpos;
use function strtolower;

/**
 * @internal
 */
final class StubsGenerator
{
    public static function getAll(
        Codebase $codebase,
        ClassLikeStorageProvider $class_provider,
        FileStorageProvider $file_provider
    ): string {
        $namespaced_nodes = [];

        $psalm_base = dirname(__DIR__, 5);

        foreach ($class_provider->getAll() as $storage) {
            if (str_starts_with($storage->name, 'Psalm\\')) {
                continue;
            }

            if ($storage->location
                && str_starts_with($storage->location->file_path, $psalm_base)
            ) {
                continue;
            }

            // built-in classes, and classes of stub files
            if ($storage->stubbed || !$storage->user_defined) {
                continue;
            }

            $name_parts = explode('\\', $storage->name);

            $classlike_name = array_pop($name_parts);
            $namespace_name = implode('\\', $name_parts);

            if (!isset($namespaced_nodes[$namespace_name])) {
                $namespaced_nodes[$namespace_name] = [];
            }

            $namespaced_nodes[$namespace_name][$classlike_name] = ClassLikeStubGenerator::getClassLikeNode(
                $codebase,
                $storage,
                $classlike_name
            );
        }

        $all_function_names = [];

        foreach ($codebase->functions->getAllStubbedFunctions() as $function_storage) {
            if ($function_storage->location
                && str_starts_with($function_storage->location->file_path, $psalm_base)
            ) {
                continue;
            }

            if (!$function_storage->cased_name) {
                throw new UnexpectedValueException('very bad');
            }

            $fq_name = $function_storage->cased_name;

            $all_function_names[$fq_name] = true;

            $name_parts = explode('\\', $fq_name);
            $function_name = array_pop($name_parts);

            $namespace_name = implode('\\', $name_parts);

            $namespaced_nodes[$namespace_name][$fq_name] = self::getFunctionNode(
                $codebase,
                $function_storage,
                $function_name,
                $namespace_name
            );
        }

        // the constants of Psalm's own stubs and dependencies, which are global like those of the project's stubs
        $psalm_constants = [];

        foreach ($file_provider->getAll() as $file_storage) {
            if (str_starts_with($file_storage->file_path, $psalm_base)) {
                $psalm_constants += $file_storage->constants;
            }
        }

        $const_names = array_diff_key($codebase->getAllStubbedConstants(), $psalm_constants);

        foreach ($codebase->getAllDefinitionsResolvedLater() as $fq_name => $definitions) {
            foreach ($definitions as [$file_path]) {
                if (!str_starts_with($file_path, $psalm_base)) {
                    $const_names[$fq_name] = true;
                }
            }
        }

        foreach ($file_provider->getAll() as $file_storage) {
            if (str_starts_with($file_storage->file_path, $psalm_base)) {
                continue;
            }

            foreach ($file_storage->functions as $function_storage) {
                if (!$function_storage->cased_name) {
                    continue;
                }

                $fq_name = $function_storage->cased_name;

                if (isset($all_function_names[$fq_name])) {
                    continue;
                }

                $all_function_names[$fq_name] = true;

                $name_parts = explode('\\', $fq_name);
                $function_name = array_pop($name_parts);

                $namespace_name = implode('\\', $name_parts);

                $namespaced_nodes[$namespace_name][$fq_name] = self::getFunctionNode(
                    $codebase,
                    $function_storage,
                    $function_name,
                    $namespace_name
                );
            }

            $const_names += $file_storage->constants;
        }

        foreach ($const_names as $fq_name => $_) {
            try {
                $type = ConstantTypeResolver::resolveGlobalConstant($codebase, [$fq_name]);
            } catch (CircularReferenceException) {
                continue;
            }

            if ($type === null || $type->isMixed()) {
                continue;
            }

            $name_parts = explode('\\', $fq_name);
            $constant_name = array_pop($name_parts);

            $namespace_name = implode('\\', $name_parts);

            $namespaced_nodes[$namespace_name][$fq_name] = new StmtVirtualConst_(
                [
                    new VirtualConst(
                        $constant_name,
                        self::getExpressionFromType($type, true)
                    )
                ]
            );
        }

        ksort($namespaced_nodes);

        $namespace_stmts = [];

        foreach ($namespaced_nodes as $namespace_name => $stmts) {
            ksort($stmts);

            $namespace_stmts[] = new VirtualNamespace(
                $namespace_name ? new VirtualName($namespace_name) : null,
                array_values($stmts),
                ['kind' => PhpParser\Node\Stmt\Namespace_::KIND_BRACED]
            );
        }

        $prettyPrinter = new PhpParser\PrettyPrinter\Standard;
        return $prettyPrinter->prettyPrintFile($namespace_stmts);
    }

    private static function getFunctionNode(
        Codebase $codebase,
        FunctionLikeStorage $function_storage,
        string $function_name,
        string $namespace_name
    ) : PhpParser\Node\Stmt\Function_ {
        return new VirtualFunction(
            $function_name,
            [
                'params' => self::getFunctionParamNodes($codebase, $function_storage),
                'returnType' => $function_storage->signature_return_type
                    ? self::getParserTypeFromPsalmType($function_storage->signature_return_type)
                    : null,
                'stmts' => [],
            ],
            ['comments' => self::getDocblockComments($codebase, $function_storage, $namespace_name)]
        );
    }

    /**
     * The docblock of a function or method stub: its templates, and the types its signature doesn't express
     *
     * @return list<PhpParser\Comment\Doc>
     */
    public static function getDocblockComments(
        Codebase $codebase,
        FunctionLikeStorage $function_storage,
        string $namespace_name,
    ): array {
        $docblock = new ParsedDocblock('', []);

        foreach ($function_storage->template_types ?: [] as $template_name => $map) {
            $type = array_values($map)[0];

            $docblock->tags['template'][] = $template_name . ' as ' . $type->toNamespacedString(
                $namespace_name,
                [],
                null,
                false
            );
        }

        foreach ($function_storage->params as $param) {
            if ($param->type && $param->type !== $param->signature_type) {
                $docblock->tags['param'][] = self::getParamDocblockType($codebase, $param->type)->toNamespacedString(
                    $namespace_name,
                    [],
                    null,
                    false
                ) . ' $' . $param->name;
            }
        }

        if ($function_storage->return_type
            && $function_storage->signature_return_type !== $function_storage->return_type
        ) {
            $docblock->tags['return'][] = $function_storage->return_type->toNamespacedString(
                $namespace_name,
                [],
                null,
                false
            );
        }

        foreach ($function_storage->getThrowGroups() as $throw_group) {
            $docblock->tags['throws'][] = implode('&', array_map(
                static fn(string $exception_name): string => Type::getStringFromFQCLN(
                    $exception_name,
                    $namespace_name,
                    [],
                    null,
                    false
                ),
                $throw_group,
            ));
        }

        return $docblock->tags ? [new PhpParser\Comment\Doc(rtrim($docblock->render('        ')))] : [];
    }

    /**
     * The type of a parameter, with the value of a default that addParamDefaultToDocblockType added to it
     */
    public static function getParamDocblockType(Codebase $codebase, Union $type): Union
    {
        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TParamDefault) {
                foreach (TypeExpander::expandAtomic($codebase, $atomic_type, null, null, null) as $default_type) {
                    $atomic_types[] = $default_type;
                }
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        return TypeCombiner::combine($atomic_types, $codebase);
    }

    /**
     * @return list<PhpParser\Node\Param>
     */
    public static function getFunctionParamNodes(Codebase $codebase, FunctionLikeStorage $method_storage): array
    {
        $param_nodes = [];

        foreach ($method_storage->params as $param) {
            $default_type = $param->getDefaultType($codebase);

            $param_nodes[] = new VirtualParam(
                new VirtualVariable($param->name),
                // a default whose value can't be written is left out, as one that isn't a constant
                $default_type
                    ? self::findExpressionFromType($default_type, true, true)
                    : null,
                $param->signature_type
                    ? self::getParserTypeFromPsalmType($param->signature_type)
                    : null,
                $param->by_ref,
                $param->is_variadic
            );
        }

        return $param_nodes;
    }

    /**
     * @return PhpParser\Node\Identifier|PhpParser\Node\Name|PhpParser\Node\NullableType|PhpParser\Node\UnionType|PhpParser\Node\IntersectionType|null
     */
    public static function getParserTypeFromPsalmType(Union $type): ?PhpParser\NodeAbstract
    {
        if ($type->isSingleAtomic()) {
            $atomic_type = $type->getSingleAtomic();

            // types PHP only allows on their own
            if ($atomic_type instanceof TNull
                || $atomic_type instanceof TVoid
                || $atomic_type instanceof TNever
                || $atomic_type::class === TMixed::class
            ) {
                return new VirtualIdentifier(match (true) {
                    $atomic_type instanceof TNull => 'null',
                    $atomic_type instanceof TVoid => 'void',
                    $atomic_type instanceof TNever => 'never',
                    default => 'mixed',
                });
            }
        }

        $nullable = $type->isNullable();

        /** @var array<string, PhpParser\Node\Identifier|PhpParser\Node\Name|PhpParser\Node\IntersectionType> $nodes */
        $nodes = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNull) {
                continue;
            }

            if ($atomic_type instanceof TTrue || $atomic_type instanceof TFalse) {
                $nodes[$atomic_type->getKey()] = new VirtualIdentifier($atomic_type instanceof TTrue ? 'true' : 'false');

                continue;
            }

            if ($atomic_type instanceof TScalar) {
                foreach (['string', 'int', 'float', 'bool'] as $scalar_name) {
                    $nodes[$scalar_name] = new VirtualIdentifier($scalar_name);
                }

                continue;
            }

            if ($atomic_type instanceof Scalar
                || $atomic_type instanceof TObject
                || $atomic_type instanceof TArray
                || $atomic_type instanceof TIterable
                || $atomic_type instanceof TCallable
            ) {
                $identifier_string = $atomic_type->toPhpString(null, [], null, 8_00_00);

                if ($identifier_string !== null) {
                    // array-key is int|string
                    foreach (explode('|', $identifier_string) as $identifier_name) {
                        $nodes[$identifier_name] = new VirtualIdentifier($identifier_name);
                    }

                    continue;
                }
            } elseif ($atomic_type instanceof TNamedObject) {
                $node = self::getParserTypeFromNamedObject($atomic_type);

                if ($node !== null) {
                    $nodes[$atomic_type->getKey()] = $node;

                    continue;
                }
            }

            // no PHP type stands for this atomic, and leaving it out would narrow the type
            return null;
        }

        if (!$nodes) {
            return null;
        }

        if (count($nodes) === 1) {
            $node = reset($nodes);

            if (!$nullable) {
                return $node;
            }

            if (!$node instanceof PhpParser\Node\IntersectionType) {
                return new VirtualNullableType($node);
            }
        }

        if ($nullable) {
            $nodes['null'] = new VirtualIdentifier('null');
        }

        return new VirtualUnionType(array_values($nodes));
    }

    private static function getParserTypeFromNamedObject(
        TNamedObject $atomic_type,
    ): PhpParser\Node\Name|PhpParser\Node\IntersectionType|null {
        if ($atomic_type->is_static) {
            return new VirtualName('static');
        }

        $name_lc = strtolower($atomic_type->value);

        if ($name_lc === 'static' || $name_lc === 'self' || $name_lc === 'parent') {
            return new VirtualName($name_lc);
        }

        $name = new VirtualFullyQualified($atomic_type->value);

        if (!$atomic_type->extra_types) {
            return $name;
        }

        $intersected = [$name];

        foreach ($atomic_type->extra_types as $extra_type) {
            if (!$extra_type instanceof TNamedObject || $extra_type->extra_types) {
                return null;
            }

            $intersected[] = new VirtualFullyQualified($extra_type->value);
        }

        return new PhpParser\Node\IntersectionType($intersected);
    }

    public const UNKNOWN_VALUE = 'Psalm could not infer this type';

    /**
     * @param bool $allow_new whether PHP allows a `new` expression there: in parameter defaults and global constants
     */
    public static function getExpressionFromType(Union $type, bool $allow_new = false) : PhpParser\Node\Expr
    {
        return self::findExpressionFromType($type, false, $allow_new) ?? new VirtualString(self::UNKNOWN_VALUE);
    }

    /**
     * @param bool $strict whether an array with an item that can't be written can't be written either, rather than
     *        be written with a placeholder for the item
     * @param bool $allow_new whether PHP allows a `new` expression there
     */
    private static function findExpressionFromType(Union $type, bool $strict, bool $allow_new) : ?PhpParser\Node\Expr
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralClassString) {
                return new VirtualClassConstFetch(new VirtualName('\\' . $atomic_type->value), new VirtualIdentifier('class'));
            }

            if ($atomic_type instanceof TLiteralString) {
                return new VirtualString($atomic_type->value);
            }

            if ($atomic_type instanceof TLiteralInt) {
                return new VirtualInt($atomic_type->value);
            }

            if ($atomic_type instanceof TLiteralFloat) {
                return new VirtualFloat($atomic_type->value);
            }

            if ($atomic_type instanceof TFalse) {
                return new VirtualConstFetch(new VirtualName('false'));
            }

            if ($atomic_type instanceof TTrue) {
                return new VirtualConstFetch(new VirtualName('true'));
            }

            if ($atomic_type instanceof TNull) {
                return new VirtualConstFetch(new VirtualName('null'));
            }

            if ($atomic_type instanceof TArray) {
                return new VirtualArray([]);
            }

            if ($atomic_type instanceof TKeyedArray) {
                $new_items = [];

                foreach ($atomic_type->properties as $property_name => $property_type) {
                    if ($atomic_type->is_list) {
                        $key_type = null;
                    } elseif (is_int($property_name)) {
                        $key_type = new VirtualInt($property_name);
                    } else {
                        $key_type = new VirtualString($property_name);
                    }

                    $item = $strict
                        ? self::findExpressionFromType($property_type, true, $allow_new)
                        : self::getExpressionFromType($property_type, $allow_new);

                    if ($item === null) {
                        return null;
                    }

                    $new_items[] = new VirtualArrayItem($item, $key_type);
                }

                return new VirtualArray($new_items);
            }

            if ($atomic_type instanceof TEnumCase) {
                return new VirtualClassConstFetch(new VirtualName('\\' . $atomic_type->value), new VirtualIdentifier($atomic_type->case_name));
            }

            // a `new` default: its arguments are not kept
            if ($allow_new && $atomic_type instanceof TNamedObject) {
                return new VirtualNew(new VirtualFullyQualified($atomic_type->value));
            }
        }

        return null;
    }
}
