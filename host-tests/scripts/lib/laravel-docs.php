<?php
/** Check the published recipes before executing anything in the staged host. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/laravel-json.php';

const TUTORIAL = 'docs/tutorial-greenfield-planner.md';
const PILOT_ID = 'laravel-vue-native';
const PILOT_SCRIPT = 'scripts/test-pilot-laravel-vue.php';
const PAGES = [
    'README.md', 'docs/architecture.md', 'docs/authority.md', 'docs/model.md',
    'docs/project-layout.md', 'docs/target-protocol.md', 'docs/diagnostics.md',
    'docs/adoption.md', 'docs/security.md', 'docs/integrations.md', TUTORIAL,
    'docs/tutorial-brownfield-typescript.md', 'docs/roadmap.md',
];
const CHECKS = [
    'ir', 'validation', 'init', 'inspect', 'impact', 'context', 'contract-update',
    'contract-coverage-missing', 'contract-check', 'contract-attach', 'native-tests',
    'lock', 'generate-check', 'verify', 'trace-validate', 'trace-export', 'provider',
    'authority', 'privacy', 'provenance', 'planner-chain', 'mysql-observed',
    'laravel-vue', 'typescript', 'http', 'mysql',
];

function fixturePath(string $path): string
{
    requireCase(!str_contains($path, '\\') && !str_contains($path, ':')
        && !array_intersect(explode('/', $path), ['', '.', '..']), 'unsafe-fixture');
    return HOST . '/' . $path;
}

function fields(object $row, array $expected): void
{
    $keys = array_keys(get_object_vars($row));
    sort($keys);
    sort($expected);
    requireCase($keys === $expected, 'invalid-recipe-fields');
}

function recipes(object $registry): array
{
    fields($registry, ['formatVersion', 'sourceProduct', 'setup', 'examples']);
    requireCase($registry->formatVersion === 1 && $registry->sourceProduct === '0.6.4'
        && is_array($registry->examples) && is_array($registry->setup), 'invalid-registry');
    $rows = [];
    foreach (['setup', 'examples'] as $group) {
        foreach ($registry->$group as $row) {
            $setup = $group === 'setup';
            fields($row, $setup ? ['id', 'document', 'line', 'requires']
                : ['id', 'document', 'fixture', 'lane', 'write', 'commands']);
            requireCase(!isset($rows[$row->id]), 'duplicate-block');
            requireCase(in_array($row->document, PAGES, true), 'unknown-page');
            $rows[$row->id] = $row;
            if ($setup) {
                requireCase(in_array($row->requires, ['built-cli', 'locked-mysql-dependencies'], true), 'unknown-setup');
                continue;
            }
            requireCase(in_array($row->lane, ['portable', 'planner', 'observed', 'mysql', 'typescript'], true)
                && is_bool($row->write) && is_array($row->commands) && $row->commands, 'invalid-example');
            requireCase(in_array($row->fixture, ['empty', 'repository'], true)
                || is_dir(fixturePath($row->fixture)), 'missing-fixture');
            foreach ($row->commands as $step) {
                fields($step, ['line', 'exit', 'stream', 'check']);
                requireCase(in_array($step->exit, [0, 1], true)
                    && $step->stream === ($step->exit === 0 ? 'stdout' : 'stderr')
                    && in_array($step->check, CHECKS, true), 'invalid-check');
                if ($row->id === PILOT_ID || $row->lane === 'planner' || $step->check === 'laravel-vue') {
                    requireCase($row->id === PILOT_ID && $row->lane === 'planner'
                        && $row->fixture === 'repository' && !$row->write && count($row->commands) === 1
                        && $step->check === 'laravel-vue' && $step->exit === 0
                        && $step->line === 'php ' . PILOT_SCRIPT, 'invalid-pilot');
                } else {
                    requireCase(preg_match('/^(lekalo|node|cargo) [a-zA-Z0-9_.\/ :=-]+$/D', $step->line) === 1
                        && (!str_starts_with($step->line, 'cargo ') || $row->lane === 'portable'), 'invalid-command');
                }
            }
        }
    }
    requireCase(isset($rows[PILOT_ID]->commands), 'missing-pilot');
    return $rows;
}

function displayedBlocks(array $rows, array $pages): void
{
    foreach ($pages as $page => $text) {
        preg_match_all('/^\x60{3}([^\n]*)\n(.*?)^\x60{3}\s*$/ms', $text, $blocks, PREG_SET_ORDER);
        foreach ($blocks as [, $info, $body]) {
            $info = trim($info);
            if ($info === 'mermaid diagram') {
                continue;
            }
            if ($info === 'text illustrative') {
                requireCase(preg_match('/^(lekalo|node|npm|cargo|php) /m', $body) === 0, 'hidden-command');
                continue;
            }
            requireCase(preg_match('/^sh docs-(example|setup)=([a-z0-9-]+)$/D', $info, $match) === 1, 'unclassified-fence');
            [, $kind, $id] = $match;
            $row = $rows[$id] ?? null;
            requireCase($row && $row->document === $page && isset($row->commands) === ($kind === 'example'), 'misplaced-block');
            $expected = $kind === 'example' ? implode("\n", array_column($row->commands, 'line')) : $row->line;
            requireCase(rtrim($body) === $expected, 'displayed-argv-drift', $id);
            unset($rows[$id]);
        }
    }
    requireCase(!$rows, 'undisplayed-recipe');
}

// The linked C/D steps have no command block of their own.
function walkthrough(array $rows, string $page): void
{
    $previous = $last = -1;
    foreach ([
        ['contract-planner', 'Contract the planner (C)', 'contract-one-module'],
        ['inspect-planner', 'Inspect the planner (D)', 'projection-example'],
    ] as [$id, $heading, $anchor]) {
        $index = array_search($id, array_keys($rows), true);
        requireCase($index !== false && $index > $last && isset($rows[$id]->fixture), 'recipe-order');
        $last = $index;
        $row = $rows[$id];
        $marker = "## $heading\n";
        requireCase(substr_count($page, $marker) === 1 && strpos($page, $marker) > $previous, 'heading-order');
        $previous = strpos($page, $marker);
        $section = preg_split('/^## /m', substr($page, $previous + strlen($marker)), 2)[0];
        requireCase(preg_match_all('/^Working root: \[([^\]]+)\]\(([^)]+)\)\./m', $section, $roots) === 1, 'working-root');
        requireCase($roots[1][0] === $row->fixture && $roots[2][0] === "../$row->fixture", 'fixture-drift');
        requireCase(str_contains($section, '](' . substr($row->document, 5) . "#$anchor)"), 'page-drift');
    }
}

function verifyRecipes(object $registry): int
{
    $pages = [];
    foreach (PAGES as $path) {
        $base = $path === 'docs/tutorial-brownfield-typescript.md' ? 'tests/external/lekalo-typescript/' : '';
        $pages[$path] = str_replace("\r\n", "\n", file_get_contents(HOST . '/' . $base . $path));
    }
    $rows = recipes($registry);
    displayedBlocks($rows, $pages);
    $tutorial = $pages[TUTORIAL];
    walkthrough($rows, $tutorial);

    $duplicate = clone $registry;
    $duplicate->examples[] = $registry->examples[0];
    $controls = [
        'duplicate-block' => fn() => recipes($duplicate),
        'displayed-argv-drift' => fn() => displayedBlocks($rows, [TUTORIAL =>
            str_replace('php ' . PILOT_SCRIPT, 'php ' . PILOT_SCRIPT . ' --invented', $tutorial)]),
        'unclassified-fence' => fn() => displayedBlocks($rows, ['README.md' => "\x60\x60\x60sh\nunknown\n\x60\x60\x60\n"]),
        'unsafe-fixture' => fn() => fixturePath('../fixture-escape'),
        'fixture-drift' => fn() => walkthrough($rows, str_replace('tests/fixtures/docs/contracted-module',
            'tests/fixtures/contracted/planner-slice', $tutorial)),
        'working-root' => fn() => walkthrough($rows, str_replace('Working root:', 'Unregistered root:', $tutorial)),
        'recipe-order' => fn() => walkthrough(array_reverse($rows, true), $tutorial),
    ];
    foreach ($controls as $reason => $control) {
        try {
            $control();
        } catch (GateFailure $error) {
            requireCase($error->getMessage() === $reason, 'wrong-control-failure', $reason);
            continue;
        }
        throw new GateFailure('missed-control', $reason);
    }
    return count($controls);
}
