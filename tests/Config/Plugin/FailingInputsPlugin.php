<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use LogicException;
use Override;
use Psalm\Plugin\PluginInputs;
use Psalm\Plugin\PluginInputsInterface;
use SimpleXMLElement;

/** Fails if it is asked for its inputs */
final class FailingInputsPlugin implements PluginInputsInterface
{
    /** @psalm-pure */
    #[Override]
    public function getInputs(?SimpleXMLElement $config = null): PluginInputs
    {
        throw new LogicException('Asked');
    }
}
