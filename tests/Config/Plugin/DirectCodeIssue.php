<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use Psalm\Issue\CodeIssue;

/**
 * An issue of a plugin that extends CodeIssue rather than PluginIssue
 */
final class DirectCodeIssue extends CodeIssue
{
}
