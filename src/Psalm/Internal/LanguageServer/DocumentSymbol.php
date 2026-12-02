<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

use LanguageServerProtocol\Range;

/**
 * A symbol of a document, with the symbols declared in it, for clients that support hierarchical document symbols
 *
 * @internal
 * @psalm-immutable
 */
final class DocumentSymbol
{
    // The symbol kinds of the protocol. LanguageServerProtocol\SymbolKind lacks enum members, and its NAMESPACE
    // constant is deprecated since PHP 8.6.
    public const KIND_CLASS = 5;
    public const KIND_METHOD = 6;
    public const KIND_PROPERTY = 7;
    public const KIND_CONSTRUCTOR = 9;
    public const KIND_ENUM = 10;
    public const KIND_INTERFACE = 11;
    public const KIND_FUNCTION = 12;
    public const KIND_CONSTANT = 14;
    public const KIND_ENUM_MEMBER = 22;

    /**
     * @param self::KIND_* $kind
     * @param Range $range the whole declaration
     * @param Range $selectionRange the name, revealed when the symbol is selected
     * @param list<DocumentSymbol> $children
     * @psalm-mutation-free
     */
    public function __construct(
        public string $name,
        public int $kind,
        public Range $range,
        public Range $selectionRange,
        public array $children = [],
    ) {
    }
}
