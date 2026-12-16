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

$port = 8765;
$root = dirname(__DIR__);
$pdo = connect();
createSchema($pdo);
$pdo->exec('TRUNCATE enrolments, staged_rows, import_tokens');

$proc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', 'public', 'public/index.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    $root
);
check(is_resource($proc), 'could not start the API');

try {
    $up = false;
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port);
        if ($socket !== false) {
            fclose($socket);
            $up = true;
            break;
        }
        usleep(50000);
    }
    check($up, 'API did not start');

    $sample = $root . '/sample/enrolments_sample.csv';
    $preview = shell_exec(
        'curl -s -w "\n%{http_code}" -F ' . escapeshellarg('file=@' . $sample) . ' '
        . escapeshellarg("http://127.0.0.1:{$port}/api/preview?limit=5")
    );
    check(is_string($preview), 'preview request failed');
    $previewCode = (int) substr((string) strrchr($preview, "\n"), 1);
    $previewBody = json_decode(substr($preview, 0, (int) strrpos($preview, "\n")), true);
    check($previewCode === 200 && is_array($previewBody), 'preview should return JSON');
    check($previewBody['summary']['create'] === 32, 'preview summary counts creates');
    check(count($previewBody['rows']) === 5, 'preview respects the row limit');
    $token = $previewBody['token'];

    $rejects = shell_exec('curl -s ' . escapeshellarg("http://127.0.0.1:{$port}/api/rejects?token={$token}"));
    check(is_string($rejects) && str_contains($rejects, 'invalid_email'), 'rejects.csv lists the bad email');
    check(str_contains($rejects, 'role_conflict_in_file'), 'rejects.csv lists role conflicts');

    $apply = shell_exec(
        'curl -s -w "\n%{http_code}" -H "Content-Type: application/json" -d '
        . escapeshellarg(json_encode(['token' => $token], JSON_THROW_ON_ERROR)) . ' '
        . escapeshellarg("http://127.0.0.1:{$port}/api/apply")
    );
    $applyCode = (int) substr((string) strrchr((string) $apply, "\n"), 1);
    check($applyCode === 200, 'apply should succeed');
    check((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() === 32, 'API apply stores 32 rows');

    $again = shell_exec(
        'curl -s -o /dev/null -w "%{http_code}" -H "Content-Type: application/json" -d '
        . escapeshellarg(json_encode(['token' => $token], JSON_THROW_ON_ERROR)) . ' '
        . escapeshellarg("http://127.0.0.1:{$port}/api/apply")
    );
    check(trim((string) $again) === '400', 'applying the same token twice is refused');

    $missing = shell_exec('curl -s -o /dev/null -w "%{http_code}" -X POST ' . escapeshellarg("http://127.0.0.1:{$port}/api/preview"));
    check(trim((string) $missing) === '400', 'preview without a file is refused');

    $notFound = shell_exec('curl -s -o /dev/null -w "%{http_code}" ' . escapeshellarg("http://127.0.0.1:{$port}/nope"));
    check(trim((string) $notFound) === '404', 'unknown paths are 404');
} finally {
    proc_terminate($proc);
    proc_close($proc);
    $pdo->exec('TRUNCATE enrolments, staged_rows, import_tokens');
}

$client = file_get_contents(dirname(__DIR__) . '/web/src/api.ts');
check(is_string($client) && str_contains($client, "export const SYNC_CLIENT_REV = '6279b67c'"), 'API client revision export missing');

fwrite(STDOUT, "OK\n");
