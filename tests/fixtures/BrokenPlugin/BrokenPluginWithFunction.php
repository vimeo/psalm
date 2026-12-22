<?php

declare(strict_types=1);

function broken_plugin_helper(): void
{
}

throw new RuntimeException('An extension is missing');
