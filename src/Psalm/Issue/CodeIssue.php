<?php

declare(strict_types=1);

namespace Psalm\Issue;

use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\IssueOwner;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

use function array_pop;
use function explode;

/**
 * @api
 */
abstract class CodeIssue
{
    use UnserializeMemoryUsageSuppressionTrait;

    /** @var int */
    public const ERROR_LEVEL = -1;
    /** @var int<0, max> */
    public const SHORTCODE = 0;
    /** @var non-empty-string|null */
    public const DOCUMENTATION_URL = null;
    /**
     * The ids of the CWE weaknesses the issue flags, the most specific first
     *
     * @var list<positive-int>
     */
    public const CWE_IDS = [];

    public ?string $dupe_key = null;

    /**
     * The issues of one group are reported once, see IssueBuffer::setIssueGroup()
     *
     * @internal
     */
    public ?string $group_key = null;

    /**
     * The class of the project the issue is about, when Psalm found it in code from outside the project: the issue is
     * reported at the class, and $code_location becomes a reference of it, see IssueBuffer::setIssueOwner()
     *
     * @internal
     */
    public ?IssueOwner $owner = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $message,
        public readonly CodeLocation $code_location,
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    public function getShortLocationWithPrevious(): string
    {
        $location = $this->getReportedLocation();
        $previous_text = '';

        if ($location->previous_location) {
            $previous_location = $location->previous_location;
            $previous_text = ' from ' . $previous_location->file_name . ':' . $previous_location->getLineNumber();
        }

        return $location->file_name . ':' . $location->getLineNumber() . $previous_text;
    }

    /**
     * @psalm-mutation-free
     */
    public function getShortLocation(): string
    {
        $location = $this->getReportedLocation();

        return $location->file_name . ':' . $location->getLineNumber();
    }

    /**
     * Where the issue is reported: $code_location, or the class it is about (see $owner)
     *
     * @psalm-mutation-free
     */
    public function getReportedLocation(): CodeLocation
    {
        return $this->owner->location ?? $this->code_location;
    }

    /**
     * @psalm-mutation-free
     */
    public function getFilePath(): string
    {
        return $this->code_location->file_path;
    }

    /**
     * @psalm-pure
     */
    public static function getIssueType(): string
    {
        $fqcn_parts = explode('\\', static::class);
        return array_pop($fqcn_parts);
    }

    /**
     * @param IssueData::SEVERITY_* $severity
     */
    public function toIssueData(string $severity): IssueData
    {
        $location = $this->getReportedLocation();
        $selection_bounds = $location->getSelectionBounds();
        $snippet_bounds = $location->getSnippetBounds();
        $other_references = [];

        if ($this instanceof MixedIssue && ($origin_location = $this->getOriginalLocation())) {
            $other_references[] = TaintedInput::nodeToDataFlowNodeData(
                $origin_location,
                'The type of ' . $this->code_location->getSelectedText() . ' is sourced from here',
            );
        }

        if ($this->owner !== null) {
            $other_references[] = TaintedInput::nodeToDataFlowNodeData($this->code_location, $this->owner->label);
        }

        return new IssueData(
            $severity,
            $location->getLineNumber(),
            $location->getEndLineNumber(),
            static::getIssueType(),
            $this->message,
            $location->file_name,
            $location->file_path,
            $location->getSnippet(),
            $location->getSelectedText(),
            $selection_bounds[0],
            $selection_bounds[1],
            $snippet_bounds[0],
            $snippet_bounds[1],
            $location->getColumn(),
            $location->getEndColumn(),
            static::SHORTCODE,
            static::ERROR_LEVEL,
            $this instanceof TaintedInput
                ? $this->getTaintTrace()
                : null,
            $other_references ?: null,
            $this->dupe_key,
            static::DOCUMENTATION_URL,
            $this instanceof SecurityIssue,
            $this->group_key,
            static::CWE_IDS,
        );
    }
}
