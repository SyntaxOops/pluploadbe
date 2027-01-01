<?php

declare(strict_types=1);

/*
 * Converts the report of a full security audit to SARIF, the file format that
 * GitHub shows as alerts in the Security tab.
 *
 * Usage: php security-report-to-sarif.php review.md security.sarif
 *
 * The expected report format is defined in .opencode/agents/review/security.md.
 * The workflow log is public, so never print anything from the report here.
 */

// GitHub turns this score into the severity of the alert, e.g. 9.0 or more is "Critical".
const SEVERITY_SCORES = [
    'Critical' => '9.5',
    'High' => '8.0',
    'Medium' => '5.5',
    'Low' => '2.0',
];

[, $reportFile, $sarifFile] = $argv;
$report = (string)file_get_contents($reportFile);

$findings = findFindings($report);
if (count($findings) < countExpectedFindings($report)) {
    // Uploading an incomplete list would close the alerts of the missing findings.
    fail('Some findings in the security report could not be read. Run the audit again.');
}

$rules = [];
$results = [];
foreach ($findings as $finding) {
    // GitHub only shows a long text for rules, so every finding gets its own rule.
    // The id stays the same in the next audit, so GitHub can recognize the alert.
    $baseId = $finding['cwe'] . ':' . $finding['path'];
    $ruleId = $baseId;
    for ($number = 2; isset($rules[$ruleId]); $number++) {
        $ruleId = $baseId . '#' . $number;
    }

    $rules[$ruleId] = [
        'id' => $ruleId,
        'shortDescription' => ['text' => $finding['title']],
        'help' => ['text' => $finding['details'], 'markdown' => $finding['details']],
        'properties' => [
            'tags' => ['security'],
            'security-severity' => SEVERITY_SCORES[$finding['severity']],
        ],
    ];
    $results[] = [
        'ruleId' => $ruleId,
        'message' => ['text' => $finding['title']],
        'locations' => [[
            'physicalLocation' => [
                'artifactLocation' => ['uri' => $finding['path']],
                'region' => ['startLine' => $finding['line']],
            ],
        ]],
    ];
}

$sarif = [
    '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
    'version' => '2.1.0',
    'runs' => [[
        'tool' => ['driver' => ['name' => 'AI security audit', 'rules' => array_values($rules)]],
        'results' => $results,
    ]],
];
file_put_contents($sarifFile, json_encode($sarif, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

/**
 * Reads every "### [Severity] Title" section of the report.
 *
 * @return list<array{severity: string, title: string, cwe: string, path: string, line: int, details: string}>
 */
function findFindings(string $report): array
{
    $severities = implode('|', array_keys(SEVERITY_SCORES));
    $sections = preg_split('/^(?=### \[(?:' . $severities . ')\] )/m', $report);

    $findings = [];
    foreach ($sections as $section) {
        if (!preg_match('/^### \[(\w+)\] (.+)/', $section, $heading)) {
            continue; // The introduction before the first finding.
        }

        // The first `path/to/file.php:12` after "Location"; the line number is optional.
        $hasLocation = preg_match('/\*\*Location[^`]*`([^`\s:]+)(?::(\d+))?/', $section, $location);
        $hasCwe = preg_match('/CWE-\d+/', $section, $cwe);

        $findings[] = [
            'severity' => $heading[1],
            'title' => str_replace('`', '', trim($heading[2])),
            'cwe' => $hasCwe ? $cwe[0] : 'no-cwe',
            'path' => $hasLocation ? $location[1] : 'unknown-file',
            'line' => max(1, (int)($location[2] ?? 1)),
            'details' => trim(preg_replace('/<!-- *security-verdict:.*?-->/', '', $section)),
        ];
    }

    return $findings;
}

/**
 * Adds up the numbers in the last line of the report:
 * <!-- security-verdict: {"critical":0,"high":1,"medium":2,"low":0} -->
 */
function countExpectedFindings(string $report): int
{
    preg_match_all('/<!-- *security-verdict: *(\{.*\}) *-->/', $report, $matches);
    $verdict = json_decode((string)end($matches[1]), true);

    $total = 0;
    foreach (array_keys(SEVERITY_SCORES) as $severity) {
        $count = $verdict[strtolower($severity)] ?? null;
        if (!is_int($count)) {
            fail('The security report has no valid verdict line. Run the audit again.');
        }
        $total += $count;
    }

    return $total;
}

function fail(string $message): never
{
    echo '::error::' . $message . PHP_EOL;
    exit(1);
}
