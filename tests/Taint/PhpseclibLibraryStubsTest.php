<?php

declare(strict_types=1);

namespace Psalm\Tests\Taint;

use Override;

/**
 * The stubs of stubs/libraries for phpseclib/phpseclib (with those of amphp/socket), which Psalm loads because the code
 * below declares classes of the packages, as their sources do
 */
final class PhpseclibLibraryStubsTest extends LibraryStubsTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected static function getLibraries(): string
    {
        return '<?php
            namespace phpseclib3\Math {
                class BigInteger implements \JsonSerializable {
                    public function __construct(string|int $x = 0, int $base = 10) {}
                    public function jsonSerialize(): mixed { return null; }
                }
            }

            namespace Amp\ByteStream {
                interface ReadableStream {}
                interface WritableStream {}
            }

            namespace Amp\Socket {
                interface Socket extends \Amp\ByteStream\ReadableStream, \Amp\ByteStream\WritableStream {}
            }

            namespace phpseclib4\Math {
                class BigInteger implements \JsonSerializable {
                    public function __construct(string|int $x = 0, int $base = 10) {}
                    public function jsonSerialize(): mixed { return null; }
                }
            }';
    }

    /**
     * @return array<string, array{string, list<string>}>
     * @psalm-pure
     */
    #[Override]
    public static function providerTaints(): array
    {
        return [
            'sharedSecrets' => [
                '<?php
                    use phpseclib3\Math\BigInteger;

                    function verify(BigInteger $g_b, BigInteger $p, string $msg_key, string $data): bool {
                        $a = BigInteger::randomRange(new BigInteger(2), $p);
                        $key = $g_b->powMod($a, $p)->toBytes();
                        return $msg_key !== substr(hash("sha256", $key . $data, true), 8, 16);
                    }
                    function verifySafely(BigInteger $g_b, BigInteger $p, string $msg_key, string $data): bool {
                        $a = BigInteger::randomRange(new BigInteger(2), $p);
                        $key = $g_b->powMod($a, $p)->toBytes();
                        return hash_equals(substr(hash("sha256", $key . $data, true), 8, 16), $msg_key);
                    }
                    function isKnown(BigInteger $g, BigInteger $p, string $g_a): bool {
                        return $g->powMod(new BigInteger(5), $p)->toBytes() === $g_a;
                    }',
                [
                    'TaintedTimingComparison on line 7',
                ],
            ],
            'sharedSecretsComparedWithWhatASocketReads' => [
                '<?php
                    use phpseclib3\Math\BigInteger;

                    function verify(Amp\Socket\Socket $socket, BigInteger $g_b, BigInteger $p): bool {
                        $packet = (string) $socket->read();
                        $key = $g_b->powMod(BigInteger::randomRange(new BigInteger(2), $p), $p)->toBytes();
                        return substr($packet, 0, 16) !== substr(hash("sha256", $key . substr($packet, 16), true), 8, 16);
                    }',
                [
                    'TaintedTimingComparison on line 7',
                ],
            ],
            'phpseclib4' => [
                '<?php
                    use phpseclib4\Math\BigInteger;

                    function verify(BigInteger $p, string $given): bool {
                        return BigInteger::random(256)->toHex() === $given;
                    }',
                [
                    'TaintedTimingComparison on line 5',
                ],
            ],
        ];
    }
}
