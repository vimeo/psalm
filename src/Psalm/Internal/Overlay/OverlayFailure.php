<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use RuntimeException;

/**
 * A request that has no answer, with the kind the protocol names
 *
 * @internal
 */
final class OverlayFailure extends RuntimeException
{
    public const INVALID_REQUEST = 'invalid_request';
    public const INVALID_OVERLAY = 'invalid_overlay';
    public const UNSUPPORTED = 'unsupported';
    public const REFERENCES_NOT_RECORDED = 'references_not_recorded';
    public const REFERENCES_STALE = 'references_stale';
    public const PROJECT_CHANGED = 'project_changed';
    public const WORKER_FAILED = 'worker_failed';
    public const TIMEOUT = 'timeout';
    public const CANCELLED = 'cancelled';
    public const CONFIG = 'config';

    /** Every kind, for the one that arrives as a string in the answer of another process */
    public const KINDS = [
        self::INVALID_REQUEST,
        self::INVALID_OVERLAY,
        self::UNSUPPORTED,
        self::REFERENCES_NOT_RECORDED,
        self::REFERENCES_STALE,
        self::PROJECT_CHANGED,
        self::WORKER_FAILED,
        self::TIMEOUT,
        self::CANCELLED,
        self::CONFIG,
    ];

    /**
     * @param value-of<self::KINDS> $kind
     * @psalm-capabilities read-props
     */
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }

    /**
     * @psalm-pure
     */
    public static function staleReferences(string $reason): self
    {
        return new self(
            self::REFERENCES_STALE,
            'The reference index is out of date (' . $reason . '): run `psalm --record-references` again',
        );
    }
}
