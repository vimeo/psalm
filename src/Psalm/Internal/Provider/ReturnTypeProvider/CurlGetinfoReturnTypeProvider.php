<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

/**
 * The values of the options are written here because Psalm can run without the curl extension
 *
 * @internal
 */
final class CurlGetinfoReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    private const HEADER_OUT = 2;
    private const EFFECTIVE_URL = 0x100001;
    private const PRIVATE = 0x100015;
    private const PRIMARY_IP = 0x100020;
    private const LOCAL_IP = 0x100029;
    private const EFFECTIVE_METHOD = 0x10003A;
    private const CERTINFO = 0x400022;

    /** The bits of an option that hold the type of its value */
    private const TYPE_MASK = 0xF00000;
    private const TYPE_STRING = 0x100000;
    private const TYPE_LONG = 0x200000;
    private const TYPE_DOUBLE = 0x300000;
    private const TYPE_SLIST = 0x400000;
    private const TYPE_OFF_T = 0x600000;

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['curl_getinfo'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        if (!isset($call_args[1])) {
            return null;
        }

        $source = $event->getStatementsSource();
        $option_type = $source->getNodeTypeProvider()->getType($call_args[1]->value);
        if (!$option_type || !$option_type->allIntLiterals()) {
            return null;
        }

        $ignore_falsable_issues = $source->getCodebase()->config->ignore_internal_falsable_issues;

        $return_type = null;
        $reports_false = false;
        foreach ($option_type->getLiteralInts() as $option) {
            $type = self::getOptionType($option->value, $ignore_falsable_issues);
            if (!$type) {
                return null;
            }

            $reports_false = $reports_false || ($type->isFalsable() && ($type->flags & Union::IGNORE_FALSABLE_ISSUES) === 0);
            $return_type = Type::combineUnionTypes($type, $return_type);
        }

        // The combined type ignores false as soon as one of the options does
        return $reports_false ? $return_type?->setProperties(['ignore_falsable_issues' => false]) : $return_type;
    }

    /**
     * @psalm-pure
     */
    private static function getOptionType(int $option, bool $ignore_falsable_issues): ?Union
    {
        $string = new Union([new TString()]);

        return match ($option) {
            // What CURLOPT_PRIVATE was given
            self::PRIVATE => null,
            self::PRIMARY_IP, self::LOCAL_IP, self::EFFECTIVE_METHOD => $string,
            // false only for a URL that curl cannot parse
            self::EFFECTIVE_URL => self::getStringOrFalse(true),
            self::HEADER_OUT => self::getStringOrFalse($ignore_falsable_issues),
            self::CERTINFO => Type::getList(new Union([new TArray([$string, $string])])),
            default => match ($option & self::TYPE_MASK) {
                self::TYPE_STRING => self::getStringOrFalse($ignore_falsable_issues),
                self::TYPE_LONG, self::TYPE_OFF_T => Type::getInt(),
                self::TYPE_DOUBLE => Type::getFloat(),
                self::TYPE_SLIST => Type::getList($string),
                default => null,
            },
        };
    }

    /**
     * @psalm-pure
     */
    private static function getStringOrFalse(bool $ignore_falsable_issues): Union
    {
        return new Union([new TString(), new TFalse()], ['ignore_falsable_issues' => $ignore_falsable_issues]);
    }
}
