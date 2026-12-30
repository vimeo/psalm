<?php // phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols


declare(strict_types=1);

use function Psalm\Internal\Stubs\exportArray;

// This file runs in the stub image of every PHP version, from 7.0 (see gen_callmap.sh): keep PHP 7.0 syntax, and check
// PHP_VERSION_ID before calling newer functions.

// Reject a mistagged image before it overwrites the callmap of a different PHP version.
if (isset($argv[1]) && $argv[1] !== PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) {
    throw new RuntimeException('Expected PHP ' . $argv[1] . ', running ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
}

// Reject incomplete images before missing reflection metadata erases native override contracts.
foreach (explode(' ', $argv[2] ?? '') as $extension) {
    if ($extension !== '' && !extension_loaded($extension)) {
        throw new RuntimeException('Required extension is not loaded: ' . $extension);
    }
}

require __DIR__ . '/export_array.php';

$callmap = [];
// the extension of each entry: gen_callmap.php keeps the overrides of the extensions a version's image lacks
$extensions = [];

function namedTypeName(ReflectionNamedType $refl): string
{
    return $refl->getName();
}

/**
 * @psalm-param ?ReflectionType $reflection_type
 */
function typeToString($reflection_type, string $defaultType): string
{
    if (!$reflection_type) {
        return $defaultType;
    }

    if ($reflection_type instanceof ReflectionNamedType) {
        $type = $reflection_type->getName();
    } elseif ($reflection_type instanceof ReflectionUnionType) {
        // namedTypeName(...) is a parse error before PHP 8.1
        $type = implode('|', array_map('namedTypeName', $reflection_type->getTypes()));
    } elseif ($reflection_type instanceof ReflectionType) {
        $type = $reflection_type->__toString();
    } else {
        // $reflection_type::class is a compile error before PHP 8.0
        throw new LogicException('Unexpected reflection class ' . get_class($reflection_type) . ' found.');
    }

    // Union members already include null; mixed and null also need no nullable suffix.
    if (!$reflection_type instanceof ReflectionUnionType
        && $reflection_type->allowsNull()
        && $type !== 'mixed'
        && $type !== 'null'
    ) {
        $type .= '|null';
    }

    return $type;
}

/**
 * @return array<int|string, string>
 */
function paramsToEntries(ReflectionFunctionAbstract $reflectionFunction, string $defaultReturnType): array
{
    // phpcs:disable SlevomatCodingStandard.Numbers.RequireNumericLiteralSeparator.RequiredNumericLiteralSeparator
    $native = $reflectionFunction->getReturnType();
    $tentative = PHP_VERSION_ID >= 80100 ? $reflectionFunction->getTentativeReturnType() : null;
    $signature = $native ?? $tentative;

    $res = [typeToString($signature, $defaultReturnType)];

    // Keep the reflected contract separate from the return type refined by callmap overrides.
    if ($signature !== null) {
        $res = [-1 => typeToString($signature, 'mixed')];
        if ($native === null) {
            $res[-2] = 'tentative';
        }
    } elseif ($reflectionFunction->isInternal()
        || preg_match('~^@\w+/~', (string) $reflectionFunction->getFileName())
    ) {
        // An untyped downloaded stub does not establish the absence of a native contract.
        $res[-2] = 'none';
    }

    $names = [];
    foreach ($reflectionFunction->getParameters() as $position => $param) {
        $key = $param->getName();
        // the arginfo of some PHP 7 functions repeats a name, e.g. oci_lob_is_equal(lob_descriptor, lob_descriptor)
        if (isset($names[$key])) {
            $key .= '_' . ($position + 1);
        }
        $names[$key] = true;
        if ($param->isVariadic()) {
            $key = "...$key";
        }
        if ($param->isPassedByReference()) {
            $key = "&$key";
        }
        if ($param->isOptional()) {
            $key .= '=';
        }

        $res[$key] = typeToString($param->getType(), 'mixed');
    }

    return $res;
}

/**
 * The extension of a function or class, '' if none. Extensions that embed PHP code (swoole's library) evaluate it
 * under an "@<extension>/..." file name.
 *
 * @psalm-param ReflectionFunction|ReflectionClass $reflection
 */
function extensionOf($reflection): string
{
    $extension = $reflection->getExtensionName();
    if ($extension !== false) {
        return strtolower($extension);
    }

    return preg_match('~^@(\w+)/~', (string) $reflection->getFileName(), $matches) ? strtolower($matches[1]) : '';
}

// TEMP: not recommended, install the extension in the Dockerfile, instead
foreach ([
    'couchbase/couchbase.php',
    'ibm_db2/ibm_db2.php',
] as $stub) {
    if ($stub === 'ibm_db2/ibm_db2.php' && PHP_MAJOR_VERSION < 8) {
        continue;
    }
    $stub = file_get_contents("https://github.com/JetBrains/phpstorm-stubs/raw/refs/heads/master/$stub");
    if ($stub === false) {
        throw new RuntimeException('Cannot download the extension stub');
    }
    if (PHP_MAJOR_VERSION === 7 && PHP_MINOR_VERSION === 0) {
        $stub = str_replace(['?', '<php'], ['', '<?php'], $stub);
        $stub = str_replace(['public const', 'protected const', 'private const'], 'const', $stub);
    }
    // Parallel PHP-version runs must not overwrite a shared extension-stub file.
    $temporaryFile = tempnam(sys_get_temp_dir(), 'psalm-callmap-');
    if ($temporaryFile === false) {
        throw new RuntimeException('Cannot prepare the extension stub');
    }
    try {
        if (file_put_contents($temporaryFile, $stub) === false) {
            throw new RuntimeException('Cannot write the extension stub');
        }
        require $temporaryFile;
    } finally {
        unlink($temporaryFile);
    }
}

foreach (get_defined_functions() as $sub) {
    foreach ($sub as $name) {
        $name = strtolower($name);
        if ($name === 'paramstoentries') {
            continue;
        }
        if ($name === 'typetostring') {
            continue;
        }
        if ($name === 'namedtypename') {
            continue;
        }
        if ($name === 'extensionof') {
            continue;
        }
        $func = new ReflectionFunction($name);

        $args = paramsToEntries($func, 'mixed');

        $callmap[$name] = $args;
        $extension = extensionOf($func);
        if ($extension !== '') {
            $extensions[$name] = $extension;
        }
    }
}

// Interfaces are not included in get_declared_classes(); their signatures need separate callmap entries.
foreach (array_merge(get_declared_classes(), get_declared_interfaces()) as $class) {
    $refl = new ReflectionClass($class);
    // what an anonymous class of the PHP library of an extension (swoole) declares can't be called by name
    if ($refl->isAnonymous()) {
        continue;
    }

    foreach ($refl->getMethods() as $method) {
        $args = paramsToEntries($method, $method->getName() === '__construct' ? 'void' : 'mixed');
    
        $callmap[strtolower($class.'::'.$method->getName())] = $args;
        $extension = extensionOf($refl);
        if ($extension !== '') {
            $extensions[strtolower($class.'::'.$method->getName())] = $extension;
        }
    }
}

$payload = '<?php // phpcs:ignoreFile

return '.exportArray($callmap).';';
$f = __DIR__.'/../../dictionaries/autogen/CallMap_'.PHP_MAJOR_VERSION.PHP_MINOR_VERSION.'.php';

file_put_contents($f, $payload);

ksort($extensions);
$payload = '<?php // phpcs:ignoreFile

return '.exportArray($extensions).';';
$f = __DIR__.'/../../dictionaries/autogen/CallMapExtensions_'.PHP_MAJOR_VERSION.PHP_MINOR_VERSION.'.php';

// one argument per line would need a trailing comma, which PHP 7.0-7.2 don't parse
file_put_contents($f, $payload);
