<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

use AdvancedJsonRpc\Message as MessageBody;
use Amp\ByteStream\ReadableResourceStream;
use Exception;
use Revolt\EventLoop;

use function explode;
use function str_ends_with;
use function strlen;
use function substr;
use function trim;

/**
 * Source: https://github.com/felixfbecker/php-language-server/tree/master/src/ProtocolStreamReader.php
 *
 * @internal
 */
final class ProtocolStreamReader implements ProtocolReader
{
    use EmitterTrait;

    private const PARSE_HEADERS = 1;
    private const PARSE_BODY = 2;

    private int $parsing_mode = self::PARSE_HEADERS;
    private string $buffer = '';
    /** @var string[] */
    private array $headers = [];
    private ?int $content_length = null;

    /**
     * @param resource $input
     */
    public function __construct($input)
    {
        $input = new ReadableResourceStream($input);
        $input->reference();
        EventLoop::queue(
            function () use ($input): void {
                while (($chunk = $input->read()) !== null) {
                    $this->readMessages($chunk);
                }

                $this->emit('close');
                $input->close();
            },
        );
    }

    private function readMessages(string $buffer): void
    {
        $i = 0;
        while (($buffer[$i] ?? '') !== '') {
            $this->buffer .= $buffer[$i++];
            switch ($this->parsing_mode) {
                case self::PARSE_HEADERS:
                    if ($this->buffer === "\r\n") {
                        $this->parsing_mode = self::PARSE_BODY;
                        $this->content_length = (int) ($this->headers['Content-Length'] ?? 0);
                        $this->buffer = '';
                    } elseif (str_ends_with($this->buffer, "\r\n")) {
                        $parts = explode(':', $this->buffer);
                        if (isset($parts[1])) {
                            $this->headers[$parts[0]] = trim($parts[1]);
                        }
                        $this->buffer = '';
                    }
                    break;
                case self::PARSE_BODY:
                    // the body is often a whole document: take all of it that this chunk holds at once
                    $missing = (int) $this->content_length - strlen($this->buffer);
                    if ($missing > 0) {
                        $this->buffer .= substr($buffer, $i, $missing);
                        $i += $missing;
                    }
                    if (strlen($this->buffer) === $this->content_length) {
                        // MessageBody::parse can throw an Error, maybe log an error?
                        try {
                            $msg = new Message(MessageBody::parse($this->buffer), $this->headers);
                        } catch (Exception) {
                            $msg = null;
                        }
                        if ($msg) {
                            $this->emit('message', [$msg]);
                        }
                        $this->parsing_mode = self::PARSE_HEADERS;
                        $this->headers = [];
                        $this->buffer = '';
                    }
                    break;
            }
        }
    }
}
