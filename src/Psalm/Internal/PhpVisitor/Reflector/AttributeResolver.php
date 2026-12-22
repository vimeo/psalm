<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Storage\AttributeArg;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Type;

use function strtolower;

/**
 * @internal
 */
final class AttributeResolver
{
    /**
     * @psalm-pure
     */
    public static function isDeprecation(string $fq_class_name): bool
    {
        return $fq_class_name === 'Deprecated'
            || $fq_class_name === 'Psalm\\Deprecated'
            || $fq_class_name === 'JetBrains\\PhpStorm\\Deprecated';
    }

    /**
     * @param array<PhpParser\Node\AttributeGroup> $attr_groups
     * @return list<AttributeStorage>
     */
    public static function resolveGroups(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        array $attr_groups,
        ?string $fq_classlike_name,
    ): array {
        $attributes = [];

        foreach ($attr_groups as $attr_group) {
            foreach ($attr_group->attrs as $attr) {
                $attributes[] = self::resolve(
                    $codebase,
                    $file_scanner,
                    $file_storage,
                    $aliases,
                    $attr,
                    $fq_classlike_name,
                );
            }
        }

        return $attributes;
    }

    public static function resolve(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        PhpParser\Node\Attribute $stmt,
        ?string $fq_classlike_name,
    ): AttributeStorage {
        if ($stmt->name instanceof PhpParser\Node\Name\FullyQualified) {
            $fq_type_string = (string)$stmt->name;
        } else {
            $fq_type_string = ClassLikeAnalyzer::getFQCLNFromNameObject($stmt->name, $aliases);
        }

        $codebase->scanner->queueClassLikeForScanning($fq_type_string);
        $file_storage->referenced_classlikes[strtolower($fq_type_string)] = $fq_type_string;

        $args = [];

        foreach ($stmt->args as $arg_node) {
            $key = $arg_node->name->name ?? null;

            $const_type = SimpleTypeInferer::infer(
                $codebase,
                new NodeDataProvider(),
                $arg_node->value,
                $aliases,
                null,
                [],
                $fq_classlike_name,
            );

            if (!$const_type) {
                $const_type = ExpressionResolver::getUnresolvedClassConstExpr(
                    $arg_node->value,
                    $aliases,
                    $fq_classlike_name,
                );
            }

            if (!$const_type) {
                $const_type = Type::getMixed();
            }

            $args[] = new AttributeArg(
                $key,
                $const_type,
                new CodeLocation($file_scanner, $arg_node->value),
            );
        }

        return new AttributeStorage(
            $fq_type_string,
            $args,
            new CodeLocation($file_scanner, $stmt),
            new CodeLocation($file_scanner, $stmt->name),
        );
    }
}
