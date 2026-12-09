<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer\Server;

use LanguageServerProtocol\CodeAction;
use LanguageServerProtocol\CodeActionContext;
use LanguageServerProtocol\CodeActionKind;
use LanguageServerProtocol\CompletionList;
use LanguageServerProtocol\Hover;
use LanguageServerProtocol\Location;
use LanguageServerProtocol\Position;
use LanguageServerProtocol\Range;
use LanguageServerProtocol\SignatureHelp;
use LanguageServerProtocol\SymbolInformation;
use LanguageServerProtocol\TextDocumentContentChangeEvent;
use LanguageServerProtocol\TextDocumentIdentifier;
use LanguageServerProtocol\TextDocumentItem;
use LanguageServerProtocol\TextEdit;
use LanguageServerProtocol\VersionedTextDocumentIdentifier;
use LanguageServerProtocol\WorkspaceEdit;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Exception\UnanalyzedFileException;
use Psalm\Internal\LanguageServer\DocumentSymbol;
use Psalm\Internal\LanguageServer\LanguageServer;
use Psalm\Storage\ClassLikeStorage;
use UnexpectedValueException;

use function array_filter;
use function array_values;
use function count;
use function in_array;
use function preg_match;
use function str_contains;
use function usort;

/**
 * Provides method handlers for all textDocument/* methods
 *
 * @internal
 */
final class TextDocument
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        protected LanguageServer $server,
        protected Codebase $codebase,
    ) {
    }

    /**
     * The document open notification is sent from the client to the server to signal newly opened text documents. The
     * document’s content is now managed by the client and the server must not try to read the document’s content using
     * the document’s Uri. Open in this sense means it is managed by the client. It doesn’t necessarily mean that its
     * content is presented in an editor. An open notification must not be sent more than once without a corresponding
     * close notification send before. This means open and close notification must be balanced and the max open count
     * for a particular textDocument is one. Note that a server’s ability to fulfill requests is independent of whether
     * a text document is open or closed.
     *
     * @param TextDocumentItem $textDocument the document that was opened
     */
    public function didOpen(TextDocumentItem $textDocument): void
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return;
        }

        $this->server->logDebug(
            'textDocument/didOpen',
            ['version' => $textDocument->version, 'uri' => $textDocument->uri],
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        $this->codebase->removeTemporaryFileChanges($file_path);
        $this->codebase->file_provider->openFile($file_path);
        $this->codebase->file_provider->setOpenContents($file_path, $textDocument->text);

        $this->server->queueOpenFileAnalysis($file_path, $textDocument->uri, $textDocument->version);
    }

    /**
     * The document save notification is sent from the client to the server when the document was saved in the client
     *
     * @param TextDocumentIdentifier $textDocument the document that was opened
     * @param string|null $text Optional the content when saved. Depends on the includeText value
     *                          when the save notification was requested.
     */
    public function didSave(TextDocumentIdentifier $textDocument, ?string $text = null): void
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return;
        }

        $this->server->logDebug(
            'textDocument/didSave',
            ['uri' => (array) $textDocument],
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        // reopen file
        $this->codebase->removeTemporaryFileChanges($file_path);
        $this->codebase->file_provider->setOpenContents($file_path, $text);

        $this->server->queueSaveFileAnalysis($file_path, $textDocument->uri);
    }

    /**
     * The document change notification is sent from the client to the server to signal changes to a text document.
     *
     * @param VersionedTextDocumentIdentifier $textDocument the document that was changed
     * @param TextDocumentContentChangeEvent[] $contentChanges
     */
    public function didChange(VersionedTextDocumentIdentifier $textDocument, array $contentChanges): void
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return;
        }

        $this->server->logDebug(
            'textDocument/didChange',
            ['version' => $textDocument->version, 'uri' => $textDocument->uri],
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        if (count($contentChanges) === 1 && isset($contentChanges[0]) && $contentChanges[0]->range === null) {
            $new_content = $contentChanges[0]->text;
        } else {
            throw new UnexpectedValueException('Not expecting partial diff');
        }

        $this->server->changeDocument($file_path, $textDocument->uri, $new_content, $textDocument->version);
    }

    /**
     * The document close notification is sent from the client to the server when the document got closed in the client.
     * The document’s master now exists where the document’s Uri points to (e.g. if the document’s Uri is a file Uri the
     * master now exists on disk). As with the open notification the close notification is about managing the document’s
     * content. Receiving a close notification doesn’t mean that the document was open in an editor before. A close
     * notification requires a previous open notification to be sent. Note that a server’s ability to fulfill requests
     * is independent of whether a text document is open or closed.
     *
     * @param TextDocumentIdentifier $textDocument The document that was closed
     */
    public function didClose(TextDocumentIdentifier $textDocument): void
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return;
        }

        $this->server->logDebug(
            'textDocument/didClose',
            ['uri' => $textDocument->uri],
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        $this->codebase->file_provider->closeFile($file_path);
        $this->codebase->analyzer->forgetAnalysisOfFile($this->codebase->file_reference_provider, $file_path);
        $this->server->cancelPendingAnalysis($file_path);
        $this->server->client->textDocument->publishDiagnostics($textDocument->uri, []);
    }

    /**
     * The goto definition request is sent from the client to the server to resolve the definition location of a symbol
     * at a given text document position.
     *
     * @param TextDocumentIdentifier $textDocument The text document
     * @param Position $position The position inside the text document
     */
    public function definition(TextDocumentIdentifier $textDocument, Position $position): ?Location
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return null;
        }

        if (!$this->server->client->clientConfiguration->provideDefinition) {
            return null;
        }

        $this->server->logDebug(
            'textDocument/definition',
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        //This currently doesnt work right with out of project files
        if (!$this->codebase->config->isInProjectDirs($file_path)) {
            return null;
        }

        return $this->server->withAnalysisOf($file_path, function () use ($file_path, $position): ?Location {
            try {
                $reference = $this->codebase->getReferenceAtPositionAsReference($file_path, $position);
            } catch (UnanalyzedFileException $e) {
                $this->server->logThrowable($e);
                return null;
            }

            if ($reference === null) {
                return null;
            }


            $code_location = $this->codebase->getSymbolLocationByReference($reference);

            if (!$code_location) {
                return null;
            }

            return new Location(
                $this->server->pathToUri($code_location->file_path),
                new Range(
                    new Position($code_location->getLineNumber() - 1, $code_location->getColumn() - 1),
                    new Position($code_location->getEndLineNumber() - 1, $code_location->getEndColumn() - 1),
                ),
            );
        });
    }

    /**
     * The hover request is sent from the client to the server to request
     * hover information at a given text document position.
     *
     * @param TextDocumentIdentifier $textDocument The text document
     * @param Position $position The position inside the text document
     */
    public function hover(TextDocumentIdentifier $textDocument, Position $position): ?Hover
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return null;
        }

        if (!$this->server->client->clientConfiguration->provideHover) {
            return null;
        }

        $this->server->logDebug(
            'textDocument/hover',
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        //This currently doesnt work right with out of project files
        if (!$this->codebase->config->isInProjectDirs($file_path)) {
            return null;
        }

        return $this->server->withAnalysisOf($file_path, function () use ($file_path, $position): ?Hover {
            try {
                $reference = $this->codebase->getReferenceAtPositionAsReference($file_path, $position);
            } catch (UnanalyzedFileException $e) {
                $this->server->logThrowable($e);
                return null;
            }

            if ($reference === null) {
                return null;
            }

            try {
                $markup = $this->codebase->getMarkupContentForSymbolByReference($reference);
            } catch (UnexpectedValueException $e) {
                $this->server->logThrowable($e);
                return null;
            }

            if ($markup === null) {
                return null;
            }

            return new Hover($markup, $reference->range);
        });
    }

    /**
     * The Completion request is sent from the client to the server to compute completion items at a given cursor
     * position. Completion items are presented in the IntelliSense user interface. If computing full completion items
     * is expensive, servers can additionally provide a handler for the completion item resolve request
     * ('completionItem/resolve'). This request is sent when a completion item is selected in the user interface. A
     * typically use case is for example: the 'textDocument/completion' request doesn't fill in the documentation
     * property for returned completion items since it is expensive to compute. When the item is selected in the user
     * interface then a 'completionItem/resolve' request is sent with the selected completion item as a param. The
     * returned completion item should have the documentation property filled in.
     *
     * @param TextDocumentIdentifier $textDocument The text document
     * @param Position $position The position
     */
    public function completion(TextDocumentIdentifier $textDocument, Position $position): ?CompletionList
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return null;
        }

        if (!$this->server->client->clientConfiguration->provideCompletion) {
            return null;
        }

        $this->server->logDebug(
            'textDocument/completion',
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        //This currently doesnt work right with out of project files
        if (!$this->codebase->config->isInProjectDirs($file_path)) {
            return null;
        }

        return $this->server->withAnalysisOf($file_path, function () use ($file_path, $position): ?CompletionList {
            try {
                $completion_data = $this->codebase->getCompletionDataAtPosition($file_path, $position);
                if ($completion_data) {
                    [$recent_type, $gap, $offset] = $completion_data;

                    if ($gap === '->' || $gap === '::') {
                        $snippetSupport = $this->server->clientCapabilities
                            ->textDocument->completion->completionItem->snippetSupport ?? false;
                        $completion_items =
                            $this->codebase->getCompletionItemsForClassishThing($recent_type, $gap, $snippetSupport);
                    } elseif ($gap === '[') {
                        $completion_items = $this->codebase->getCompletionItemsForArrayKeys($recent_type);
                    } else {
                        $completion_items = $this->codebase->getCompletionItemsForPartialSymbol(
                            $recent_type,
                            $offset,
                            $file_path,
                        );
                    }
                    return new CompletionList($completion_items, false);
                }
            } catch (UnanalyzedFileException|TypeParseTreeException $e) {
                $this->server->logThrowable($e);
                return null;
            }

            try {
                $type_context = $this->codebase->getTypeContextAtPosition($file_path, $position);
                if ($type_context) {
                    $completion_items = $this->codebase->getCompletionItemsForType($type_context);
                    return new CompletionList($completion_items, false);
                }
            } catch (UnexpectedValueException|TypeParseTreeException $e) {
                $this->server->logThrowable($e);
                return null;
            }

            $this->server->logError('completion not found at ' . $position->line . ':' . $position->character);
            return null;
        });
    }

    /**
     * The signature help request is sent from the client to the server to request signature
     * information at a given cursor position.
     */
    public function signatureHelp(TextDocumentIdentifier $textDocument, Position $position): ?SignatureHelp
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return null;
        }

        if (!$this->server->client->clientConfiguration->provideSignatureHelp) {
            return null;
        }

        $this->server->logDebug(
            'textDocument/signatureHelp',
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        //This currently doesnt work right with out of project files
        if (!$this->codebase->config->isInProjectDirs($file_path)) {
            return null;
        }

        return $this->server->withAnalysisOf($file_path, function () use ($file_path, $position): ?SignatureHelp {
            try {
                $argument_location = $this->codebase->getFunctionArgumentAtPosition($file_path, $position);
            } catch (UnanalyzedFileException $e) {
                $this->server->logThrowable($e);
                return null;
            }

            if ($argument_location === null) {
                return null;
            }

            try {
                $signature_information = $this->codebase->getSignatureInformation($argument_location[0], $file_path);
            } catch (UnexpectedValueException $e) {
                $this->server->logThrowable($e);
                return null;
            }

            if (!$signature_information) {
                return null;
            }

            return new SignatureHelp(
                [$signature_information],
                0,
                $argument_location[1],
            );
        });
    }

    /**
     * The edit that suppresses an issue: the docblock goes on the line before the one the issue starts on, and
     * nothing of the code is replaced (so the last line of a file works like any other)
     *
     * @psalm-pure
     */
    public static function getSuppressTextEdit(string $issue_type, int $line_from, string $snippet): TextEdit
    {
        $indentation = '';
        if (preg_match('/^(\s*)/', $snippet, $matches)) {
            $indentation = $matches[1] ?? '';
        }

        $insert_position = new Position($line_from - 1, 0);

        return new TextEdit(
            new Range($insert_position, $insert_position),
            "{$indentation}/** @psalm-suppress {$issue_type} */\n",
        );
    }

    /**
     * The document symbol request is sent from the client to the server to list the classes, interfaces, traits, enums
     * and functions declared in a document, with their members.
     *
     * @return list<DocumentSymbol>|list<SymbolInformation>|null nested symbols if the client supports them
     */
    public function documentSymbol(TextDocumentIdentifier $textDocument): ?array
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return null;
        }

        if (!$this->server->client->clientConfiguration->provideDocumentSymbols) {
            return null;
        }

        $this->server->logDebug(
            'textDocument/documentSymbol',
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        if (!$this->codebase->config->isInProjectDirs($file_path)) {
            return null;
        }

        $this->server->analyzePendingFile($file_path);

        if (!$this->codebase->file_storage_provider->has($file_path)) {
            return null;
        }

        $file_storage = $this->codebase->file_storage_provider->get($file_path);

        $symbols = [];
        foreach ($file_storage->classlikes_in_file as $fq_classlike_name) {
            if (!$this->codebase->classlike_storage_provider->has($fq_classlike_name)) {
                continue;
            }
            $storage = $this->codebase->classlike_storage_provider->get($fq_classlike_name);
            if ($storage->anonymous) {
                continue;
            }
            $symbol = $this->getClassLikeSymbol($storage, $file_path);
            if ($symbol !== null) {
                $symbols[] = $symbol;
            }
        }

        foreach ($file_storage->functions as $function_storage) {
            // closures and arrow functions have storage too, but no name
            if ($function_storage->cased_name === null || str_contains($function_storage->cased_name, '{')) {
                continue;
            }
            $symbol = self::getSymbol(
                $function_storage->cased_name,
                DocumentSymbol::KIND_FUNCTION,
                $function_storage->stmt_location,
                $function_storage->location,
                $file_path,
            );
            if ($symbol !== null) {
                $symbols[] = $symbol;
            }
        }

        $symbols = self::sortByPosition($symbols);

        if ($this->server->clientCapabilities->textDocument->documentSymbol->hierarchicalDocumentSymbolSupport
            ?? false
        ) {
            return $symbols;
        }

        $symbol_information = [];
        self::flattenSymbols($symbols, $textDocument->uri, null, $symbol_information);

        return $symbol_information;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getClassLikeSymbol(ClassLikeStorage $storage, string $file_path): ?DocumentSymbol
    {
        $children = [];

        // without a value set, clients only have to support the kinds up to Array (18)
        $case_kind = in_array(
            DocumentSymbol::KIND_ENUM_MEMBER,
            $this->server->clientCapabilities->textDocument->documentSymbol->symbolKind->valueSet ?? [],
            true,
        ) ? DocumentSymbol::KIND_ENUM_MEMBER : DocumentSymbol::KIND_CONSTANT;

        foreach ($storage->enum_cases as $name => $case_storage) {
            $children[] = self::getSymbol(
                $name,
                $case_kind,
                $case_storage->stmt_location,
                $case_storage->stmt_location,
                $file_path,
                $storage->stmt_location,
            );
        }

        foreach ($storage->constants as $name => $constant_storage) {
            $children[] = self::getSymbol(
                $name,
                DocumentSymbol::KIND_CONSTANT,
                $constant_storage->stmt_location,
                $constant_storage->location,
                $file_path,
                $storage->stmt_location,
            );
        }

        foreach ($storage->properties as $name => $property_storage) {
            $children[] = self::getSymbol(
                '$' . $name,
                DocumentSymbol::KIND_PROPERTY,
                $property_storage->stmt_location,
                $property_storage->location,
                $file_path,
                $storage->stmt_location,
            );
        }

        foreach ($storage->methods as $name => $method_storage) {
            $children[] = self::getSymbol(
                $method_storage->cased_name ?? $name,
                $name === '__construct' ? DocumentSymbol::KIND_CONSTRUCTOR : DocumentSymbol::KIND_METHOD,
                $method_storage->stmt_location,
                $method_storage->location,
                $file_path,
                $storage->stmt_location,
            );
        }

        if ($storage->is_interface) {
            $kind = DocumentSymbol::KIND_INTERFACE;
        } elseif ($storage->is_enum) {
            $kind = DocumentSymbol::KIND_ENUM;
        } else {
            $kind = DocumentSymbol::KIND_CLASS;
        }

        return self::getSymbol(
            $storage->name,
            $kind,
            $storage->stmt_location,
            $storage->location,
            $file_path,
            children: self::sortByPosition(array_values(array_filter($children))),
        );
    }

    /**
     * Symbols declared outside the file or outside their class-like are left out: a class-like's storage also has the
     * constants of its parent, interfaces and traits, with their location
     *
     * @param DocumentSymbol::KIND_* $kind
     * @param ?CodeLocation $parent the declaration of the class-like of a member
     * @param list<DocumentSymbol> $children
     * @psalm-pure
     */
    private static function getSymbol(
        string $name,
        int $kind,
        ?CodeLocation $stmt_location,
        ?CodeLocation $location,
        string $file_path,
        ?CodeLocation $parent = null,
        array $children = [],
    ): ?DocumentSymbol {
        $stmt_location ??= $location;
        $location ??= $stmt_location;

        if ($stmt_location === null || $location === null
            || $stmt_location->file_path !== $file_path
            || $location->file_path !== $file_path
        ) {
            return null;
        }

        if ($parent !== null
            && ($stmt_location->raw_file_start < $parent->raw_file_start
                || $stmt_location->raw_file_end > $parent->raw_file_end)
        ) {
            return null;
        }

        return new DocumentSymbol(
            $name,
            $kind,
            self::getRange($stmt_location),
            self::getRange($location),
            $children,
        );
    }

    /**
     * @psalm-pure
     */
    private static function getRange(CodeLocation $location): Range
    {
        return new Range(
            new Position($location->getLineNumber() - 1, $location->getColumn() - 1),
            new Position($location->getEndLineNumber() - 1, $location->getEndColumn() - 1),
        );
    }

    /**
     * @param list<DocumentSymbol> $symbols
     * @return list<DocumentSymbol>
     * @psalm-capabilities read-props
     */
    private static function sortByPosition(array $symbols): array
    {
        usort(
            $symbols,
            static fn(DocumentSymbol $a, DocumentSymbol $b): int
                => [$a->range->start->line, $a->range->start->character]
                    <=> [$b->range->start->line, $b->range->start->character],
        );

        return $symbols;
    }

    /**
     * @param list<DocumentSymbol> $symbols
     * @param list<SymbolInformation> $symbol_information
     * @param-out list<SymbolInformation> $symbol_information
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function flattenSymbols(
        array $symbols,
        string $uri,
        ?string $container_name,
        array &$symbol_information,
    ): void {
        foreach ($symbols as $symbol) {
            $symbol_information[] = new SymbolInformation(
                $symbol->name,
                $symbol->kind,
                new Location($uri, $symbol->range),
                $container_name,
            );
            self::flattenSymbols($symbol->children, $uri, $symbol->name, $symbol_information);
        }
    }

    /**
     * The code action request is sent from the client to the server to compute commands
     * for a given text document and range. These commands are typically code fixes to
     * either fix problems or to beautify/refactor code.
     */
    public function codeAction(TextDocumentIdentifier $textDocument, CodeActionContext $context): ?array
    {
        if (!LanguageServer::isFileUri($textDocument->uri)) {
            return null;
        }

        if (!$this->server->client->clientConfiguration->provideCodeActions) {
            return null;
        }

        $this->server->logDebug(
            'textDocument/codeAction',
        );

        $file_path = $this->server->uriToPath($textDocument->uri);

        //Don't report code actions for files we arent watching
        if (!$this->codebase->config->isInProjectDirs($file_path)) {
            return null;
        }

        $fixers = [];
        foreach ($context->diagnostics as $diagnostic) {
            if ($diagnostic->source !== 'psalm') {
                continue;
            }

            /** @var array{type: string, snippet: string, line_from: int, line_to: int} */
            $data = (array)$diagnostic->data;

            //$file_path = $this->server->uriToPath($textDocument->uri);
            //$contents = $this->codebase->file_provider->getContents($file_path);

            //Suppress Ability
            $fixers["suppress.{$data['type']}"] = new CodeAction(
                "Suppress {$data['type']} for this line",
                CodeActionKind::QUICK_FIX,
                null,
                null,
                null,
                new WorkspaceEdit([
                    $textDocument->uri => [
                        self::getSuppressTextEdit($data['type'], $data['line_from'], $data['snippet']),
                    ],
                ]),
            );
        }

        if (empty($fixers)) {
            return null;
        }

        return array_values($fixers);
    }
}
