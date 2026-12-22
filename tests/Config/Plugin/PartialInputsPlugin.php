<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use Override;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\PluginInputs;
use Psalm\Plugin\PluginInputsInterface;
use Psalm\PluginRegistrationSocket;
use SimpleXMLElement;

/** Reads files it cannot name */
final class PartialInputsPlugin implements PluginEntryPointInterface, PluginInputsInterface
{
    /** @psalm-mutation-free */
    #[Override]
    public function __invoke(PluginRegistrationSocket $registration, ?SimpleXMLElement $config = null): void
    {
    }

    /** @psalm-pure */
    #[Override]
    public function getInputs(?SimpleXMLElement $config = null): PluginInputs
    {
        return PluginInputs::atLeast(['config']);
    }
}
