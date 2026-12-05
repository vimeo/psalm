<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function in_array;
use function strtolower;

/**
 * Before PHP 8.0, hash() and hash_hmac() return false only for an algorithm they don't support.
 *
 * @internal
 */
final class HashReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    private const CRYPTOGRAPHIC_ALGORITHMS = [
        'md2', 'md4', 'md5', 'sha1', 'sha224', 'sha256', 'sha384', 'sha512',
        'ripemd128', 'ripemd160', 'ripemd256', 'ripemd320', 'whirlpool',
        'tiger128,3', 'tiger160,3', 'tiger192,3', 'tiger128,4', 'tiger160,4', 'tiger192,4',
        'snefru', 'snefru256', 'gost', 'gost-crypto',
        'haval128,3', 'haval160,3', 'haval192,3', 'haval224,3', 'haval256,3',
        'haval128,4', 'haval160,4', 'haval192,4', 'haval224,4', 'haval256,4',
        'haval128,5', 'haval160,5', 'haval192,5', 'haval224,5', 'haval256,5',
    ];

    private const CRYPTOGRAPHIC_ALGORITHMS_SINCE_71 = [
        'sha512/224', 'sha512/256', 'sha3-224', 'sha3-256', 'sha3-384', 'sha3-512',
    ];

    private const NON_CRYPTOGRAPHIC_ALGORITHMS = [
        'adler32', 'crc32', 'crc32b', 'fnv132', 'fnv1a32', 'fnv164', 'fnv1a64', 'joaat',
    ];

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['hash', 'hash_hmac'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $analysis_php_version_id = $event->getStatementsSource()->getCodebase()->analysis_php_version_id;
        $call_args = $event->getCallArgs();

        if ($analysis_php_version_id >= 8_00_00
            || !isset($call_args[0])
            || $call_args[0]->name !== null
            || $call_args[0]->unpack
        ) {
            return null;
        }

        $algo_type = $event->getStatementsSource()->getNodeTypeProvider()->getType($call_args[0]->value);

        if ($algo_type === null) {
            return null;
        }

        foreach ($algo_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString
                || !self::isSupported(
                    strtolower($atomic_type->value),
                    $event->getFunctionId() === 'hash' || $analysis_php_version_id < 7_02_00,
                    $analysis_php_version_id,
                )
            ) {
                return null;
            }
        }

        return Type::getNonEmptyString();
    }

    /**
     * @psalm-pure
     */
    private static function isSupported(string $algo, bool $allow_non_cryptographic, int $php_version_id): bool
    {
        return in_array($algo, self::CRYPTOGRAPHIC_ALGORITHMS, true)
            || ($php_version_id >= 7_01_00 && in_array($algo, self::CRYPTOGRAPHIC_ALGORITHMS_SINCE_71, true))
            || ($allow_non_cryptographic && in_array($algo, self::NON_CRYPTOGRAPHIC_ALGORITHMS, true))
            || ($allow_non_cryptographic && $php_version_id >= 7_04_00 && $algo === 'crc32c');
    }
}
