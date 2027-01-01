<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\SyntaxVersionAnalyzer;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Issue\ParseError;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\PropertyHookStorage;
use Psalm\Storage\PropertyStorage;

use function strtolower;

/**
 * Stores the hooks of a declared or promoted property.
 *
 * @internal
 */
final class PropertyHookResolver
{
    /**
     * @param list<PhpParser\Node\PropertyHook> $hooks
     */
    public static function resolve(
        array $hooks,
        PropertyStorage $property_storage,
        ClassLikeStorage $class_storage,
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        CodeLocation $property_location,
        string $property_id,
    ): void {
        $hints_php_version_id = StatementsProvider::getPhpVersionIdOfFile($codebase, $file_storage->file_path);
        $message = $hooks === [] ? null : SyntaxVersionAnalyzer::getMessage(
            SyntaxVersionAnalyzer::PROPERTY_HOOKS,
            $hints_php_version_id,
        );

        if ($message !== null) {
            $class_storage->ownDetails()->docblock_issues[] = new ParseError(
                $message . ', but ' . $property_id . ' uses it',
                $property_location,
            );
        }

        foreach ($hooks as $hook) {
            $hook_name = strtolower($hook->name->toString());

            if ($hook_name !== 'get' && $hook_name !== 'set') {
                $class_storage->ownDetails()->docblock_issues[] = new ParseError(
                    'Property hooks must be either "get" or "set"',
                    $property_location,
                );

                continue;
            }

            // Hook docblocks are not part of the external write contract yet.
            $param_type = null;
            $hook_param_type = $hook->params[0]->type ?? null;
            if ($hook_name === 'set' && $hook_param_type !== null) {
                $param_type = TypeHintResolver::resolve(
                    $hook_param_type,
                    new CodeLocation($file_scanner, $hook_param_type),
                    $codebase,
                    $file_storage,
                    $class_storage,
                    $aliases,
                    $hints_php_version_id,
                );
            }

            $hook_storage = new PropertyHookStorage(
                $hook_name === 'get',
                $hook->isFinal(),
                $hook->byRef,
                new CodeLocation($file_scanner, $hook, null, true),
                $param_type,
                $hook->body === null,
            );

            if (($hook_storage->flags & PropertyHookStorage::IS_GET) !== 0) {
                $property_storage->setDetail('hook_get', $hook_storage);
            } else {
                $property_storage->setDetail('hook_set', $hook_storage);
            }
        }
    }
}
