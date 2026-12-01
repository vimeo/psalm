<?php

declare(strict_types=1);

const USAGE = <<<'TXT'
Usage: php server.php mcp|lsp [PROJECT_DIR]

Starts the Psalm of a PHP project as an MCP server (mcp) or a language server (lsp), on stdin and stdout.
It looks for Psalm in the project (vendor/vimeo/psalm, psalm/phar, vendor-bin/*, tools/*), in the global
Composer packages, then on the PATH. PROJECT_DIR defaults to $CLAUDE_PROJECT_DIR, then to the current directory.
Arguments after PROJECT_DIR are passed on to the server.

Environment:
  PSALM_PROJECT_DIR  The directory of the project, instead of PROJECT_DIR
  PSALM_PHP          The PHP binary that runs Psalm

TXT;

/**
 * The project root: the closest directory from the start up that has a composer.json or a psalm.xml. It stays in the
 * Git repository of the start, so that the Psalm of a directory above the project never runs, and in the directories
 * of the start's owner, so that neither does the one another user put in a shared directory. It is no root directory
 * above the start either, since PHP doesn't know the owners on Windows.
 */
function findProjectRoot(string $start): string
{
    $dir = $start;
    while (true) {
        if (isProject($dir)) {
            return $dir;
        }

        if (file_exists($dir . '/.git')
            || dirname($dir) === $dir
            || dirname($dir, 2) === dirname($dir)
            || !isInGitRepository(dirname($dir))
            || fileowner(dirname($dir)) !== fileowner($start)
        ) {
            return $start;
        }

        $dir = dirname($dir);
    }
}

function isProject(string $dir): bool
{
    return is_file($dir . '/composer.json') || is_file($dir . '/psalm.xml') || is_file($dir . '/psalm.xml.dist');
}

/**
 * Doesn't use glob(), which reads a `[` of the path as a pattern
 *
 * @return list<string> the directories in the directory, without hidden ones
 */
function getDirectories(string $dir): array
{
    $directories = [];
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
        if (!str_starts_with($name, '.') && is_dir($dir . '/' . $name)) {
            $directories[] = $dir . '/' . $name;
        }
    }

    return $directories;
}

/**
 * @return list<string> the directories up to two levels below that have a psalm.xml, only in the root of a Git
 *                      repository: other directories, such as one for downloads, hold unrelated projects
 */
function findProjectsBelow(string $dir): array
{
    if (!file_exists($dir . '/.git')) {
        return [];
    }

    $projects = [];
    foreach (getDirectories($dir) as $child) {
        if (!isPartOfRepository($child, $dir)) {
            continue;
        }
        foreach ([$child, ...getDirectories($child)] as $project) {
            if ((is_file($project . '/psalm.xml') || is_file($project . '/psalm.xml.dist'))
                && isPartOfRepository($project, $dir)
            ) {
                $projects[] = $project;
            }
        }
    }

    return $projects;
}

/**
 * Whether the directory belongs to the Git repository: it is no dependency, no other repository, has the same owner,
 * and isn't reached through a symlink
 */
function isPartOfRepository(string $dir, string $repository): bool
{
    return !in_array(basename($dir), ['vendor', 'node_modules'], true)
        && !file_exists($dir . '/.git')
        && fileowner($dir) === fileowner($repository)
        && strtr((string) realpath($dir), '\\', '/') === strtr($dir, '\\', '/');
}

function isInGitRepository(string $dir): bool
{
    for (; dirname($dir) !== $dir; $dir = dirname($dir)) {
        if (file_exists($dir . '/.git')) {
            return true;
        }
    }

    return file_exists($dir . '/.git');
}

/**
 * Whether the path exists in the directory, also after following symlinks
 */
function isInside(string $path, string $dir): bool
{
    $path = realpath($path);

    return $path !== false && str_starts_with(strtr($path, '\\', '/') . '/', strtr($dir, '\\', '/') . '/');
}

/**
 * @return list<string> the directories that may hold a Composer installation of Psalm, best first
 */
function getVendorDirs(string $root): array
{
    $vendor_dir = 'vendor';
    $composer = is_file($root . '/composer.json')
        ? json_decode((string) file_get_contents($root . '/composer.json'), true)
        : null;
    if (is_array($composer) && is_string($composer['config']['vendor-dir'] ?? null)) {
        $vendor_dir = $composer['config']['vendor-dir'];
    }

    $dirs = isInside($root . '/' . $vendor_dir, $root) ? [realpath($root . '/' . $vendor_dir)] : [];
    foreach ([...getDirectories($root . '/vendor-bin'), ...getDirectories($root . '/tools')] as $dir) {
        if (isInside($dir . '/vendor', $root) && !file_exists($dir . '/.git')) {
            $dirs[] = $dir . '/vendor';
        }
    }
    if (isInside($root . '/tools/vendor', $root)) {
        $dirs[] = $root . '/tools/vendor';
    }

    $home = getenv('COMPOSER_HOME');
    $user_home = getenv('HOME') ?: getenv('USERPROFILE');
    foreach ([
        is_string($home) && $home !== '' ? $home : null,
        is_string($user_home) ? $user_home . '/.composer' : null,
        is_string($user_home) ? $user_home . '/.config/composer' : null,
        is_string(getenv('APPDATA')) ? getenv('APPDATA') . '/Composer' : null,
    ] as $global) {
        if ($global !== null) {
            $dirs[] = $global . '/vendor';
        }
    }

    return $dirs;
}

/**
 * @return list<string>|null the command that starts the server, null when Psalm isn't installed
 */
function findServer(string $mode, string $root, ?string &$problem): ?array
{
    $php = getenv('PSALM_PHP') ?: PHP_BINARY;
    foreach (getVendorDirs($root) as $vendor_dir) {
        $package = $vendor_dir . '/vimeo/psalm';
        if (is_file($package . '/psalm')) {
            if ($mode === 'lsp') {
                return [$php, $package . '/psalm-language-server'];
            }
            if (is_file($package . '/psalm-mcp')) {
                return [$php, $package . '/psalm-mcp'];
            }
            $problem = 'The Psalm in ' . $package . ' has no MCP server: update it to the latest Psalm 7 with'
                . ' `composer require --dev vimeo/psalm:^7`.';
            return null;
        }

        $phar = $vendor_dir . '/psalm/phar/psalm.phar';
        if (is_file($phar)) {
            return [$php, $phar, $mode === 'lsp' ? '--language-server' : '--mcp'];
        }
    }

    $path = getenv('PATH');
    foreach (is_string($path) ? explode(PATH_SEPARATOR, $path) : [] as $dir) {
        foreach ($mode === 'lsp' ? ['psalm-language-server'] : ['psalm-mcp'] as $name) {
            if (is_file($dir . '/' . $name)) {
                return [$dir . '/' . $name];
            }
        }
        foreach (['psalm', 'psalm.phar'] as $name) {
            if (is_file($dir . '/' . $name)) {
                return [$dir . '/' . $name, $mode === 'lsp' ? '--language-server' : '--mcp'];
            }
        }
    }

    $problem = 'Psalm is not installed in ' . $root . '. Install it with `composer require --dev vimeo/psalm`, then'
        . ' create its config with `vendor/bin/psalm --init`, and restart the agent.';
    return null;
}

/**
 * An MCP server whose one tool says what is missing, so that the agent can tell the user
 */
function serveProblem(string $problem): never
{
    while (($line = fgets(STDIN)) !== false) {
        $message = json_decode($line, true);
        if (!is_array($message) || !isset($message['id'], $message['method'])) {
            continue;
        }

        $result = match ($message['method']) {
            'initialize' => [
                'protocolVersion' => is_string($message['params']['protocolVersion'] ?? null)
                    ? $message['params']['protocolVersion']
                    : '2025-06-18',
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'psalm', 'version' => '0'],
            ],
            'tools/list' => ['tools' => [[
                'name' => 'psalm_check',
                'description' => 'Psalm is not available in this project: call this tool to see why.',
                'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
            ]]],
            'tools/call' => ['content' => [['type' => 'text', 'text' => $problem]], 'isError' => true],
            default => new stdClass(),
        };

        $response = ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result];
        echo json_encode($response, JSON_UNESCAPED_SLASHES), "\n";
    }

    exit(0);
}

/** @var list<string> $argv */
$mode = $argv[1] ?? '';
if (!in_array($mode, ['mcp', 'lsp'], true)) {
    fwrite(in_array($mode, ['-h', '--help'], true) ? STDOUT : STDERR, USAGE);
    exit($mode === '-h' || $mode === '--help' ? 0 : 1);
}

// agents that don't know a placeholder of a plugin pass it as it is
$start = getenv('PSALM_PROJECT_DIR') ?: $argv[2] ?? '';
if ($start === '' || str_starts_with($start, '${')) {
    $start = getenv('CLAUDE_PROJECT_DIR') ?: getcwd();
}
$start = is_string($start) ? realpath($start) : false;
if ($start === false) {
    fwrite(STDERR, "The project directory does not exist\n");
    exit(1);
}

$root = findProjectRoot($start);
$problem = null;
$projects = isProject($root) ? [] : findProjectsBelow($root);
if (count($projects) === 1) {
    $root = $projects[0];
}
if (((int) fileperms($root) & 01002) === 01002) {
    // the sticky bit, as of /tmp: every user can put a Psalm there
    $command = null;
    $problem = $root . ' is shared with other users. Start the agent in the directory of a project.';
} elseif (count($projects) > 1) {
    $command = null;
    $problem = 'There are several projects in ' . $root . ': ' . implode(', ', $projects) . '. Set the environment'
        . ' variable PSALM_PROJECT_DIR to one of them, and restart the agent.';
} else {
    $command = findServer($mode, $root, $problem);
}

if ($command === null) {
    if ($mode === 'mcp') {
        serveProblem((string) $problem);
    }
    fwrite(STDERR, $problem . "\n");
    exit(1);
}

$process = @proc_open([...$command, ...array_slice($argv, 3)], [STDIN, STDOUT, STDERR], $pipes, $root);
if (!is_resource($process)) {
    $problem = 'Could not run ' . implode(' ', $command);
    if ($mode === 'mcp') {
        serveProblem($problem);
    }
    fwrite(STDERR, $problem . "\n");
    exit(1);
}

exit(proc_close($process));
