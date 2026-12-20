<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\YagniPreset;

return Architecture::define()
    ->withPresets(Preset::PSR4(), Preset::CODEQUALITY(), Preset::YAGNI())
    ->skip([
        __DIR__ . '/tests/fixtures',
        YagniPreset::EXTENDED_CLASS_MUST_BE_ABSTRACT_OR_INSTANTIATED => [
            /** make use of @api  */
            __DIR__ . '/src/Psalm/Type/Reconciler.php',
        ],
    ]);
