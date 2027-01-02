<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\FileSource;
use Psalm\Type\Union;

/**
 * @internal
 */
final class VarDocblockComment
{
    public ?Union $type = null;

    public ?string $var_id = null;

    public ?int $line_number = null;

    public ?int $type_start = null;

    public ?int $type_end = null;

    /**
     * Whether the type comes from a `@phpstan-var` tag
     */
    public bool $from_phpstan = false;

    /**
     * Whether or not the property is deprecated
     */
    public bool $deprecated = false;

    public bool $experimental = false;

    /**
     * Whether or not the property is internal
     */
    public bool $internal = false;

    /**
     * If set, the property is internal to the given namespace.
     *
     * @var list<non-empty-string>
     */
    public array $psalm_internal = [];

    /**
     * Whether or not the property is readonly
     */
    public bool $readonly = false;

    /**
     * Whether or not to allow mutation by internal methods
     */
    public bool $allow_private_mutation = false;

    public int $removed_taints = 0;

    /**
     * @var array<int, string>
     */
    public array $suppressed_issues = [];

    public ?string $description = null;

    /**
     * @psalm-mutation-free
     */
    public function getTypeLocation(FileSource $file_source): ?DocblockTypeLocation
    {
        if ($this->type_start === null || $this->type_end === null || $this->line_number === null) {
            return null;
        }

        return new DocblockTypeLocation($file_source, $this->type_start, $this->type_end, $this->line_number);
    }
}
