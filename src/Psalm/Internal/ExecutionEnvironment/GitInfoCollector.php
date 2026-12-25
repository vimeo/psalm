<?php

declare(strict_types=1);

namespace Psalm\Internal\ExecutionEnvironment;

use Psalm\SourceControl\Git\CommitInfo;
use Psalm\SourceControl\Git\GitInfo;
use Psalm\SourceControl\Git\RemoteInfo;
use RuntimeException;

use function array_values;
use function count;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function substr;
use function trim;

/**
 * Git repository info collector.
 *
 * @author Kitamura Satoshi <with.no.parachute@gmail.com>
 * @internal
 */
final readonly class GitInfoCollector
{
    /**
     * Git command.
     */
    private SystemCommandExecutor $executor;

    /**
     * Constructor.
     *
     * @psalm-mutation-free
     */
    public function __construct()
    {
        $this->executor = new SystemCommandExecutor();
    }

    // API

    /**
     * Collect git repository info.
     */
    public function collect(): GitInfo
    {
        $branch = $this->collectBranch();
        $commit = $this->collectCommit();
        $remotes = $this->collectRemotes();

        return new GitInfo($branch, $commit, $remotes);
    }

    /**
     * Collect branch name.
     *
     * @throws RuntimeException
     */
    private function collectBranch(): string
    {
        $branchesResult = $this->executor->execute('git branch');

        foreach ($branchesResult as $result) {
            if (str_starts_with($result, '* ')) {
                return substr($result, 2);
            }
        }

        throw new RuntimeException();
    }

    /**
     * Collect commit info.
     *
     * @throws RuntimeException
     */
    private function collectCommit(): CommitInfo
    {
        $commitResult = $this->executor->execute('git log -1 --pretty=format:%H%n%aN%n%ae%n%cN%n%ce%n%s%n%at');

        if (count($commitResult) !== 7) {
            throw new RuntimeException();
        }

        $commit = new CommitInfo();

        return $commit
            ->setId(trim($commitResult[0]))
            ->setAuthorName(trim($commitResult[1]))
            ->setAuthorEmail(trim($commitResult[2]))
            ->setCommitterName(trim($commitResult[3]))
            ->setCommitterEmail(trim($commitResult[4]))
            ->setMessage($commitResult[5])
            ->setDate((int) $commitResult[6]);
    }

    /**
     * Collect remotes info, without the credentials of their URLs, as they are sent to Shepherd.
     *
     * @throws RuntimeException
     * @return list<RemoteInfo>
     */
    private function collectRemotes(): array
    {
        $remotesResult = $this->executor->execute('git remote -v');

        if (count($remotesResult) === 0) {
            throw new RuntimeException();
        }

        $remotes = [];

        foreach ($remotesResult as $line) {
            // "origin<TAB>https://github.com/vimeo/psalm.git (fetch)"
            if (preg_match('#^([^\t]+)\t(.+) \((?:fetch|push)\)#', $line, $matches) !== 1) {
                continue;
            }

            // the user of an ssh URL is no secret, unlike the one of "https://<token>@github.com/"
            $url = (string) preg_replace(
                ['#^(ssh://[^/:@]*):[^/]*@#i', '#^(?!ssh://)([\w+.:-]+://)[^/]*@#i'],
                ['$1@', '$1'],
                $matches[2],
            );

            // a remote is listed once to fetch and once to push
            $remotes[$matches[1] . ' ' . $url] ??= (new RemoteInfo())->setName($matches[1])->setUrl($url);
        }

        return array_values($remotes);
    }
}
