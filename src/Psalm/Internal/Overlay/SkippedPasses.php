<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Issue\MissingAbstractPureAnnotation;
use Psalm\Issue\MissingImmutableAnnotation;
use Psalm\Issue\MissingInterfaceImmutableAnnotation;
use Psalm\Issue\MissingPureAnnotation;
use Psalm\Issue\TaintedInput;

/**
 * The passes over the whole project, which an overlay analysis skips unless the request asks for them
 *
 * @internal
 * @psalm-pure
 */
final class SkippedPasses
{
    /** The names `not_checked` gives them => what they report, subclasses included */
    public const ISSUES = [
        'unused_code' => ClassLikes::CONSOLIDATED_DATA_ISSUES,
        'taint' => [TaintedInput::class],
        'purity_suggestions' => [
            MissingAbstractPureAnnotation::class,
            MissingImmutableAnnotation::class,
            MissingInterfaceImmutableAnnotation::class,
            MissingPureAnnotation::class,
        ],
    ];
}
