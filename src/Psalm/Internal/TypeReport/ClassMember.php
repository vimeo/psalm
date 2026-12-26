<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use PhpParser\Node\FunctionLike;
use Psalm\Internal\Provider\NodeDataProvider;

/**
 * An analysed method or property hook of a class declared in a function or a block, which is reported with the code
 * around the class: only that knows which of its analyses count
 *
 * @internal
 * @psalm-immutable
 */
final class ClassMember
{
    /**
     * @param ?string $class_id the class, see TypeReport::getAnonymousClassId() for one without a name. Null if the
     *     place of the code tells it: the member is written in an anonymous class.
     */
    public function __construct(
        public readonly FunctionLike $node,
        public readonly NodeDataProvider $node_data,
        public readonly string $file_path,
        public readonly ?string $class_id,
    ) {
    }
}
