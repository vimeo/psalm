<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer\Client\Progress;

use LanguageServerProtocol\LogMessage;
use LanguageServerProtocol\MessageType;
use Override;
use Psalm\Internal\LanguageServer\ClientHandler;

/** @internal */
final class LegacyProgress extends AbstractProgress
{
    private string $title = '';

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ClientHandler $handler,
    ) {
    }

    #[Override]
    protected function notifyBegin(string $title, string $message): void
    {
        $this->title = $title;
        $this->notify($message);
    }

    #[Override]
    protected function notifyUpdate(string $message): void
    {
        $this->notify($message);
    }

    #[Override]
    protected function notifyEnd(string $message): void
    {
        $this->notify($message);
    }

    private function notify(string $message): void
    {
        $this->handler->notify('telemetry/event', new LogMessage(MessageType::INFO, "$this->title: $message"));
    }
}
