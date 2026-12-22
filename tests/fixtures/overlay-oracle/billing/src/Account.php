<?php

declare(strict_types=1);

namespace Billing;

use Vendor\Gateway;

final class Account
{
    /** @var list<string> */
    private array $log = [];

    public function charge(Gateway $gateway, int $cents): int
    {
        $this->audit('charge');

        return $cents + $gateway->fee();
    }

    /** @return list<string> */
    public function log(): array
    {
        return $this->log;
    }

    private function audit(string $entry): void
    {
        $this->log[] = $entry;
    }
}
