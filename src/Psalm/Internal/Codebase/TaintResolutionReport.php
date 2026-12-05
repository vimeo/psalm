<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\CodeLocation;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Issue\TaintedInput;

use function spl_object_id;

/** @internal */
final class TaintResolutionReport
{
    /** @var list<TaintedInput> */
    public array $issues = [];

    /** @var array<string, string|null> */
    private array $files = [];

    /** @psalm-capabilities read-props|write-this-props|write-refs */
    public function record(TaintedInput $issue, DataFlowNode $predecessor, DataFlowNode $sink): void
    {
        // Keep candidates before plugins and issue handlers filter them.
        $this->issues[] = clone $issue;
        $this->recordLocation($issue->code_location);
        $this->recordNode($predecessor);
        $this->recordNode($sink);
    }

    /** @psalm-capabilities read-props|write-this-props|write-refs */
    public function recordNode(DataFlowNode $node): void
    {
        $seen = [];
        do {
            $seen[spl_object_id($node)] = true;
            $this->recordLocation($node->code_location);
            $node = $node->taintSource;
        } while ($node !== null && !isset($seen[spl_object_id($node)]));
    }

    /** @psalm-capabilities read-props|write-this-props|write-refs */
    private function recordLocation(?CodeLocation $location): void
    {
        while ($location !== null) {
            $this->files[$location->file_path] = null;
            $location = $location->previous_location;
        }
    }

    public function captureFiles(FileProvider $files): bool
    {
        foreach ($this->files as $path => $_) {
            if (!$files->fileExists($path)) {
                return false;
            }
            $this->files[$path] = $files->getContentsHash($path);
        }
        return true;
    }

    public function matchesFiles(FileProvider $files): bool
    {
        foreach ($this->files as $path => $hash) {
            if (!$files->fileExists($path) || $files->getContentsHash($path) !== $hash) {
                return false;
            }
        }
        return true;
    }
}
