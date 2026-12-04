<?php

declare(strict_types=1);

namespace Psalm\Tests\Taint;

use Override;

/**
 * The stubs of stubs/libraries for amphp/socket, which Psalm loads because the code below declares classes of the
 * package, as its sources do
 */
final class AmphpSocketLibraryStubsTest extends LibraryStubsTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected static function getLibraries(): string
    {
        return '<?php
            namespace Amp {
                interface Closable {}
            }

            namespace Amp\ByteStream {
                interface ReadableStream {}
                interface WritableStream {}
                interface ResourceStream {}
            }

            namespace Amp\Socket {
                interface Socket extends \Amp\ByteStream\ReadableStream, \Amp\ByteStream\WritableStream {}
                final class ResourceSocket implements Socket, \Amp\ByteStream\ResourceStream, \IteratorAggregate {
                    public function getIterator(): \Traversable { return new \ArrayIterator([]); }
                }
                interface UdpSocket extends \Amp\Closable {}
                final class ResourceUdpSocket implements UdpSocket, \Amp\ByteStream\ResourceStream {}
                final class InternetAddress {
                    public function toString(): string { return ""; }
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
            'reads' => [
                '<?php
                    function show(Amp\Socket\Socket $socket, Amp\Socket\ResourceSocket $resource): void {
                        echo (string) $socket->read();
                        echo (string) $resource->read();
                    }',
                [
                    'TaintedHtml on line 3',
                    'TaintedHtml on line 4',
                    'TaintedTextWithQuotes on line 3',
                    'TaintedTextWithQuotes on line 4',
                ],
            ],
            'datagrams' => [
                '<?php
                    function show(Amp\Socket\UdpSocket $socket, Amp\Socket\ResourceUdpSocket $resource): void {
                        echo $socket->receive()[1] ?? "";
                        echo $resource->receive()[1] ?? "";
                        echo $socket->receive()[0]?->toString() ?? "";
                    }',
                [
                    'TaintedHtml on line 3',
                    'TaintedHtml on line 4',
                    'TaintedTextWithQuotes on line 3',
                    'TaintedTextWithQuotes on line 4',
                ],
            ],
            'hashesComparedWithWhatIsRead' => [
                '<?php
                    function verify(Amp\Socket\Socket $socket, string $key): bool {
                        $packet = (string) $socket->read();
                        $mac = substr($packet, 0, 16);
                        return $mac !== substr(hash("sha256", $key . substr($packet, 16), true), 0, 16);
                    }
                    function verifySafely(Amp\Socket\Socket $socket, string $key): bool {
                        $packet = (string) $socket->read();
                        $mac = substr($packet, 0, 16);
                        return hash_equals(substr(hash("sha256", $key . substr($packet, 16), true), 0, 16), $mac);
                    }',
                [
                    'TaintedTimingComparison on line 5',
                ],
            ],
        ];
    }
}
