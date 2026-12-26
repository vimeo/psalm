<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use Override;
use Psalm\Issue\PluginIssue;

final class TestPluginIssueWithItsOwnName extends PluginIssue
{
    /** @psalm-pure */
    #[Override]
    public static function getIssueType(): string
    {
        return 'ItsOwnName';
    }
}
