<?php

/**
 * Drives one psalm-language-server through edits of <root>/src/A.php.
 *
 * usage: php lsp-client.php <psalm-language-server> <root> replace|delete|save
 *
 * The edits target the line EDITED_LINE: change the two constants to fit the snippet.
 * `save` writes to the file and restores it at the end.
 */

const EDITED_LINE = "        return \$a;\n";
const REPLACEMENT = "        return true;\n";

if ($argc !== 4 || !in_array($argv[3], ['replace', 'delete', 'save'], true)) {
    fwrite(STDERR, "usage: php lsp-client.php <psalm-language-server> <root> replace|delete|save\n");
    exit(1);
}

[, $server, $root, $scenario] = $argv;
$file = $root . '/src/A.php';
$uri = 'file://' . $file;
$text = file_get_contents($file);

if (!str_contains($text, EDITED_LINE)) {
    fwrite(STDERR, "EDITED_LINE is not in $file\n");
    exit(1);
}

$log = tempnam(sys_get_temp_dir(), 'lsp');
$process = proc_open(
    [PHP_BINARY, $server, '--root=' . $root, '-c', $root . '/psalm.xml', '--use-ini-defaults'],
    [['pipe', 'r'], ['pipe', 'w'], ['file', $log, 'w']],
    $pipes,
);
stream_set_blocking($pipes[1], false);

function send(string $method, array|object $params, ?int $id = null): void
{
    global $pipes;
    $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params];
    $json = json_encode($id === null ? $message : $message + ['id' => $id]);
    fwrite($pipes[0], 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
}

/** @return list<array> the messages the server sends within $seconds */
function receive(int $seconds): array
{
    global $pipes;
    static $buffer = '';
    $end = microtime(true) + $seconds;
    $messages = [];
    while (microtime(true) < $end) {
        $chunk = fread($pipes[1], 65536);
        if ($chunk === '' || $chunk === false) {
            usleep(50_000);
        } else {
            $buffer .= $chunk;
        }
        while (preg_match('/Content-Length: (\d+)\r\n\r\n/', $buffer, $match, PREG_OFFSET_CAPTURE)) {
            $length = (int) $match[1][0];
            $start = $match[0][1] + strlen($match[0][0]);
            if (strlen($buffer) < $start + $length) {
                break;
            }
            $messages[] = json_decode(substr($buffer, $start, $length), true);
            $buffer = substr($buffer, $start + $length);
        }
    }
    return $messages;
}

function report(string $step, int $seconds = 5): void
{
    global $uri;
    $diagnostics = '(no publish)';
    foreach (receive($seconds) as $message) {
        if (($message['method'] ?? '') === 'textDocument/publishDiagnostics' && $message['params']['uri'] === $uri) {
            $diagnostics = json_encode(array_map(
                static fn(array $d): string => ($d['code'] ?? '?')
                    . '@L' . $d['range']['start']['line'] . '-' . $d['range']['end']['line'],
                $message['params']['diagnostics'],
            ));
        }
    }
    echo str_pad($step, 20), ': ', $diagnostics, "\n";
}

function change(string $step, string $new_text): void
{
    global $uri;
    static $version = 1;
    send('textDocument/didChange', [
        'textDocument' => ['uri' => $uri, 'version' => ++$version],
        'contentChanges' => [['text' => $new_text]],
    ]);
    report($step);
}

function save(string $new_text): void
{
    global $file, $uri;
    file_put_contents($file, $new_text);
    send('textDocument/didSave', ['textDocument' => ['uri' => $uri], 'text' => $new_text]);
    report('save');
}

send('initialize', ['processId' => getmypid(), 'rootUri' => 'file://' . $root, 'capabilities' => new stdClass()], 1);
receive(12);
send('initialized', new stdClass());
send('textDocument/didOpen', [
    'textDocument' => ['uri' => $uri, 'languageId' => 'php', 'version' => 1, 'text' => $text],
]);
report('open', 6);

$edited = str_replace(EDITED_LINE, $scenario === 'delete' ? '' : REPLACEMENT, $text);
change($scenario === 'delete' ? 'delete the line' : 'replace the line', $edited);
if ($scenario === 'save') {
    save($edited);
    change('restore', $text);
    save($text);
} else {
    change('restore', $text);
    change('edit again', $edited);
}

proc_terminate($process);
echo 'stderr: ', substr(file_get_contents($log), 0, 300), "\n";
unlink($log);
