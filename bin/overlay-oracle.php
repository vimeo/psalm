<?php

/**
 * Compares the answers of `psalm --overlay` with real runs of Psalm, see Psalm\Tests\EndToEnd\OverlayOracle.
 *
 * Usage: php bin/overlay-oracle.php [--config=FILE] PROJECT FILE=MUTANT...
 *
 * PROJECT is a copy made for this: the mutants are written into it, one at a time, and the cache too, unless its
 * config names a `cacheDirectory` outside of it, which is used as configured. The config is a file in PROJECT. FILE is
 * relative to PROJECT, MUTANT is a file with its other contents.
 *
 * Prints one JSON object for each mutant, and exits with
 *   0  every answer agrees with the real runs
 *   1  an answer does not
 *   2  no answer disagrees, but one is missing or a run failed
 */

declare(strict_types=1);

use Psalm\Tests\EndToEnd\OverlayOracle;

require __DIR__ . '/../vendor/autoload.php';

$arguments = array_slice($argv, 1);
$config = null;
if (str_starts_with($arguments[0] ?? '', '--config=')) {
    $config = substr(array_shift($arguments), strlen('--config='));
}

$project = array_shift($arguments);
if ($project === null || $arguments === []) {
    fwrite(STDERR, <<<'TXT'
        PROJECT is a copy made for this: the mutants and the cache are written into it.
        Usage: php bin/overlay-oracle.php [--config=FILE] PROJECT FILE=MUTANT...

        TXT);
    exit(2);
}

try {
    $oracle = new OverlayOracle($project, $config);
    $oracle->record();
} catch (Exception $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

$counts = ['agree' => 0, 'disagree' => 0, 'no answer' => 0];
foreach ($arguments as $argument) {
    [$file, $mutant] = explode('=', $argument, 2) + ['', ''];
    try {
        $result = $oracle->check($file, (string) realpath($mutant));
    } catch (RuntimeException | InvalidArgumentException $e) {
        // the other mutants can still be compared
        $result = ['error' => $e->getMessage()];
    }
    $verdict = isset($result['error']) ? 'no answer' : ($result['agrees'] ? 'agree' : 'disagree');
    $counts[$verdict]++;

    foreach (['new_issues', 'missing', 'unexpected', 'skipped', 'rests_on_message'] as $list) {
        $result[$list] = array_map(
            static fn(array $issue): string => OverlayOracle::describe($issue) . ' ' . $issue['message'],
            $result[$list] ?? [],
        );
    }
    echo json_encode(
        ['file' => $file, 'mutant' => $mutant, 'verdict' => $verdict] + $result,
        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ), "\n";
}

fwrite(STDERR, "{$counts['agree']} agree, {$counts['disagree']} disagree, {$counts['no answer']} without an answer\n");
exit($counts['disagree'] > 0 ? 1 : ($counts['no answer'] > 0 ? 2 : 0));
