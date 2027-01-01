<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Aliases;
use Psalm\Issue\CodeIssue;

/**
 * @api
 */
final class FileStorage
{
    use CustomMetadataTrait;
    use PackedPropertiesCompat;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * Whether a define() in a function or a method of the file adds to $constants, as hoistConstants makes it do: a
     * scan that skips their bodies gives other constants
     *
     * @internal
     */
    public const HAS_FUNCTION_LIKE_CONSTANTS = 1 << 0;

    public const POPULATED = 1 << 1;

    public const DEEP_SCAN = 1 << 2;

    /**
     * Whether the file has statements other than functions, classes and includes, `use` and `declare` among them
     */
    public const HAS_EXTRA_STATEMENTS = 1 << 3;

    public const HAS_VISITOR_ISSUES = 1 << 4;

    /**
     * Whether the file declares strict_types
     */
    public const STRICT_TYPES = 1 << 5;

    /**
     * Whether the file may call class_alias() with a name psalm doesn't know: an alias that isn't a literal, an
     * unpacked argument, or class_alias as a callable
     */
    public const HAS_DYNAMIC_CLASS_ALIAS = 1 << 6;

    /**
     * Whether the file may call define() with a name psalm doesn't know: a name that isn't a literal, an unpacked
     * argument, or define as a callable
     */
    public const HAS_DYNAMIC_DEFINE = 1 << 7;

    /**
     * Whether the code of the file may read or write a variable of the global scope psalm doesn't know:
     * `global $$name`, `$GLOBALS[$name]` or `$GLOBALS` itself
     */
    public const HAS_DYNAMIC_GLOBAL = 1 << 8;

    /** The constants above that hold */
    public int $flags = 0;

    public ?FileDetails $details = null;

    /**
     * @var array<lowercase-string, string>
     */
    public array $classlikes_in_file = [];

    /**
     * @var array<lowercase-string, string>
     */
    public array $referenced_classlikes = [];

    /**
     * @var array<lowercase-string, string>
     */
    public array $required_classes = [];

    /**
     * @var array<lowercase-string, string>
     */
    public array $required_interfaces = [];

    /**
     * @var array<string, FunctionStorage>
     */
    public array $functions = [];

    /** @var array<string, string> */
    public array $declaring_function_ids = [];

    /** @var array<string, string> */
    public array $declaring_constants = [];

    /** @var array<lowercase-string, string> */
    public array $required_by_file_paths = [];

    /**
     * The files it includes if it does nothing else than declaring functions and classes, null otherwise. The path is
     * empty for an include Psalm can't resolve.
     *
     * @var list<string>|null
     */
    public ?array $only_includes = null;

    /**
     * Issues found while scanning the file, reported when it is analysed
     *
     * @internal
     * @var list<CodeIssue>
     */
    public array $scan_issues = [];

    public ?Aliases $aliases = null;

    /** @var Aliases[] */
    public array $namespace_aliases = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(public string $file_path)
    {
    }

    /**
     * @param int $flag one of the constants of this class
     * @psalm-mutation-free
     */
    public function hasFlag(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    /**
     * @param int $flag one of the constants of this class
     * @psalm-external-mutation-free
     */
    public function setFlag(int $flag, bool $value): void
    {
        $this->flags = $value ? $this->flags | $flag : $this->flags & ~$flag;
    }

    /**
     * $details, created if it isn't there yet: to write in it
     *
     * @psalm-external-mutation-free
     */
    public function ownDetails(): FileDetails
    {
        return $this->details ??= new FileDetails();
    }

    /**
     * Writes a property of $details, which stays null as long as all of them hold their defaults
     *
     * @psalm-external-mutation-free
     */
    public function setDetail(string $name, mixed $value): void
    {
        if ($this->details === null) {
            static $defaults = null;
            $defaults ??= new FileDetails();

            if ($defaults->{$name} === $value) {
                return;
            }
        }

        $this->ownDetails()->{$name} = $value;
    }

    public function __clone()
    {
        if ($this->details !== null) {
            $this->details = clone $this->details;
        }
    }
}
