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
    /**
     * The kind of an enum case, missing from LanguageServerProtocol\SymbolKind
     */
    public const KIND_ENUM_MEMBER = 22;

    /**
     * @param int $kind a LanguageServerProtocol\SymbolKind constant, or KIND_ENUM_MEMBER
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
