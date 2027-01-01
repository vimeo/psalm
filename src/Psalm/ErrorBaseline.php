<?php

declare(strict_types=1);

namespace Psalm;

use DOMDocument;
use DOMElement;
use Psalm\Exception\ConfigException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\BaselineMatcher;
use Psalm\Internal\Provider\FileProvider;
use RuntimeException;

use function array_count_values;
use function array_filter;
use function array_map;
use function array_reduce;
use function count;
use function get_loaded_extensions;
use function implode;
use function ksort;
use function libxml_clear_errors;
use function libxml_get_errors;
use function libxml_use_internal_errors;
use function phpversion;
use function preg_replace_callback;
use function sort;
use function sprintf;
use function str_replace;
use function strnatcasecmp;
use function trim;
use function usort;

use const LIBXML_NOBLANKS;
use const PHP_VERSION;

/**
 * @api
 */
final class ErrorBaseline
{
    /**
     * @param array<string,array<string,array{o:int, s:array<int, string>}>> $existingIssues
     * @psalm-pure
     */
    public static function countTotalIssues(array $existingIssues): int
    {
        $totalIssues = 0;

        foreach ($existingIssues as $existingIssue) {
            $totalIssues += array_reduce(
                $existingIssue,
                /**
                 * @param array{o:int, s:array<int, string>} $existingIssue
                 */
                static fn(int $carry, array $existingIssue): int => $carry + $existingIssue['o'],
                0,
            );
        }

        return $totalIssues;
    }

    /**
     * @param array<string, list<IssueData>> $issues
     */
    public static function create(
        FileProvider $fileProvider,
        string $baselineFile,
        array $issues,
        bool $include_php_versions,
    ): void {
        $groupedIssues = self::countIssueTypesByFile($issues);

        self::writeToFile($fileProvider, $baselineFile, $groupedIssues, $include_php_versions);
    }

    /**
     * @return array<string,array<string,array{o:int, s: list<string>}>>
     * @throws ConfigException
     */
    public static function read(FileProvider $fileProvider, string $baselineFile): array
    {
        if (!$fileProvider->fileExists($baselineFile)) {
            throw new ConfigException("{$baselineFile} does not exist or is not readable");
        }

        try {
            $xmlSource = $fileProvider->getContents($baselineFile);
        } catch (RuntimeException $exception) {
            throw new ConfigException("{$baselineFile} does not exist or is not readable", 0, $exception);
        }

        if ($xmlSource === '') {
            throw new ConfigException('Baseline file is empty');
        }

        $baselineDoc = new DOMDocument();

        $previous_internal_errors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $is_loaded = $baselineDoc->loadXML($xmlSource, LIBXML_NOBLANKS);
        $xml_error = libxml_get_errors()[0] ?? null;
        libxml_clear_errors();
        libxml_use_internal_errors($previous_internal_errors);

        if (!$is_loaded) {
            throw new ConfigException(
                $baselineFile . ' is not valid XML' . ($xml_error === null
                    ? ''
                    : ': ' . trim($xml_error->message) . ' on line ' . $xml_error->line),
            );
        }

        $filesElement = $baselineDoc->getElementsByTagName('files');

        if ($filesElement->length === 0) {
            throw new ConfigException('Baseline file does not contain <files>');
        }

        $files = [];

        /** @var DOMElement $filesElement */
        $filesElement = $filesElement[0];

        foreach ($filesElement->getElementsByTagName('file') as $file) {
            $fileName = $file->getAttribute('src');

            $fileName = str_replace('\\', '/', $fileName);

            $files[$fileName] ??= [];

            foreach ($file->childNodes as $issue) {
                if (!$issue instanceof DOMElement) {
                    continue;
                }

                $issueType = $issue->tagName;

                $files[$fileName][$issueType] ??= ['o' => 0, 's' => []];
                $codeSamples = $issue->getElementsByTagName('code');

                foreach ($codeSamples as $codeSample) {
                    $files[$fileName][$issueType]['o'] += 1;
                    $files[$fileName][$issueType]['s'][] = str_replace(
                        ["\r\n", "\r"],
                        "\n",
                        trim($codeSample->textContent),
                    );
                }
            }
        }

        return $files;
    }

    /**
     * @param array<string, list<IssueData>> $issues
     * @return array<string, array<string, array{o: int, s: list<string>}>>
     * @throws ConfigException
     */
    public static function update(
        FileProvider $fileProvider,
        string $baselineFile,
        array $issues,
        bool $include_php_versions,
    ): array {
        $existingIssues = self::read($fileProvider, $baselineFile);
        $newIssues = self::countIssueTypesByFile($issues);

        foreach ($existingIssues as $file => &$existingIssuesCount) {
            if (!isset($newIssues[$file])) {
                unset($existingIssues[$file]);

                continue;
            }

            $existingIssuesCount = self::renameFormerTypes($existingIssuesCount, $newIssues[$file]);

            foreach ($existingIssuesCount as $issueType => $existingIssueType) {
                $samples = self::intersectCodeSamples(
                    $existingIssueType['s'],
                    $newIssues[$file][$issueType]['s'] ?? [],
                );

                if ($samples === []) {
                    unset($existingIssuesCount[$issueType]);
                } else {
                    $existingIssuesCount[$issueType] = ['o' => count($samples), 's' => $samples];
                }
            }
        }

        $groupedIssues = array_filter($existingIssues);

        self::writeToFile($fileProvider, $baselineFile, $groupedIssues, $include_php_versions);

        return $groupedIssues;
    }

    /**
     * Moves the code samples of a type the issues now have under another type (see BaselineMatcher::FORMER_TYPES)
     *
     * @param array<string, array{o: int, s: array<int, string>}> $existing the entries of a file
     * @param array<string, array{o: int, s: array<int, string>}> $new the issues of the file
     * @return array<string, array{o: int, s: array<int, string>}>
     * @psalm-pure
     */
    private static function renameFormerTypes(array $existing, array $new): array
    {
        foreach (BaselineMatcher::FORMER_TYPES as $type => $formerType) {
            if (!isset($existing[$formerType], $new[$type])) {
                continue;
            }

            $samples = $existing[$type]['s'] ?? [];
            $moved = self::intersectCodeSamples(
                self::subtractCodeSamples($existing[$formerType]['s'], $new[$formerType]['s'] ?? []),
                self::subtractCodeSamples($new[$type]['s'], $samples),
            );

            if ($moved !== []) {
                $samples = [...$samples, ...$moved];
                $existing[$type] = ['o' => count($samples), 's' => $samples];
                ksort($existing);
            }
        }

        return $existing;
    }

    /**
     * @param array<int, string> $samples
     * @param array<int, string> $subtracted each takes one sample away
     * @return list<string>
     * @psalm-pure
     */
    private static function subtractCodeSamples(array $samples, array $subtracted): array
    {
        $left = array_count_values($subtracted);
        $kept = [];

        foreach ($samples as $sample) {
            if (($left[$sample] ?? 0) > 0) {
                --$left[$sample];
            } else {
                $kept[] = $sample;
            }
        }

        return $kept;
    }

    /**
     * The code samples of the baseline that the issues still have, each kept as many times as an issue has it: a
     * sample listed twice stays once when only one of its issues is left
     *
     * @param array<int, string> $existing
     * @param array<int, string> $new
     * @return list<string>
     * @psalm-pure
     */
    private static function intersectCodeSamples(array $existing, array $new): array
    {
        $left = array_count_values($new);
        $kept = [];

        foreach ($existing as $sample) {
            if (($left[$sample] ?? 0) > 0) {
                --$left[$sample];
                $kept[] = $sample;
            }
        }

        return $kept;
    }

    /**
     * @param array<string, list<IssueData>> $issues
     * @return array<string,array<string,array{o:int, s:array<int, string>}>>
     * @psalm-capabilities read-props
     */
    private static function countIssueTypesByFile(array $issues): array
    {
        $groupedIssues = [];

        foreach ($issues as $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->severity !== Config::REPORT_ERROR) {
                    continue;
                }

                $fileName = str_replace('\\', '/', $issue->file_name);
                $issueType = $issue->type;

                $groupedIssues[$fileName][$issueType] ??= ['o' => 0, 's' => []];

                ++$groupedIssues[$fileName][$issueType]['o'];
                $groupedIssues[$fileName][$issueType]['s'][] = BaselineMatcher::normalizeSelectedText(
                    trim($issue->selected_text),
                );
            }
        }

        // Sort files first
        ksort($groupedIssues);

        foreach ($groupedIssues as &$fileIssues) {
            ksort($fileIssues);
        }
        unset($fileIssues);

        return $groupedIssues;
    }

    /**
     * @param array<string,array<string,array{o:int, s:array<int, string>}>> $groupedIssues
     */
    private static function writeToFile(
        FileProvider $fileProvider,
        string $baselineFile,
        array $groupedIssues,
        bool $include_php_versions,
    ): void {
        $baselineDoc = new DOMDocument('1.0', 'UTF-8');
        $filesNode = $baselineDoc->createElement('files');
        $filesNode->setAttribute('psalm-version', PSALM_VERSION);

        if ($include_php_versions) {
            $extensions = [...get_loaded_extensions(), ...get_loaded_extensions(true)];

            usort($extensions, strnatcasecmp(...));

            $filesNode->setAttribute('php-version', implode(";\n\t", [
                'php:' . PHP_VERSION,
                ...array_map(
                    static fn(string $extension): string => $extension . ':' . (string) phpversion($extension),
                    $extensions,
                ),
            ]));
        }

        foreach ($groupedIssues as $file => $issueTypes) {
            $fileNode = $baselineDoc->createElement('file');

            $fileNode->setAttribute('src', $file);

            foreach ($issueTypes as $issueType => $existingIssueType) {
                $issueNode = $baselineDoc->createElement($issueType);

                sort($existingIssueType['s']);

                foreach ($existingIssueType['s'] as $selection) {
                    $codeNode = $baselineDoc->createElement('code');
                    $textContent = trim($selection);
                    $codeNode->appendChild($baselineDoc->createCDATASection($textContent));
                    $issueNode->appendChild($codeNode);
                }
                $fileNode->appendChild($issueNode);
            }

            $filesNode->appendChild($fileNode);
        }

        $baselineDoc->appendChild($filesNode);
        $baselineDoc->formatOutput = true;

        $xml = preg_replace_callback(
            '/<files (psalm-version="[^"]+") php-version="(.+)"(\/?>)\n/',
            /**
             * @param string[] $matches
             */
            static fn(array $matches): string => sprintf(
                "<files\n  %s\n  php-version=\"\n    %s\n  \"\n%s\n",
                $matches[1],
                str_replace('&#10;&#9;', "\n    ", $matches[2]),
                $matches[3],
            ),
            $baselineDoc->saveXML(),
        );

        if ($xml === null) {
            throw new RuntimeException('Failed to reformat opening attributes!');
        }

        $fileProvider->setContents($baselineFile, $xml);
    }
}
