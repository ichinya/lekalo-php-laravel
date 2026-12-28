<?php
/** Independent line-oriented HTTP facts provider. No Laravel or PHP adapter dependencies. */
declare(strict_types=1);

$request = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
if ($request->operation === 'describe') {
    $result = ['id' => 'independent-zen', 'version' => '1.0.0', 'capabilities' => ['http.routes/v1'],
        'operations' => ['check'], 'rules_api' => ['lekalo/contract-rules/v1']];
} else {
    $routes = [];
    foreach ($request->input->files as $file) {
        foreach (explode("\n", trim($file->content)) as $line) {
            $parts = explode(' ', $line);
            $row = ['method' => $parts[0]];
            if (isset($parts[1])) {
                $row['path'] = $parts[1];
            }
            $routes[] = $row;
        }
    }
    $facts = [];
    foreach ($request->input->rules as $pack) {
        foreach ($pack->rules->checks as $check) {
            $facts[$pack->id][$check->id] = ['routes' => $routes];
        }
    }
    $result = ['state' => 'complete', 'facts' => (object) $facts];
}
echo json_encode(['protocol' => $request->protocol, 'request_id' => $request->request_id, 'result' => $result],
    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
