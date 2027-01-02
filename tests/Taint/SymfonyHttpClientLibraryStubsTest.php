<?php

declare(strict_types=1);

namespace Psalm\Tests\Taint;

use Override;
use Psalm\Config;
use Psalm\Tests\TestConfig;

/**
 * The stub of stubs/libraries for symfony/http-client-contracts, which Psalm loads because the code below declares
 * interfaces of the package, as its sources do
 */
final class SymfonyHttpClientLibraryStubsTest extends LibraryStubsTestCase
{
    #[Override]
    protected function makeConfig(): Config
    {
        return TestConfig::loadFromXML(
            __DIR__ . '/../fixtures/SymfonyHttpClient',
            '<?xml version="1.0"?>
            <psalm errorLevel="1">
                <projectFiles>
                    <directory name="../../../src" />
                </projectFiles>
            </psalm>',
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected static function getLibraries(): string
    {
        return '<?php
            namespace Symfony\Contracts\HttpClient {
                interface HttpClientInterface {
                    public function request(string $method, string $url, array $options = []): ResponseInterface;
                    public function withOptions(array $options): static;

                    /**
                     * @param ResponseInterface|iterable<array-key, ResponseInterface> $responses
                     */
                    public function stream(
                        ResponseInterface|iterable $responses,
                        ?float $timeout = null,
                    ): ResponseStreamInterface;
                }

                interface ResponseInterface {
                    public function getStatusCode(): int;
                    public function getHeaders(bool $throw = true): array;
                    public function getContent(bool $throw = true): string;
                    public function toArray(bool $throw = true): array;
                    public function getInfo(?string $type = null): mixed;
                }

                interface ChunkInterface {
                    public function isLast(): bool;
                    public function getInformationalStatus(): ?array;
                    public function getContent(): string;
                    public function getOffset(): int;
                }

                interface ResponseStreamInterface extends \Iterator {
                    public function key(): ResponseInterface;
                    public function current(): ChunkInterface;
                }
            }

            namespace Symfony\Component\HttpClient {
                use Symfony\Component\HttpClient\Response\MockResponse;
                use Symfony\Contracts\HttpClient\HttpClientInterface;
                use Symfony\Contracts\HttpClient\ResponseInterface;
                use Symfony\Contracts\HttpClient\ResponseStreamInterface;

                final class MockHttpClient implements HttpClientInterface {
                    public function request(string $method, string $url, array $options = []): ResponseInterface {
                        return new MockResponse();
                    }

                    public function withOptions(array $options): static {
                        return clone $this;
                    }

                    public function stream(
                        ResponseInterface|iterable $responses,
                        ?float $timeout = null,
                    ): ResponseStreamInterface {
                        throw new \BadMethodCallException();
                    }
                }
            }

            namespace Symfony\Component\HttpClient\Response {
                final class MockResponse implements \Symfony\Contracts\HttpClient\ResponseInterface {
                    public function __construct(private string $body = "") {}
                    public function getStatusCode(): int {
                        return 200;
                    }
                    public function getHeaders(bool $throw = true): array {
                        return [];
                    }
                    public function getContent(bool $throw = true): string {
                        return $this->body;
                    }
                    public function toArray(bool $throw = true): array {
                        return [];
                    }
                    public function getInfo(?string $type = null): mixed {
                        return null;
                    }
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
            'requestUrl' => [
                '<?php
                    use Symfony\Contracts\HttpClient\HttpClientInterface;

                    function fetch(HttpClientInterface $client): void {
                        $client->request("GET", (string) $_GET["url"]);
                        $client->request("GET", "https://example.com/" . rawurlencode((string) $_GET["id"]));
                        $client->request("GET", "https://example.com", ["query" => ["q" => (string) $_GET["q"]]]);
                    }',
                [
                    'TaintedSSRF on line 5',
                ],
            ],
            'requestBaseUri' => [
                '<?php
                    use Symfony\Contracts\HttpClient\HttpClientInterface;

                    function fetch(HttpClientInterface $client): void {
                        $url = (string) $_GET["url"];
                        $client->request("GET", "path", ["base_uri" => $url]);
                        $client->request("GET", "path", ["base_uri" => "https://example.com", "timeout" => $url]);
                    }',
                [
                    'TaintedSSRF on line 6',
                ],
            ],
            'requestBaseUriImplementation' => [
                '<?php
                    use Symfony\Component\HttpClient\MockHttpClient;

                    function fetch(MockHttpClient $client): void {
                        $url = (string) $_GET["url"];
                        $options = ["base_uri" => $url];
                        $client->request("GET", "path", $options);
                        $client->request(method: "GET", url: "path", options: ["base_uri" => $url]);
                        $client->request("GET", "path", ["timeout" => $url]);
                    }',
                [
                    'TaintedSSRF on line 7',
                    'TaintedSSRF on line 8',
                ],
            ],
            'withOptionsBaseUri' => [
                '<?php
                    use Symfony\Contracts\HttpClient\HttpClientInterface;

                    function configure(HttpClientInterface $client): void {
                        $url = (string) $_GET["url"];
                        $client->withOptions(["base_uri" => $url]);
                        $client->withOptions(["base_uri" => "https://example.com", "timeout" => $url]);
                    }',
                [
                    'TaintedSSRF on line 6',
                ],
            ],
            'withOptionsBaseUriImplementation' => [
                '<?php
                    use Symfony\Component\HttpClient\MockHttpClient;

                    function configure(MockHttpClient $client): void {
                        $url = (string) $_GET["url"];
                        $options = ["base_uri" => $url];
                        $client->withOptions($options);
                        $client->withOptions(options: ["base_uri" => $url]);
                        $client->withOptions(["timeout" => $url]);
                    }',
                [
                    'TaintedSSRF on line 7',
                    'TaintedSSRF on line 8',
                ],
            ],
            'response' => [
                '<?php
                    use Symfony\Contracts\HttpClient\HttpClientInterface;

                    function fetch(HttpClientInterface $client): void {
                        $response = $client->request("GET", "https://example.com");
                        echo $response->getContent();
                        echo (string) ($response->toArray()["name"] ?? "");
                        echo $response->getHeaders()["location"][0] ?? "";
                        echo (string) $response->getInfo("redirect_url");
                        echo $response->getStatusCode();
                    }',
                [
                    'TaintedHtml on line 6',
                    'TaintedHtml on line 7',
                    'TaintedHtml on line 8',
                    'TaintedHtml on line 9',
                    'TaintedTextWithQuotes on line 6',
                    'TaintedTextWithQuotes on line 7',
                    'TaintedTextWithQuotes on line 8',
                    'TaintedTextWithQuotes on line 9',
                ],
            ],
            'responseImplementation' => [
                '<?php
                    echo (new Symfony\Component\HttpClient\Response\MockResponse())->getContent();',
                [
                    'TaintedHtml on line 2',
                    'TaintedTextWithQuotes on line 2',
                ],
            ],
            'streamedChunks' => [
                '<?php
                    use Symfony\Contracts\HttpClient\HttpClientInterface;

                    function fetch(HttpClientInterface $client): void {
                        $response = $client->request("GET", "https://example.com");
                        foreach ($client->stream($response) as $chunk) {
                            echo $chunk->getContent();
                            echo $chunk->getOffset();
                        }
                    }',
                [
                    'TaintedHtml on line 7',
                    'TaintedTextWithQuotes on line 7',
                ],
            ],
        ];
    }
}
