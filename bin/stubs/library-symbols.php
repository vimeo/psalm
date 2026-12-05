#!/usr/bin/env php
<?php

declare(strict_types=1);

// Writes dictionaries/LibraryStubSymbols.php from the stubs of stubs/libraries

use Psalm\Internal\Scanner\LibraryStubSymbols;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$root = dirname(__DIR__, 2);
$lines = '';

$export_list = static fn(array $names): string
    => '[' . implode(', ', array_map(static fn(string $name): string => var_export($name, true), $names)) . ']';

foreach (LibraryStubSymbols::readFromStubs($root . '/stubs/libraries') as $stub => [$classlikes, $functions]) {
    $lines .= '    ' . var_export($stub, true) . ' => [' . $export_list($classlikes) . ', '
        . $export_list($functions) . "],\n";
}

file_put_contents(
    $root . '/dictionaries/LibraryStubSymbols.php',
    "<?php // phpcs:ignoreFile\n\n/**\n"
    . " * The class-likes and the functions the library stubs (stubs/libraries) declare, by"
    . " `<vendor>/<package>.phpstub`.\n"
    . " * Written by bin/stubs/library-symbols.php.\n *\n"
    . " * @var array<string, array{list<string>, list<lowercase-string>}>\n */\nreturn [\n" . $lines . "];\n",
);
