<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\Type\Union;

/**
 * The closures the analysis of the methods of a class went through, for the pass that collects the properties its
 * constructor initialises: it follows the same methods
 *
 * @internal
 */
final class AnalysedClosures
{
    /** @var array<non-empty-lowercase-string, Union> by the id of the closure */
    public array $types = [];
}
