#!/usr/bin/env php
<?php

declare(strict_types=1);

// Writes dictionaries/ExtensionStubSymbols.php from the stubs of stubs/extensions

use Psalm\Internal\Scanner\ExtensionStubSymbols;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$root = dirname(__DIR__, 2);
$lines = '';

foreach (ExtensionStubSymbols::readFromStubs($root . '/stubs/extensions') as $symbol => $extensions) {
    $lines .= '    ' . var_export($symbol, true) . ' => ['
        . implode(', ', array_map(static fn(string $extension): string => var_export($extension, true), $extensions))
        . "],\n";
}

file_put_contents(
    $root . '/dictionaries/ExtensionStubSymbols.php',
    "<?php // phpcs:ignoreFile\n\n/**\n"
    . " * The extensions whose stubs (stubs/extensions) declare a class-like, function or constant, by its lowercase"
    . " name.\n"
    . " * Written by bin/stubs/extension-symbols.php.\n *\n"
    . " * @var array<lowercase-string, non-empty-list<string>>\n */\nreturn [\n" . $lines . "];\n",
);
