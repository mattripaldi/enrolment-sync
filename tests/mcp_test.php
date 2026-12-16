<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/db.php';
require dirname(__DIR__) . '/src/sync.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function mcpSend($pipe, int $id, string $method, ?array $params = null): void
{
    $message = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
    if ($params !== null) {
        $message['params'] = $params;
    }
    $json = json_encode($message, JSON_THROW_ON_ERROR);
    fwrite($pipe, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
}

function mcpRead($pipe): array
{
    $length = null;
    while (($line = fgets($pipe)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($line === '') {
            break;
        }
        if (stripos($line, 'Content-Length:') === 0) {
            $length = (int) trim(substr($line, 15));
        }
    }
    $body = fread($pipe, (int) $length);
    $decoded = json_decode((string) $body, true);
    check(is_array($decoded), 'MCP response was not JSON');

    return $decoded;
}

$pdo = connect();
createSchema($pdo);
$pdo->exec('TRUNCATE enrolments, staged_rows, import_tokens');

$proc = proc_open(
    [PHP_BINARY, dirname(__DIR__) . '/mcp/server.php'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    dirname(__DIR__)
);
check(is_resource($proc), 'could not start the MCP server');

try {
    mcpSend($pipes[0], 1, 'initialize', ['protocolVersion' => '2024-11-05']);
    $init = mcpRead($pipes[1]);
    check(($init['result']['serverInfo']['name'] ?? '') === 'enrolment-sync', 'initialize should name the server');

    $note = json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], JSON_THROW_ON_ERROR);
    fwrite($pipes[0], 'Content-Length: ' . strlen($note) . "\r\n\r\n" . $note);
    mcpSend($pipes[0], 3, 'tools/list');
    $tools = mcpRead($pipes[1]);
    $names = array_column($tools['result']['tools'] ?? [], 'name');
    check($names === ['preview_import', 'apply_import'], 'tools should be preview_import and apply_import');

    mcpSend($pipes[0], 4, 'tools/call', [
        'name' => 'apply_import',
        'arguments' => [],
    ]);
    $refused = mcpRead($pipes[1]);
    check(($refused['result']['isError'] ?? false) === true, 'apply without a token is refused');
    check(str_contains((string) $refused['result']['content'][0]['text'], 'without a token'), 'refusal names the missing token');

    mcpSend($pipes[0], 5, 'tools/call', [
        'name' => 'preview_import',
        'arguments' => ['file' => dirname(__DIR__) . '/sample/enrolments_sample.csv'],
    ]);
    $preview = mcpRead($pipes[1]);
    check(($preview['result']['isError'] ?? true) === false, 'preview_import should succeed');
    $payload = json_decode((string) $preview['result']['content'][0]['text'], true);
    check(is_array($payload) && ($payload['summary']['create'] ?? 0) === 32, 'preview counts the sample creates');

    mcpSend($pipes[0], 6, 'tools/call', [
        'name' => 'apply_import',
        'arguments' => ['token' => $payload['token']],
    ]);
    $applied = mcpRead($pipes[1]);
    check(($applied['result']['isError'] ?? true) === false, 'apply_import should accept the preview token');
    check((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() === 32, 'MCP apply stores 32 rows');

    mcpSend($pipes[0], 7, 'tools/call', [
        'name' => 'apply_import',
        'arguments' => ['token' => $payload['token']],
    ]);
    $twice = mcpRead($pipes[1]);
    check(($twice['result']['isError'] ?? false) === true, 'the same token cannot be applied twice');
} finally {
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($proc);
    $pdo->exec('TRUNCATE enrolments, staged_rows, import_tokens');
}

fwrite(STDOUT, "OK\n");
