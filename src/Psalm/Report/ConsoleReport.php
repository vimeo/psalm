<?php

declare(strict_types=1);

namespace Psalm\Report;

use Psalm\Internal\Report\ConsoleIssueFormatter;
use Psalm\Report;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class ConsoleReport extends Report
{
    use ConsoleIssueFormatter;
}
