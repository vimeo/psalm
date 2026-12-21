<?php

declare(strict_types=1);

namespace Psalm\Report;

use DOMDocument;
use DOMElement;
use Override;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Report;

use function count;
use function htmlspecialchars_decode;
use function max;
use function trim;

use const ENT_QUOTES;
use const ENT_XML1;

/**
 * based on https://github.com/m50/psalm-json-to-junit
 * Copyright (c) Marisa Clardy marisa@clardy.eu
 *
 * with a few modifications
 *
 * @api
 */
final class JunitReport extends Report
{
    #[Override]
    public function create(): string
    {
        $errors = 0;
        $issues_by_file = [];

        foreach ($this->issues_data as $issue_data) {
            if ($issue_data->severity === IssueData::SEVERITY_ERROR) {
                $errors++;
            }

            $issues_by_file[$this->xmlText($issue_data->file_name)][$issue_data->type][] = $issue_data;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $schema = 'https://raw.githubusercontent.com/junit-team/'.
            'junit5/r5.5.1/platform-tests/src/test/resources/jenkins-junit.xsd';

        $suites = $dom->createElement('testsuites');

        $suites->setAttribute('failures', (string) $errors);
        $suites->setAttribute('errors', '0');
        $suites->setAttribute('name', 'psalm');
        $suites->setAttribute('tests', (string) max(1, count($this->issues_data)));
        $suites->setAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $suites->setAttribute('xsi:noNamespaceSchemaLocation', $schema);
        $dom->appendChild($suites);

        if ($issues_by_file === []) {
            $testsuite = $dom->createElement('testsuite');
            $testsuite->setAttribute('name', 'psalm');
            $testsuite->setAttribute('failures', '0');
            $testsuite->setAttribute('errors', '0');
            $testsuite->setAttribute('tests', '1');

            $testcase = $dom->createElement('testcase');
            $testcase->setAttribute('name', 'psalm');
            $testsuite->appendChild($testcase);

            $suites->appendChild($testsuite);
        } else {
            foreach ($issues_by_file as $file => $issues_by_type) {
                $this->createTestSuite($dom, $suites, $file, $issues_by_type);
            }
        }

        return $dom->saveXML();
    }

    /**
     * @param array<string, non-empty-list<IssueData>> $issues_by_type
     */
    private function createTestSuite(DOMDocument $dom, DOMElement $parent, string $file, array $issues_by_type): void
    {
        $errors = 0;
        $tests = 0;
        $testsuite = $dom->createElement('testsuite');

        foreach ($issues_by_type as $type => $issues) {
            foreach ($issues as $issue_data) {
                $tests++;

                $testcase = $dom->createElement('testcase');
                $testcase->setAttribute('name', "{$file}:{$issue_data->line_from}");
                $testcase->setAttribute('classname', $type);
                $testcase->setAttribute('assertions', (string) count($issues));

                if ($issue_data->severity === IssueData::SEVERITY_ERROR) {
                    $errors++;
                    $result = $dom->createElement('failure');
                    $result->setAttribute('type', $type);
                } else {
                    $result = $dom->createElement('skipped');
                }
                $result->nodeValue = $this->dataToOutput($issue_data);

                $testcase->appendChild($result);
                $testsuite->appendChild($testcase);
            }
        }

        $testsuite->setAttribute('name', $file);
        $testsuite->setAttribute('failures', (string) $errors);
        $testsuite->setAttribute('errors', '0');
        $testsuite->setAttribute('tests', (string) $tests);

        $parent->appendChild($testsuite);
    }

    /**
     * xmlEncode() without the escaping, for DOM attributes, which are escaped when serialized.
     *
     * @psalm-mutation-free
     */
    private function xmlText(string $data): string
    {
        return htmlspecialchars_decode($this->xmlEncode($data), ENT_XML1 | ENT_QUOTES);
    }

    /**
     * @psalm-mutation-free
     */
    private function dataToOutput(IssueData $data): string
    {
        $ret = 'message: ' . $this->xmlEncode(trim(self::getMessageWithCwe($data))) . "\n";
        $ret .= 'type: ' . trim($data->type) . "\n";
        $ret .= 'snippet: ' . $this->xmlEncode(trim($data->snippet)) . "\n";
        $ret .= 'selected_text: ' . $this->xmlEncode(trim($data->selected_text)) . "\n";
        $ret .= 'line: ' . $data->line_from . "\n";
        $ret .= 'column_from: ' . $data->column_from . "\n";
        $ret .= 'column_to: ' . $data->column_to . "\n";

        return $ret;
    }
}
