#!/usr/bin/env php
<?php

declare(strict_types=1);

// Original Idea for the code in here came from:
// https://github.com/phan/phan/blob/93c1c2/src/Phan/Language/Internal/PropertyMap.php#L49
// We differ however:
// 1. we parse the XML and extract original class and property names instead of the normalized identifiers.
// 2. We ignore non-parsable files.
//
// What we are currently missing is properly parsing of <xi:include> directives.

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

use function Psalm\Internal\Stubs\extractClassesFromStatements;
use function Psalm\Internal\Stubs\serializeArray;

set_error_handler(function ($num, $str, $file, $line, $context = null): void {
    throw new ErrorException($str, 0, $num, $file, $line);
});

foreach ([__DIR__ . '/../../../../autoload.php', __DIR__ . '/../../vendor/autoload.php'] as $file) {
    if (file_exists($file)) {
        require $file;
        break;
    }
}
require __DIR__ . '/gen_callmap_utils.php';

$parser = (new ParserFactory)->createForNewestSupportedVersion();
$traverser = new NodeTraverser();
$traverser->addVisitor(new NameResolver);

$stubbedClasses = [];
foreach (new RecursiveDirectoryIterator(
    __DIR__ . '/../../stubs',
    FilesystemIterator::CURRENT_AS_PATHNAME|FilesystemIterator::SKIP_DOTS,
) as $file) {
    if (is_dir($file)) {
        continue;
    }
    $contents = file_get_contents($file);
    $stmts = $parser->parse($contents);
    $stmts = $traverser->traverse($stmts);

    $stubbedClasses += extractClassesFromStatements($stmts);
}
unset($file, $contents, $stmts);

$docDirs = [
    'doc-en' => realpath(__DIR__ . '/../../build/doc-en'),
    'doc-extensions' => realpath(__DIR__ . '/../../build/doc-extensions'),
];

if (in_array(false, $docDirs, true)) {
    echo 'PHP doc not found!' . PHP_EOL;
    foreach ($docDirs as $repo => $path) {
        if (false === $path) {
            echo 'Please execute: git clone git@github.com:php/' . $repo . '.git '
                . dirname(__DIR__, 2) . '/build/' . $repo . PHP_EOL;
        }
    }
    die(1);
}

$classes = require_once dirname(__DIR__, 2) . '/dictionaries/ManualPropertyMap.php';


libxml_use_internal_errors(true);
foreach ($docDirs as $docDir) {
    $files = new RegexIterator(
        new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $docDir,
                FilesystemIterator::CURRENT_AS_PATHNAME|FilesystemIterator::SKIP_DOTS,
            ),
            RecursiveIteratorIterator::LEAVES_ONLY,
        ),
        '/.*.xml$/',
    );

    foreach ($files as $file) {
        $contents = file_get_contents($file);
        // FIXME: find a way to ignore custom entities, for now we strip them.
        $contents = (string) preg_replace('#&[a-zA-Z\d.\-_]+;#', '', $contents);
        $contents = (string) preg_replace('#%[a-zA-Z\d.\-_]+;#', '', $contents);
        $contents = (string) preg_replace('#<!ENTITY[^>]+>#', '', $contents);
        try {
            $simple = new SimpleXMLElement($contents);
        } catch (Throwable $exception) {
            // FIXME: we ignore files with XML errors at the moment because the input XML is not always sober.
            //        Examples are rpminfo/entities.functions.xml, wkhtmltox/wkhtmltox/bits/web.xml,
            //        wkhtmltox/wkhtmltox/bits/load.xml
            echo sprintf(
                "%1\$s: Ignoring %2\$s: %3\$s\n%4\$s",
                $file,
                get_class($exception),
                $exception->getMessage(),
                implode("\n", array_map(fn(LibXMLError $error): string => $error->message, libxml_get_errors())),
            );
            libxml_clear_errors();
            continue;
        }

        $namespaces = $simple->getNamespaces();
        $simple->registerXPathNamespace('docbook', 'http://docbook.org/ns/docbook');
        foreach ($simple->xpath('//docbook:classsynopsis') as $classSynopsis) {
            $classSynopsis->registerXPathNamespace('docbook', 'http://docbook.org/ns/docbook');
            try {
                $class = strtolower((string) $classSynopsis->xpath('./docbook:ooclass/docbook:classname')[0]);
            } catch (Throwable) {
                continue;
            }
            if (isset($stubbedClasses[$class])) {
                continue;
            }
            foreach ($classSynopsis->xpath('.//docbook:fieldsynopsis') as $item) {
                assert($item instanceof SimpleXMLElement);
                $property = (string) $item->varname;
                if (isset($classes[$class][$property])) {
                    continue;
                }

                $type = $item->type[0];
                if (null === $type) {
                    continue;
                }
                assert($type instanceof SimpleXMLElement);
                $typeClass = $type->attributes(/*'http://docbook.org/ns/docbook'*/)->class;
                if (null === $typeClass) {
                    $type = (string) $type;
                } elseif ('union' === (string) $typeClass) {
                    $types = [];
                    foreach ($type as $subType) {
                        $types[] = (string) $subType;
                    }
                    $type = implode('|', $types);
                }
                switch ($type) {
                    case '':
                        // Some properties are not properly defined - we ignore them then.
                        continue 2;
                    // case 'integer':
                    //     $type = 'int';
                    default:
                }
                $modifier = (string) $item->modifier;
                // We do not want to handle constants... I guess?!
                if ('const' === $modifier) {
                    continue;
                }

                $classes[$class][$property] = $type;
            }
        }
    }
}

$serialized = serializeArray($classes, '');
file_put_contents(
    dirname(__DIR__, 2) . '/dictionaries/PropertyMap.php',
    <<<EOF
<?php
namespace Psalm\Internal;

/**
 * Automatically created by bin/stubs/update-property-map.php
 *
 * Please do not modify - adapt the override constants in above file instead.
 */

return $serialized;

EOF,
);
