<?php

declare(strict_types=1);

namespace Billing\Plugin;

use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use SimpleXMLElement;

final class Plugin implements PluginEntryPointInterface
{
    public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
    {
        require_once __DIR__ . '/UnauditedChange.php';
        $registration->registerHooksFromClass(UnauditedChange::class);
        $registration->addStubFile(__DIR__ . '/../stubs/gateway.phpstub');
    }
}
