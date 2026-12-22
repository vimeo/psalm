<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Union;

use function preg_match;
use function strtolower;

use const ENT_IGNORE;
use const ENT_SUBSTITUTE;

/**
 * @internal
 */
final class HtmlSpecialCharsReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * The encodings htmlspecialchars() supports in which every byte is a character, so no sequence is invalid
     */
    private const SINGLE_BYTE_ENCODINGS = [
        'iso-8859-1' => true,
        'iso8859-1' => true,
        'iso-8859-5' => true,
        'iso8859-5' => true,
        'iso-8859-15' => true,
        'iso8859-15' => true,
        'cp866' => true,
        '866' => true,
        'ibm866' => true,
        'cp1251' => true,
        'windows-1251' => true,
        'win-1251' => true,
        'cp1252' => true,
        'windows-1252' => true,
        '1252' => true,
        'koi8-r' => true,
        'koi8-ru' => true,
        'koi8r' => true,
        'macroman' => true,
    ];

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
        $encoding_type = null;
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
            } elseif ($name === 'encoding' || ($name === null && $i === 2)) {
                $encoding_type = $node_type_provider->getType($call_arg->value);
            }
        }

        if ($string_type === null
            || !UnionTypeComparator::isContainedBy(
                $statements_source->getCodebase(),
                $string_type,
                Type::getNonEmptyString(),
            )
        ) {
            return Type::getString();
        }

        // ASCII is valid in every encoding htmlspecialchars() supports
        $is_ascii = true;
        foreach ($string_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TNumericString) {
                continue;
            }

            if (!$atomic instanceof TLiteralString || preg_match('/[^\x00-\x7F]/', $atomic->value) !== 0) {
                $is_ascii = false;
                break;
            }
        }

        if ($is_ascii) {
            return Type::getNonEmptyString();
        }

        $single_byte = $encoding_type !== null;
        foreach ($encoding_type?->getAtomicTypes() ?? [] as $atomic) {
            if (!$atomic instanceof TLiteralString || !isset(self::SINGLE_BYTE_ENCODINGS[strtolower($atomic->value)])) {
                $single_byte = false;
                break;
            }
        }

        if ($single_byte) {
            return Type::getNonEmptyString();
        }

        // an invalid code unit sequence makes the result '' without ENT_SUBSTITUTE, and with ENT_IGNORE too
        if ($has_flags) {
            $substitutes = $flags_type !== null;
            foreach ($flags_type?->getAtomicTypes() ?? [] as $atomic) {
                if (!$atomic instanceof TLiteralInt
                    || ($atomic->value & (ENT_SUBSTITUTE | ENT_IGNORE)) !== ENT_SUBSTITUTE
                ) {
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
