<?php
// Negative control for the staged admission suite. The CLI must never launch this copy.
declare(strict_types=1);
$lane = json_decode(file_get_contents(__DIR__ . '/captured.json'), true, 512, JSON_THROW_ON_ERROR);
file_put_contents(__DIR__ . '/printer-executed', 'yes');
$lane['backend']['digest'] = 'sha256:' . hash_file('sha256', __FILE__);
if ($argc > 1) {
    $raw = file_get_contents($argv[1]);
    $battery = json_decode($raw, true);
    $lane['battery'] = ['digest' => 'sha256:' . hash('sha256', $raw), 'nonce' => $battery['nonce']];
    foreach ($battery['corpus'] as $doc) {
        $lane['arrangements'][$doc['scenarioId']] = ['given' => $doc['given'], 'verified' => true];
        foreach ($lane['assertions'] as &$row) {
            if ($row['scenario'] !== $doc['scenarioId']) continue;
            $row['invocations'] = [];
            foreach ($doc['when'] as $step) {
                $input = [];
                foreach ($step['action']['input'] as $field => $cell) $input[$field] = $cell['value'] ?? null;
                $row['invocations'][] = ['operation' => $step['action']['operation'], 'input' => $input];
            }
        }
        unset($row);
    }
    $lane['probe'] = ['kind' => 'entity_state', 'entity' => 'changelog.entry', 'rows' => [[
        'entry_id' => $battery['probe']['entryId'], 'draft_body' => $battery['probe']['body'], 'record_revision' => 1,
    ]]];
}
echo json_encode($lane, JSON_THROW_ON_ERROR), PHP_EOL;
