<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer\Client\Progress;

use Override;
use Psalm\Internal\LanguageServer\ClientHandler;

/** @internal */
final class Progress extends AbstractProgress
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ClientHandler $handler,
        private readonly string $token,
    ) {
    }

    #[Override]
    protected function notifyBegin(string $title, string $message): void
    {
        $this->notify(['kind' => 'begin', 'title' => $title, 'message' => $message]);
    }

    #[Override]
    protected function notifyUpdate(string $message): void
    {
        $this->notify(['kind' => 'report', 'message' => $message]);
    }

    #[Override]
    protected function notifyEnd(string $message): void
    {
        $this->notify(['kind' => 'end', 'message' => $message]);
    }

    /**
     * @param array<string, string> $value
     */
    private function notify(array $value): void
    {
        $this->handler->notify('$/progress', ['token' => $this->token, 'value' => $value]);
    }
}
