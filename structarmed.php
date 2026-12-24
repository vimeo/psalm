<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\PerPreset;
use Boundwize\StructArmed\Preset\Presets\Psr1Preset;
use Boundwize\StructArmed\Preset\Presets\YagniPreset;

return Architecture::define()
    ->withPresets(Preset::PER(), Preset::CODEQUALITY(), Preset::YAGNI())
    ->skip([
        __DIR__ . '/tests/fixtures',
        YagniPreset::EXTENDED_CLASS_MUST_BE_ABSTRACT_OR_INSTANTIATED => [
            /** make use of @api  */
            __DIR__ . '/src/Psalm/Type/Reconciler.php',
        ],
        Psr1Preset::FILES_SHOULD_DECLARE_SYMBOLS_OR_SIDE_EFFECTS,
        Psr1Preset::METHODS_MUST_BE_CAMEL_CASE,
        PerPreset::ENUM_CASES_MUST_BE_PASCAL_CASE => [
            __DIR__ . '/src/Psalm/Progress/Phase.php',
            __DIR__ . '/src/Psalm/Storage/NamedArguments.php',
        ],
    ]);
