<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/db.php';
require dirname(__DIR__) . '/src/sync.php';

function mcpSend(array $message): void
{
    $json = json_encode($message, JSON_THROW_ON_ERROR);
    fwrite(STDOUT, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
    fflush(STDOUT);
}

function mcpTools(): array
{
    return [
        [
            'name' => 'preview_import',
            'description' => 'Preview an enrolment CSV and return a token. apply_import refuses to run without that token.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'file' => ['type' => 'string', 'description' => 'Path to the CSV file'],
                ],
                'required' => ['file'],
                'additionalProperties' => false,
            ],
        ],
        [
            'name' => 'apply_import',
            'description' => 'Apply a preview. Refuses unless preview_import issued the token for that file.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'token' => ['type' => 'string'],
                ],
                'required' => ['token'],
                'additionalProperties' => false,
            ],
        ],
    ];
}

function mcpCall(string $name, array $arguments): array
{
    if ($name === 'preview_import') {
        $file = (string) ($arguments['file'] ?? '');
        if ($file === '') {
            throw new RuntimeException('file is required');
        }
        $preview = previewFile(connect(), $file, 300);

        return [
            'content' => [['type' => 'text', 'text' => json_encode($preview, JSON_THROW_ON_ERROR)]],
            'isError' => false,
        ];
    }

    if ($name === 'apply_import') {
        $token = (string) ($arguments['token'] ?? '');
        if ($token === '') {
            throw new RuntimeException('apply_import refuses to run without a token from preview_import');
        }
        $result = applyFile(connect(), $token);

        return [
            'content' => [['type' => 'text', 'text' => json_encode($result, JSON_THROW_ON_ERROR)]],
            'isError' => false,
        ];
    }

    throw new RuntimeException('Unknown tool: ' . $name);
}

while (true) {
    $length = null;
    $line = '';
    while (($line = fgets(STDIN)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($line === '') {
            break;
        }
        if (stripos($line, 'Content-Length:') === 0) {
            $length = (int) trim(substr($line, 15));
        }
    }
    if ($line === false || $length === null) {
        break;
    }

    $body = $length === 0 ? '' : fread(STDIN, $length);
    if ($body === false || strlen($body) !== $length) {
        break;
    }

    $message = json_decode($body, true);
    if (!is_array($message) || !array_key_exists('id', $message) || $message['id'] === null) {
        continue;
    }

    $id = $message['id'];
    $method = (string) ($message['method'] ?? '');
    $params = is_array($message['params'] ?? null) ? $message['params'] : [];

    try {
        if ($method === 'initialize') {
            $result = [
                'protocolVersion' => (string) ($params['protocolVersion'] ?? '2024-11-05'),
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1'],
            ];
        } elseif ($method === 'tools/list') {
            $result = ['tools' => mcpTools()];
        } elseif ($method === 'tools/call') {
            $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $result = mcpCall((string) ($params['name'] ?? ''), $arguments);
        } elseif ($method === 'ping') {
            $result = new stdClass();
        } else {
            throw new RuntimeException('Unknown method: ' . $method);
        }
        mcpSend(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    } catch (Throwable $error) {
        if ($method === 'tools/call') {
            mcpSend([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'content' => [['type' => 'text', 'text' => $error->getMessage()]],
                    'isError' => true,
                ],
            ]);
            continue;
        }
        mcpSend([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32000, 'message' => $error->getMessage()],
        ]);
    }
}
