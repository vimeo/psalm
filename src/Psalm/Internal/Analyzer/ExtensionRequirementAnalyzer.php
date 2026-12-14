<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Issue\MissingExtensionRequirement;
use Psalm\IssueBuffer;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\IsClassEqual;
use Psalm\Type\Atomic\TNamedObject;

use function array_intersect;
use function str_replace;

/**
 * Reports the builtin functions and classes of extensions composer.json doesn't declare: that of the package of a
 * monorepo the code belongs to, else that of the project (see Config::getDeclaredExtensionsOf()).
 *
 * @internal
 */
final class ExtensionRequirementAnalyzer
{
    /**
     * The extensions PHP can't be built without (php-src has no configure option to disable them), from the PHP
     * version (as an id) they are always built in
     */
    private const CORE_EXTENSIONS = [
        'core' => 0,
        'date' => 0,
        'pcre' => 0,
        'reflection' => 0,
        'spl' => 0,
        'standard' => 0,
        'hash' => 7_04_00,
        'json' => 8_00_00,
        'random' => 8_02_00,
        'uri' => 8_05_00,
        'zend opcache' => 8_05_00,
    ];

    /**
     * The extensions that can't be loaded without another one (php-src's ZEND_MOD_REQUIRED), by the extension they
     * require, from the PHP version (as an id) they do
     */
    private const REQUIRING_EXTENSIONS = [
        'dom' => ['xsl' => 8_03_00],
        'libxml' => [
            'dom' => 0,
            'simplexml' => 0,
            'soap' => 8_04_00,
            'xmlreader' => 0,
            'xmlwriter' => 8_04_00,
            'xsl' => 0,
        ],
        'pdo' => [
            'pdo_dblib' => 0,
            'pdo_firebird' => 0,
            'pdo_mysql' => 0,
            'pdo_oci' => 0,
            'pdo_odbc' => 0,
            'pdo_pgsql' => 0,
            'pdo_sqlite' => 0,
        ],
    ];

    /**
     * A call of a builtin function, or a reference to a builtin class, interface or enum. A polyfill doesn't make the
     * extension optional: composer.json declares that with suggest, unless the polyfill package provides it.
     *
     * @param array<string> $suppressed_issues
     */
    public static function check(
        Codebase $codebase,
        string $function_or_class,
        bool $is_class,
        CodeLocation $code_location,
        ?Context $context,
        array $suppressed_issues,
    ): void {
        $extension = self::getUndeclaredExtensions(
            $codebase,
            $function_or_class,
            $is_class,
            $code_location->file_path,
            $context,
        )[0] ?? null;
        if ($extension === null) {
            return;
        }

        $composer_name = str_replace(' ', '-', $extension);

        IssueBuffer::maybeAdd(
            new MissingExtensionRequirement(
                $function_or_class . ' is part of the ext-' . $composer_name . ' extension, which composer.json'
                    . ' doesn\'t require: add it to require, or to suggest if the code works without it',
                $code_location,
            ),
            $suppressed_issues,
        );
    }

    /**
     * The undeclared extensions that are loaded where one of the assertions holds: an object is an instance of a
     * builtin class only where the class exists. They aren't part of the assertions of the condition, whose negation
     * would then no longer say that the object isn't an instance of the class.
     *
     * @param array<Assertion> $assertions alternatives
     * @return array<string>
     */
    public static function getAssertedExtensions(Codebase $codebase, array $assertions, string $file_path): array
    {
        if ($codebase->config->getDeclaredExtensionsOf($file_path) === null) {
            return [];
        }

        $extensions_by_alternative = [];
        foreach ($assertions as $assertion) {
            $type = $assertion->isNegation() ? null : $assertion->getAtomicType();
            $class = match (true) {
                $assertion instanceof IsClassEqual => $assertion->type,
                $type instanceof TNamedObject => $type->value,
                default => null,
            };

            if ($class === null
                || !$codebase->classlike_storage_provider->has($class)
                || $codebase->classlike_storage_provider->get($class)->user_defined
            ) {
                return [];
            }

            $extensions_by_alternative[] = self::getUndeclaredExtensions($codebase, $class, true, $file_path, null);
        }

        return $extensions_by_alternative === [] ? [] : array_intersect(...$extensions_by_alternative);
    }

    /**
     * The extensions of the symbol in the PHP versions the code runs on, except those that are part of the core in
     * that version, declared or checked
     *
     * @return list<string>
     */
    private static function getUndeclaredExtensions(
        Codebase $codebase,
        string $function_or_class,
        bool $is_class,
        string $file_path,
        ?Context $context,
    ): array {
        $declared_extensions = $codebase->config->getDeclaredExtensionsOf($file_path);
        if ($declared_extensions === null) {
            return [];
        }

        // the code also runs on the older PHP versions composer.json allows, which may have been built without it
        $lowest_php_version_id = $codebase->config->getLowestComposerPhpVersionIdOf($file_path);
        $extensions = InternalCallMapHandler::getExtensions($function_or_class, $is_class, $lowest_php_version_id);
        $undeclared_extensions = [];
        foreach ($extensions as $extension => $since) {
            $core_since = self::CORE_EXTENSIONS[$extension] ?? null;
            if ($core_since !== null && $core_since <= $since) {
                continue;
            }

            if (self::isDeclaredOrChecked($extension, $declared_extensions, $context)) {
                continue;
            }

            // an extension requiring it can't be loaded without it
            foreach (self::REQUIRING_EXTENSIONS[$extension] ?? [] as $requiring_extension => $requiring_since) {
                if ($requiring_since <= $since
                    && self::isDeclaredOrChecked($requiring_extension, $declared_extensions, $context)
                ) {
                    continue 2;
                }
            }

            $undeclared_extensions[] = $extension;
        }

        return $undeclared_extensions;
    }

    /**
     * @param array<string, true> $declared_extensions
     * @psalm-capabilities read-props
     */
    private static function isDeclaredOrChecked(
        string $extension,
        array $declared_extensions,
        ?Context $context,
    ): bool {
        if (isset($declared_extensions[str_replace(' ', '-', $extension)])
            || ($extension === 'zend opcache' && isset($declared_extensions['opcache']))
        ) {
            return true;
        }

        $check = $context->vars_in_scope[Context::getExtensionVarId($extension)] ?? null;

        // an exception may have left a try before the check
        return $check !== null
            && $check->isTrue()
            && !$check->possibly_undefined
            && !$check->possibly_undefined_from_try;
    }
}
