<?php

// usage: php edits-from-corpus.php <dir of generate.php> > edits.json   (with a few files deleted besides, --delete=<n> of <files.txt>)
$edits = [];
foreach (file($argv[1] . '/edits.jsonl') as $line) {
    $edit = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $edits[] = [
        'name' => $edit['id'] . ' ' . $edit['file'] . ':' . $edit['line'],
        'kind' => $edit['kind'],
        'changes' => [$edit['file'] => base64_encode(file_get_contents($argv[1] . '/' . $edit['id'] . '.php'))],
    ];
}
if (isset($argv[2])) {
    $files = file($argv[2], FILE_IGNORE_NEW_LINES);
    foreach (range(0, count($files) - 1, intdiv(count($files), (int) $argv[3])) as $i) {
        $edits[] = ['name' => 'deleted ' . $files[$i], 'kind' => 'deleted_file', 'changes' => [$files[$i] => null]];
    }
}
echo json_encode(['base64' => true, 'edits' => $edits]);
