<?php

declare(strict_types=1);

namespace Psalm\Internal\ExecutionEnvironment;

use Psalm\SourceControl\Git\GitInfo;

/**
 * What a CI service tells about the build, as Shepherd reads it.
 *
 * @psalm-immutable
 * @internal
 */
final readonly class BuildInfo
{
    /**
     * @param ?Repository $repository the repository the build runs in
     * @param array<string, string> $raw the variables of the CI service that are sent as they are
     * @param ?GitInfo $git the git info of the build, when the CI service tells more than the checkout does
     */
    public function __construct(
        public string $ciName,
        public ?string $branch = null,
        public ?Repository $repository = null,
        public ?PullRequest $pullRequest = null,
        public ?string $buildNumber = null,
        public ?string $jobId = null,
        public ?string $buildUrl = null,
        public array $raw = [],
        public ?GitInfo $git = null,
    ) {
    }

    /**
     * The "build" of the payload sent to Shepherd. The only place that knows its keys.
     * A value that is not known is not sent.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        // Shepherd compares the branch with the default one when no CI_PR_REPO_* is sent, so a pull request from an
        // unknown repository, like a deleted fork, sends none
        $is_from_unknown_repository = $this->pullRequest !== null && $this->pullRequest->head === null;

        $values = [
            'CI_REPO_OWNER' => $this->repository?->owner,
            'CI_REPO_NAME' => $this->repository?->name,
            'CI_BRANCH' => $is_from_unknown_repository ? null : $this->branch,
            'CI_PR_NUMBER' => $this->pullRequest?->number,
            'CI_PR_REPO_OWNER' => $this->pullRequest?->head?->owner,
            'CI_PR_REPO_NAME' => $this->pullRequest?->head?->name,
            'CI_BUILD_NUMBER' => $this->buildNumber,
            'CI_JOB_ID' => $this->jobId,
            'CI_BUILD_URL' => $this->buildUrl,
        ];

        $build = ['CI_NAME' => $this->ciName];

        foreach ($values as $key => $value) {
            if ($value !== null) {
                $build[$key] = $value;
            }
        }

        $build += $this->raw;

        if ($this->git !== null) {
            $build['git'] = $this->git->toArray();
        }

        return $build;
    }
}
