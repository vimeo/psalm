<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function preg_match;

use const ENT_SUBSTITUTE;

/**
 * @internal
 */
final class HtmlSpecialCharsReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['htmlspecialchars'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $node_type_provider = $statements_source->getNodeTypeProvider();

        $string_type = null;
        $flags_type = null;
        $has_flags = false;
        foreach ($event->getCallArgs() as $i => $call_arg) {
            if ($call_arg->unpack) {
                return Type::getString();
            }

            $name = $call_arg->name?->name;
            if ($name === 'string' || ($name === null && $i === 0)) {
                $string_type = $node_type_provider->getType($call_arg->value);
            } elseif ($name === 'flags' || ($name === null && $i === 1)) {
                $has_flags = true;
                $flags_type = $node_type_provider->getType($call_arg->value);
            }
        }

        if ($string_type === null || !$string_type->isNonEmptyString(true)) {
            return Type::getString();
        }

        // ASCII is valid in every encoding htmlspecialchars() supports
        $is_ascii = true;
        foreach ($string_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString || preg_match('/[^\x00-\x7F]/', $atomic->value) !== 0) {
                $is_ascii = false;
                break;
            }
        }

        if ($is_ascii) {
            return Type::getNonEmptyString();
        }

        // without ENT_SUBSTITUTE, an invalid code unit sequence makes the result ''
        if ($has_flags) {
            $substitutes = $flags_type !== null;
            foreach ($flags_type?->getAtomicTypes() ?? [] as $atomic) {
                if (!$atomic instanceof TLiteralInt || ($atomic->value & ENT_SUBSTITUTE) === 0) {
                    $substitutes = false;
                    break;
                }
            }
        } else {
            $substitutes = $statements_source->getCodebase()->analysis_php_version_id >= 8_01_00;
        }

        return $substitutes ? Type::getNonEmptyString() : Type::getString();
    }
}
