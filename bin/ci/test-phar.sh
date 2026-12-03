#!/usr/bin/env bash

# Analyzes a small project with a built phar, with several threads, then checks a file through its MCP server: the
# worker pool and the MCP server run the event loop driver of the running PHP (on PHP 8.6, revolt/event-loop's
# IoPollDriver, which uses PHP's Io\Poll classes and StreamPollHandle: a phar whose scoper prefixed them crashed).
# Fails unless the analysis completes without errors and the MCP server answers.
#
# Usage: bin/ci/test-phar.sh <psalm.phar>

set -e

phar=$(realpath "$1")
php -v

dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
mkdir "$dir/src"
# More files than threads: Psalm analyzes fewer files without forking
for i in $(seq 1 10); do
    cat > "$dir/src/Value$i.php" <<EOF
<?php

declare(strict_types=1);

namespace PharTest;

final class Value$i
{
    public function __construct(private readonly int \$value)
    {
    }

    public function get(): int
    {
        return \$this->value + $i;
    }
}
EOF
done
cat > "$dir/src/main.php" <<'EOF'
<?php

declare(strict_types=1);

namespace PharTest;

echo (new Value1(1))->get() + (new Value10(10))->get(), "\n";
EOF
cat > "$dir/composer.json" <<'EOF'
{"autoload": {"psr-4": {"PharTest\\": "src/"}}}
EOF
cat > "$dir/psalm.xml" <<'EOF'
<?xml version="1.0"?>
<psalm errorLevel="1" findUnusedBaselineEntry="true" findUnusedCode="false">
    <projectFiles>
        <directory name="src"/>
    </projectFiles>
</psalm>
EOF

cd "$dir"
composer dump-autoload --quiet
php "$phar" --threads=4 --no-cache --no-progress

cat > "$dir/mcp.php" <<'EOF'
<?php
$process = proc_open([PHP_BINARY, $argv[1], '--mcp'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
foreach ([
    ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-06-18',
        'capabilities' => new stdClass(),
        'clientInfo' => ['name' => 'test-phar', 'version' => '1'],
    ]],
    ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
    ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
        'name' => 'psalm_check',
        'arguments' => ['paths' => ['src/main.php']],
    ]],
] as $message) {
    fwrite($pipes[0], json_encode($message) . "\n");
}
while (($line = fgets($pipes[1])) !== false) {
    $message = json_decode($line, true);
    if (($message['id'] ?? null) === 2) {
        proc_terminate($process);
        if (isset($message['error']) || ($message['result']['isError'] ?? false)) {
            fwrite(STDERR, $line);
            exit(1);
        }
        echo "The MCP server checked src/main.php\n";
        exit(0);
    }
}
fwrite(STDERR, "The MCP server exited without answering\n");
exit(1);
EOF
php "$dir/mcp.php" "$phar"
