<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

use AdvancedJsonRpc\Message as MessageBody;
use Override;
use Stringable;

use function array_pop;
use function explode;
use function json_encode;
use function strlen;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
final class Message implements Stringable
{
    /**
     * @var string[]
     */
    public array $headers;

    /**
     * Parses a message
     */
    public static function parse(string $msg): Message
    {
        $obj = new self;
        $parts = explode("\r\n", $msg);
        $obj->body = MessageBody::parse(array_pop($parts));
        foreach ($parts as $line) {
            if ($line) {
                $pair = explode(': ', $line);
                if (isset($pair[1])) {
                    $obj->headers[$pair[0]] = $pair[1];
                }
            }
        }

        return $obj;
    }

    /**
     * @param string[] $headers
     * @psalm-mutation-free
     */
    public function __construct(public ?MessageBody $body = null, array $headers = [])
    {
        if (!isset($headers['Content-Type'])) {
            $headers['Content-Type'] = 'application/vscode-jsonrpc; charset=utf8';
        }
        $this->headers = $headers;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function __toString(): string
    {

        // a source file, and so the docblocks and snippets sent from it, may not be UTF-8
        $body = $this->body === null
            ? ''
            : json_encode($this->body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $contentLength = strlen($body);
        $this->headers['Content-Length'] = (string) $contentLength;
        $headers = '';
        foreach ($this->headers as $name => $value) {
            $headers .= "$name: $value\r\n";
        }

        return $headers . "\r\n" . $body;
    }
}
