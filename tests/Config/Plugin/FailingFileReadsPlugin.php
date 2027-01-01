<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use LogicException;
use Override;
use Psalm\Plugin\PluginFileReads;
use Psalm\Plugin\PluginFileReadsInterface;
use SimpleXMLElement;

/** Fails if it is asked which files it reads */
final class FailingFileReadsPlugin implements PluginFileReadsInterface
{
    /** @psalm-pure */
    #[Override]
    public function getFileReads(?SimpleXMLElement $config = null): PluginFileReads
    {
        throw new LogicException('Asked');
    }
}
