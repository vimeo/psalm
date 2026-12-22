<?php

/**
 * Compares the answers of `psalm --overlay` with real runs of Psalm, see Psalm\Tests\EndToEnd\OverlayOracle.
 *
 * Usage: php bin/overlay-oracle.php [--config=FILE] PROJECT FILE=MUTANT...
 *
 * FILE is relative to PROJECT, MUTANT is a file with its other contents. Works in a copy of PROJECT, prints one JSON
 * object for each mutant, and exits with
 *   0  every answer agrees with the real runs
 *   1  an answer does not
 *   2  there was no answer, or a run failed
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
$mutants = [];
foreach ($arguments as $argument) {
    [$file, $mutant] = explode('=', $argument, 2) + ['', ''];
    $contents = is_file($mutant) ? file_get_contents($mutant) : false;
    if ($contents === false) {
        fwrite(STDERR, "Expected FILE=MUTANT with a readable MUTANT, got $argument\n");
        exit(2);
    }
    $mutants[] = [$file, $mutant, $contents];
}

if ($project === null || $mutants === []) {
    fwrite(STDERR, "Usage: php bin/overlay-oracle.php [--config=FILE] PROJECT FILE=MUTANT...\n");
    exit(2);
}

$counts = ['agree' => 0, 'disagree' => 0, 'no answer' => 0];
$oracle = null;
try {
    $oracle = new OverlayOracle($project, $config);
    $oracle->record();

    foreach ($mutants as [$file, $mutant, $contents]) {
        try {
            $result = $oracle->check($file, $contents);
        } catch (RuntimeException $e) {
            // the mutant broke the real run: the others can still be compared
            $result = ['error' => ['kind' => 'real_run_failed', 'message' => $e->getMessage()]];
        }
        $verdict = $result['error'] !== null ? 'no answer' : ($result['agrees'] ? 'agree' : 'disagree');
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
} catch (Exception $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $counts['no answer']++;
} finally {
    $oracle?->remove();
}

fwrite(STDERR, "{$counts['agree']} agree, {$counts['disagree']} disagree, {$counts['no answer']} without an answer\n");
exit($counts['disagree'] > 0 ? 1 : ($counts['no answer'] > 0 ? 2 : 0));
