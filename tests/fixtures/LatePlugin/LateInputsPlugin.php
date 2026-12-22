<?php

declare(strict_types=1);

final class LateInputsPlugin implements Psalm\Plugin\PluginInputsInterface
{
    public function getInputs(?SimpleXMLElement $config = null): Psalm\Plugin\PluginInputs
    {
        return Psalm\Plugin\PluginInputs::only([]);
    }
}
