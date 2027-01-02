<?php

declare(strict_types=1);

namespace Psalm\Internal\Incremental;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\PhpVisitor\Reflector\StringStartScanner;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Type\Union;
use RuntimeException;
use UnexpectedValueException;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_values;
use function hash;
use function ksort;
use function sort;
use function str_contains;
use function strpos;
use function strtolower;
use function substr;

use const ARRAY_FILTER_USE_KEY;
use const DIRECTORY_SEPARATOR;

/**
 * The hash of each thing the analysis of a file can read (see ReadRecorder), in this run. A file whose contents and
 * reads have the same hashes as in an earlier run has the same result.
 *
 * @internal
 */
final class Fingerprints
{
    // the first character of a key tells what the rest of it names
    public const CLASSLIKE = 'c';
    public const CASING = 'k';
    public const DESCENDANTS = 'd';
    public const TRAIT_USERS = 'T';
    public const CONSTRUCTOR_CALLS = 'n';
    public const STRING_STARTS = 's';
    public const FILE_STORAGE = 'f';
    /** The closures of a file, which only the analysis of its code reads */
    public const CLOSURES = 'l';
    public const CONTENTS = 'b';
    public const INCLUDERS = 'i';
    public const PATH = 'p';
    public const GLOBAL_FUNCTION = 'u';
    public const GLOBAL_CONSTANT = 'g';
    public const ALL_GLOBAL_CONSTANTS = 'G';
    public const CONSTANT_NAME = 'N';
    public const TEMPLATE_LOWER_BOUND = 't';
    public const COMPOSER_PACKAGE = 'm';
    public const ALL_FILES = 'F';
    public const ALL_CLASSLIKES = 'C';

    private readonly StorageHasher $hasher;

    /** @var array<string, string> */
    private array $fingerprints = [];

    /** @psalm-capabilities read-props */
    public function __construct(private readonly Codebase $codebase)
    {
        $this->hasher = new StorageHasher();
    }

    public function get(string $key): string
    {
        return $this->fingerprints[$key] ??= $this->compute(substr($key, 0, 1), substr($key, 1));
    }

    private function compute(string $kind, string $name): string
    {
        $codebase = $this->codebase;

        switch ($kind) {
            case self::CLASSLIKE:
                $storage = $codebase->classlike_storage_provider->has($name)
                    ? $codebase->classlike_storage_provider->get($name)
                    : null;

                return $this->hasher->hash([
                    $storage,
                    $codebase->classlikes->getNameFacts(strtolower($name)),
                    $codebase->classlike_storage_provider->isRedeclared($name),
                ]);

            case self::CASING:
                return $this->hasher->hash($codebase->classlikes->getCasingFacts($name));

            case self::DESCENDANTS:
                if (!$codebase->classlike_storage_provider->has($name)) {
                    return '';
                }

                $storage = $codebase->classlike_storage_provider->get($name);
                $descendants = $storage->dependent_classlikes;
                ksort($descendants);

                return $this->hasher->hash([array_keys($descendants), $storage->has_children]);

            case self::TRAIT_USERS:
                $users = TraitAnalyzer::getUsers($name);
                ksort($users);

                return $this->hasher->hash($users);

            case self::CONSTRUCTOR_CALLS:
                // in the order of the scan, which the cache changes
                $news = StringStartScanner::getNews($codebase, $name);
                sort($news);

                return $this->hasher->hash($news);

            case self::STRING_STARTS:
                return $codebase->classlike_storage_provider->has($name)
                    ? $this->hasher->hash($codebase->classlike_storage_provider->get($name)->string_starts)
                    : '';

            case self::FILE_STORAGE:
                return $codebase->file_storage_provider->has($name)
                    ? $this->hasher->hash($codebase->file_storage_provider->get($name))
                    : '';

            case self::CLOSURES:
                return $codebase->file_storage_provider->has($name)
                    ? $this->hasher->hash(array_values(array_filter(
                        $codebase->file_storage_provider->get($name)->functions,
                        static fn(string $function_id): bool => str_contains($function_id, ':'),
                        ARRAY_FILTER_USE_KEY,
                    )))
                    : '';

            case self::CONTENTS:
                try {
                    return $codebase->scanner->getScannedFileHash($name)
                        ?? $codebase->file_provider->getContentsHash($name);
                } catch (UnexpectedValueException | RuntimeException) {
                    return '';
                }

            case self::INCLUDERS:
                if (!$codebase->file_storage_provider->has($name)) {
                    return '';
                }

                $includers = $codebase->file_storage_provider->get($name)->required_by_file_paths;
                ksort($includers);

                return $this->hasher->hash($includers);

            case self::PATH:
                return $codebase->file_provider->getKind($name);

            case self::GLOBAL_FUNCTION:
                return $this->hasher->hash($codebase->functions->getAllStubbedFunctions()[$name] ?? null);

            case self::GLOBAL_CONSTANT:
                return $this->hasher->hash([
                    $codebase->getStubbedConstantType($name),
                    $codebase->getUnresolvedGlobalConstant($name),
                    $codebase->isDeprecatedGlobalConstant($name),
                    self::getPredefinedConstantType($codebase->config->getPredefinedConstants(), $name),
                ]);

            case self::ALL_GLOBAL_CONSTANTS:
                $constants = $codebase->getAllStubbedConstants();
                $unresolved = $codebase->getAllUnresolvedGlobalConstants();
                $deprecated = $codebase->getAllDeprecatedGlobalConstants();
                $predefined = $codebase->config->getPredefinedConstants();
                $predefined_types = [];

                foreach ($predefined as $const_name => $_) {
                    $predefined_types[$const_name] = self::getPredefinedConstantType($predefined, $const_name);
                }

                ksort($constants);
                ksort($unresolved);
                ksort($deprecated);
                ksort($predefined_types);

                return $this->hasher->hash([$constants, $unresolved, $deprecated, $predefined_types]);

            case self::TEMPLATE_LOWER_BOUND:
                if ($name === ' ') {
                    return $codebase->type_template_lower_bounds->isEmpty() ? '' : '1';
                }

                $separator = (int) strpos($name, ' ');

                return $this->hasher->hash($codebase->type_template_lower_bounds->get(
                    substr($name, 0, $separator),
                    substr($name, $separator + 1),
                ));

            case self::COMPOSER_PACKAGE:
                $file_path = $name . DIRECTORY_SEPARATOR . 'composer.json';

                return $this->hasher->hash([
                    $codebase->config->getDeclaredExtensionsOf($file_path),
                    $codebase->config->getLowestComposerPhpVersionIdOf($file_path),
                ]);

            case self::CONSTANT_NAME:
                $const_names = ConstFetchAnalyzer::getGlobalConstNames($codebase);

                return $const_names[$name] ?? $const_names[CodeUseGraph::constantMemberId($name)] ?? '';

            case self::ALL_FILES:
                return $this->hashDeclarations();

            case self::ALL_CLASSLIKES:
                $names = ClassLikeStorageProvider::getAll();
                ksort($names);
                $hashes = '';

                foreach ($names as $name_lc => $_) {
                    $hashes .= $name_lc . $this->get(self::CLASSLIKE . $name_lc);
                }

                return hash('xxh128', $hashes);
        }

        throw new UnexpectedValueException('Unknown key ' . $kind . $name);
    }

    /**
     * What the loops over the storages of every file read of them
     */
    private function hashDeclarations(): string
    {
        $file_storages = FileStorageProvider::getAll();
        ksort($file_storages);
        $declarations = [];

        foreach ($file_storages as $file_path => $storage) {
            $function_ids = [];
            foreach ($storage->functions as $function_id => $_) {
                if (!str_contains($function_id, ':')) {
                    $function_ids[] = $function_id;
                }
            }

            $declared = [
                $function_ids,
                $storage->constants,
                $storage->unresolved_constants,
                $storage->declared_constants,
                $storage->declaring_function_ids,
                $storage->global_variables,
                $storage->possible_class_aliases,
                $storage->has_dynamic_class_alias,
                $storage->has_dynamic_define,
                $storage->has_dynamic_global,
            ];

            if ($declared !== [[], [], [], [], [], [], [], false, false, false]) {
                $declarations[$file_path] = [$this->codebase->scanner->isStubFile($file_path), $declared];
            }
        }

        return $this->hasher->hash($declarations);
    }

    /**
     * The type the analysis gives a constant of this process: one of PHP, or one the autoloader of the project defines
     *
     * @param array<string, mixed> $predefined_constants
     */
    private static function getPredefinedConstantType(array $predefined_constants, string $name): ?Union
    {
        return array_key_exists($name, $predefined_constants)
            ? ClassLikeAnalyzer::getTypeFromValue($predefined_constants[$name])
            : null;
    }
}
