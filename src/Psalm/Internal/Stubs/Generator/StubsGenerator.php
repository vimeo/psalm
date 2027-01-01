<?php declare(strict_types=1);

namespace Psalm\Internal\Stubs\Generator;

use Psalm\Codebase;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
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
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Atomic\Scalar;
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
use function in_array;
use function is_int;
use function reset;
use function rtrim;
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
            if (($storage->flags & ClassLikeStorage::STUBBED) !== 0 || ($storage->flags & ClassLikeStorage::USER_DEFINED) === 0) {
                continue;
            }

            if (($storage->flags & ClassLikeStorage::ANONYMOUS) !== 0) {
                continue;
            }

            [$namespace_name, $classlike_name] = self::splitName($storage->name);

            $namespaced_nodes[$namespace_name][$classlike_name] = ClassLikeStubGenerator::getClassLikeNode(
                $codebase,
                $storage,
                $classlike_name
            );
        }

        $functions = [];

        foreach ($codebase->functions->getAllStubbedFunctions() as $function_storage) {
            if ($function_storage->location
                && str_starts_with($function_storage->location->file_path, $psalm_base)
            ) {
                continue;
            }

            if (!$function_storage->cased_name) {
                throw new UnexpectedValueException('very bad');
            }

            $functions[$function_storage->cased_name] = $function_storage;
        }

        // the constants of Psalm's own stubs and dependencies, which are global like those of the project's stubs
        $psalm_constants = [];

        foreach ($file_provider->getAll() as $file_storage) {
            if (str_starts_with($file_storage->file_path, $psalm_base)) {
                $psalm_constants += $file_storage->details?->constants ?? [];
            }
        }

        $constants = array_diff_key($codebase->getAllStubbedConstants(), $psalm_constants);

        foreach ($file_provider->getAll() as $file_storage) {
            if (str_starts_with($file_storage->file_path, $psalm_base)) {
                continue;
            }

            foreach ($file_storage->functions as $function_storage) {
                if ($function_storage->cased_name !== null) {
                    $functions[$function_storage->cased_name] ??= $function_storage;
                }
            }

            foreach ($file_storage->details?->constants ?? [] as $fq_name => $type) {
                if (!$type->isMixed()) {
                    $constants[$fq_name] = $type;
                }
            }
        }

        // a function, a constant and a class can have the same name: the suffixes keep their keys apart
        foreach ($functions as $fq_name => $function_storage) {
            [$namespace_name, $function_name] = self::splitName($fq_name);

            $namespaced_nodes[$namespace_name][$fq_name . ' function'] = self::getFunctionNode(
                $codebase,
                $function_storage,
                $function_name,
                $namespace_name,
            );
        }

        foreach ($constants as $fq_name => $type) {
            if ($type->isMixed()) {
                continue;
            }

            [$namespace_name, $constant_name] = self::splitName($fq_name);

            $namespaced_nodes[$namespace_name][$fq_name . ' const'] = new StmtVirtualConst_(
                [
                    new VirtualConst(
                        $constant_name,
                        self::getExpressionFromType($type, true),
                    ),
                ],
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

    /**
     * @return array{string, string} the namespace, empty for the global one, and the short name
     * @psalm-pure
     */
    public static function splitName(string $fq_name): array
    {
        $name_parts = explode('\\', $fq_name);
        $short_name = array_pop($name_parts);

        return [implode('\\', $name_parts), $short_name];
    }

    private static function getFunctionNode(
        Codebase $codebase,
        FunctionLikeStorage $function_storage,
        string $function_name,
        string $namespace_name
    ) : VirtualFunction {
        return new VirtualFunction(
            $function_name,
            [
                'byRef' => ($function_storage->flags & FunctionLikeStorage::RETURNS_BY_REF) !== 0,
                'params' => self::getFunctionParamNodes($codebase, $function_storage),
                'returnType' => $function_storage->signature_return_type
                    ? self::getParserTypeFromPsalmType($function_storage->signature_return_type)
                    : null,
                'stmts' => [],
            ],
            ['comments' => self::getDocblockComments($function_storage, $namespace_name)]
        );
    }

    /**
     * What follows the `@template` tag of a template: its name, its bounds and its default
     *
     * @psalm-capabilities read-props
     */
    public static function getTemplateDeclaration(
        ClassLikeStorage|FunctionLikeStorage $storage,
        string $template_name,
        Union $bound,
        string $namespace_name,
    ): string {
        $declaration = $template_name . ' as ' . $bound->toNamespacedString($namespace_name, [], null, false);
        $lower_bound = $storage->details?->type_template_lower_bounds[$template_name] ?? null;
        $default = $storage->details?->template_defaults[$template_name] ?? null;

        return $declaration
            . ($lower_bound ? ' super ' . $lower_bound->toNamespacedString($namespace_name, [], null, false) : '')
            . ($default ? ' = ' . $default->toNamespacedString($namespace_name, [], null, false) : '');
    }

    /**
     * The docblock of a function or method stub: its templates, and the types its signature doesn't express
     *
     * @return list<PhpParser\Comment\Doc>
     * @psalm-capabilities read-props|read-globals
     */
    public static function getDocblockComments(FunctionLikeStorage $function_storage, string $namespace_name): array
    {
        $docblock = new ParsedDocblock('', []);

        foreach ($function_storage->template_types ?: [] as $template_name => $map) {
            $type = array_values($map)[0];

            $docblock->tags['template'][]
                = self::getTemplateDeclaration($function_storage, $template_name, $type, $namespace_name);
        }

        foreach ($function_storage->params as $param) {
            if ($param->type && $param->type !== $param->signature_type) {
                $docblock->tags['param'][] = $param->type->toNamespacedString(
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
     * @return list<PhpParser\Node\Param>
     */
    public static function getFunctionParamNodes(Codebase $codebase, FunctionLikeStorage $method_storage): array
    {
        $param_nodes = [];

        foreach ($method_storage->params as $param) {
            $default_type = null;

            if (($param->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0 && ($param->flags & FunctionLikeParameter::IS_VARIADIC) === 0) {
                $default_type = $param->default_type instanceof UnresolvedConstantComponent
                    ? self::resolveConstant($codebase, $param->default_type)
                    : $param->default_type ?? Type::getMixed();
            }

            $param_nodes[] = new VirtualParam(
                new VirtualVariable($param->name),
                $default_type ? self::getExpressionFromType($default_type, true) : null,
                $param->signature_type
                    ? self::getParserTypeFromPsalmType($param->signature_type)
                    : null,
                ($param->flags & FunctionLikeParameter::BY_REF) !== 0,
                ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0
            );
        }

        return $param_nodes;
    }

    /**
     * The type of a constant expression, mixed when the constants it reads refer to each other or when it may have
     * several values: the stub would give one of them as the only one
     */
    public static function resolveConstant(Codebase $codebase, UnresolvedConstantComponent $component): Union
    {
        try {
            $type = ConstantTypeResolver::resolveUnion($codebase->classlikes, $component);
        } catch (CircularReferenceException) {
            return Type::getMixed();
        }

        return $type->isSingleAtomic() ? $type : Type::getMixed();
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

        if ($nodes === []) {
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

        if (in_array($name_lc, ['static', 'self', 'parent'], true)) {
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

                    $new_items[] = new VirtualArrayItem(
                        self::getExpressionFromType($property_type, $allow_new),
                        $key_type
                    );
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

        return new VirtualString(self::UNKNOWN_VALUE);
    }
}
