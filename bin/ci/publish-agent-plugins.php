<?php

/**
 * Publishes the agent plugins of a Psalm release to the repository psalm/agent-plugins.
 *
 * Usage: php bin/ci/publish-agent-plugins.php [--dry-run] <version>
 *        php bin/ci/publish-agent-plugins.php --build <version> <dir>
 *
 * Run by .github/workflows/publish-agent-plugins.yml on each release tag. The root of the repository is the Claude Code
 * plugin and its marketplace (.claude-plugin), the Gemini CLI extension (gemini-extension.json) and the opencode-psalm
 * npm package (package.json), around skills/psalm of the release. Users get released versions only. A version older
 * than the published one (a release of an older branch, or a workflow run again on an old tag) is skipped. --build only
 * writes the files of the repository to <dir>.
 *
 * Needs git, and unless dry-running, push access to AGENT_PLUGINS_URL (default: the repository, over SSH).
 */

declare(strict_types=1);

$branch = 'main';
$description = 'Psalm static analysis for PHP: MCP tools to check code, inspect inferred types, find references'
    . ' and explain issues, language server diagnostics after each edit, and the Psalm skill.';

/** @param list<string> $command */
$run = static function (array $command, ?string $cwd = null): string {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run ' . implode(' ', $command));
    }
    $output = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException(implode(' ', $command) . " failed:\n" . $error . $output);
    }

    return $output;
};

$copyDirectory = static function (string $from, string $to) use (&$copyDirectory): void {
    mkdir($to, 0777, true);
    foreach (new DirectoryIterator($from) as $file) {
        if ($file->isDot()) {
            continue;
        }
        $target = $to . '/' . $file->getFilename();
        if ($file->isDir()) {
            $copyDirectory($file->getPathname(), $target);
        } else {
            copy($file->getPathname(), $target);
        }
    }
};

/** @param array<string, mixed> $data */
$writeJson = static function (string $file, array $data): void {
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
};

$removeDirectory = static function (string $dir) use (&$removeDirectory): void {
    foreach (new DirectoryIterator($dir) as $file) {
        if ($file->isDot()) {
            continue;
        }
        if ($file->isDir() && !$file->isLink()) {
            $removeDirectory($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($dir);
};

// writes the files of the repository for a version to $dir, which must not exist
$build = static function (
    string $version,
    string $dir,
) use (
    $copyDirectory,
    $removeDirectory,
    $writeJson,
    $description,
): void {
    $root = dirname(__DIR__, 2);
    $skill = $dir . '/skills/psalm';
    mkdir($dir . '/skills', 0777, true);
    $copyDirectory($root . '/skills/psalm', $skill);

    // the manifest of the skill as a plugin, whose root is the directory of the skill there
    $manifest_json = (string) file_get_contents($skill . '/.claude-plugin/plugin.json');
    $manifest = json_decode(
        str_replace('${CLAUDE_PLUGIN_ROOT}/', '${CLAUDE_PLUGIN_ROOT}/skills/psalm/', $manifest_json),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $removeDirectory($skill . '/.claude-plugin');

    mkdir($dir . '/.claude-plugin');
    $writeJson(
        $dir . '/.claude-plugin/plugin.json',
        ['name' => $manifest['name'], 'version' => $version] + $manifest,
    );
    $writeJson($dir . '/.claude-plugin/marketplace.json', [
        'name' => 'psalm',
        'owner' => ['name' => 'Psalm', 'url' => 'https://psalm.dev'],
        'metadata' => ['description' => 'The Psalm plugin: static analysis for PHP in Claude Code.'],
        'plugins' => [[
            'name' => 'psalm',
            'source' => './',
            'version' => $version,
            'description' => $description,
        ]],
    ]);

    $writeJson($dir . '/gemini-extension.json', [
        'name' => 'psalm',
        'version' => $version,
        'description' => $description,
        'mcpServers' => ['psalm' => [
            'command' => 'php',
            'args' => ['${extensionPath}/skills/psalm/scripts/server.php', 'mcp', '${workspacePath}'],
        ]],
    ]);

    // the package is the whole skill, which the plugin reads the skill and the launcher from
    $package_json = (string) file_get_contents($skill . '/opencode/package.json');
    $package = json_decode($package_json, true, 512, JSON_THROW_ON_ERROR);
    unset($package['private']);
    $main = 'skills/psalm/opencode/index.js';
    $writeJson($dir . '/package.json', [
        'name' => $package['name'],
        'version' => $version,
        'main' => $main,
        'exports' => ['.' => './' . $main, './server' => './' . $main],
    ] + $package);

    rename($skill . '/README.md', $dir . '/README.md');
    copy($root . '/LICENSE', $dir . '/LICENSE');
};

/** @var list<string> $argv */
$args = array_slice($argv, 1);

$build_only = ($args[0] ?? '') === '--build' && count($args) === 3;
$dry_run = ($args[0] ?? '') === '--dry-run';
$version = $args[$build_only || $dry_run ? 1 : 0] ?? '';

// a tag, not the branch a run was dispatched on
if (preg_match('/^\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)\.?\d+)?$/', $version) !== 1) {
    fwrite(STDERR, "Usage: php bin/ci/publish-agent-plugins.php [--dry-run] <version>, got: $version\n");
    exit(1);
}

if ($build_only) {
    $build($version, $args[2]);
    exit(0);
}

$url = getenv('AGENT_PLUGINS_URL')
    ?: ($dry_run ? 'https://github.com/psalm/agent-plugins.git' : 'git@github.com:psalm/agent-plugins.git');
$work = sys_get_temp_dir() . '/psalm-agent-plugins-' . getmypid();
$clone = $work . '/clone';
$build($version, $work . '/tree');

try {
    // empty before the first release
    $run(['git', 'clone', '--quiet', $url, $clone]);
    $run(['git', 'checkout', '--quiet', '-B', $branch], $clone);

    $marketplace = $clone . '/.claude-plugin/marketplace.json';
    $published = is_file($marketplace) ? json_decode((string) file_get_contents($marketplace), true) : null;
    $published_version = is_array($published) ? (string) ($published['plugins'][0]['version'] ?? '0') : '0';

    if (version_compare($version, $published_version, '<=')) {
        echo "The repository has Psalm $published_version already, skipping $version" . PHP_EOL;
    } else {
        foreach (new DirectoryIterator($clone) as $file) {
            if ($file->isDot() || $file->getFilename() === '.git') {
                continue;
            }
            if ($file->isDir()) {
                $removeDirectory($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        foreach (new DirectoryIterator($work . '/tree') as $file) {
            if (!$file->isDot()) {
                rename($file->getPathname(), $clone . '/' . $file->getFilename());
            }
        }

        $run(['git', 'add', '--all'], $clone);
        $run([
            'git',
            '-c', 'user.name=github-actions[bot]',
            '-c', 'user.email=41898282+github-actions[bot]@users.noreply.github.com',
            'commit', '--quiet', '--message', "Psalm $version",
        ], $clone);
        $run(['git', 'tag', $version], $clone);

        if ($dry_run) {
            echo $run(['git', 'show', '--stat', '--format=%s', 'HEAD'], $clone);
            echo "Would push this to $url" . PHP_EOL;
        } else {
            $refs = ["HEAD:refs/heads/$branch", "refs/tags/$version"];
            $run(['git', 'push', '--quiet', '--atomic', 'origin', ...$refs], $clone);
            echo "Published Psalm $version" . PHP_EOL;
        }
    }
} finally {
    $run(['rm', '-rf', $work]);
}
