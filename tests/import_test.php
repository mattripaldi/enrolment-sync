<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/db.php';
require dirname(__DIR__) . '/src/sync.php';

const HEADER = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n";

function check(bool $ok, string $message): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function csvFile(string $body): string
{
    $path = tempnam(sys_get_temp_dir(), 'enrol');
    if ($path === false) {
        throw new RuntimeException('Could not create a temp file');
    }
    file_put_contents($path, $body);

    return $path;
}

function row(
    string $email,
    string $first,
    string $last,
    string $course,
    string $role,
    string $starts,
    string $ends,
    string $status,
    string $updated
): string {
    return implode(',', [$email, $first, $last, $course, $role, $starts, $ends, $status, $updated]) . "\n";
}

function cli(array $args, array $ini = [], ?string $stdoutPath = null): array
{
    $command = [PHP_BINARY];
    foreach ($ini as $key => $value) {
        $command[] = '-d';
        $command[] = $key . '=' . $value;
    }
    $command[] = dirname(__DIR__) . '/bin/sync';
    array_push($command, ...$args);

    $spec = [
        0 => ['pipe', 'r'],
        1 => $stdoutPath === null ? ['pipe', 'w'] : ['file', $stdoutPath, 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($command, $spec, $pipes, dirname(__DIR__));
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start the CLI');
    }
    fclose($pipes[0]);
    $out = $stdoutPath === null ? stream_get_contents($pipes[1]) : '';
    if ($stdoutPath === null) {
        fclose($pipes[1]);
    }
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    return [proc_close($proc), $out === false ? '' : $out, $err === false ? '' : $err];
}

function resetDb(PDO $pdo): void
{
    $pdo->exec('TRUNCATE enrolments, staged_rows, import_tokens');
}

function importDry(string $path): array
{
    [$code, $out, $err] = cli(['import', '--file', $path, '--dry-run', '--format=json']);
    check($code === 0, "dry-run failed: {$err}");
    assertLogged($err);
    $decoded = json_decode($out, true);
    check(is_array($decoded) && array_keys($decoded) === ['rows'], 'JSON shape must be {"rows":[...]}');
    $byLine = [];
    foreach ($decoded['rows'] as $row) {
        check(array_keys($row) === ['line', 'action', 'reason'], 'each row must be line, action, reason');
        check(is_int($row['line']), 'line must be an integer');
        $byLine[$row['line']] = $row;
    }

    return $byLine;
}

function assertLogged(string $stderr): void
{
    $lines = array_values(array_filter(explode("\n", trim($stderr)), static fn (string $line): bool => $line !== ''));
    check($lines !== [], 'import produced no log');
    $log = json_decode($lines[0], true);
    check(is_array($log) && ($log['batch_origin'] ?? '') === '0ba22bdb', 'import log missing batch origin');
}

function enrolment(PDO $pdo, string $email, string $course): ?array
{
    $stmt = $pdo->prepare(
        "SELECT email, first_name, last_name, course_code, role, status,
                to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS starts_utc,
                to_char(source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS updated_utc
         FROM enrolments WHERE email = ? AND course_code = ?"
    );
    $stmt->execute([$email, $course]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

$pdo = connect();
createSchema($pdo);
resetDb($pdo);

[$code, $out] = cli(['create-schema']);
check($code === 0 && str_contains($out, 'Schema ready'), 'create-schema should be repeatable');

$default = row(
    'a@b.co',
    'Ann',
    'Lee',
    'CS101',
    'student',
    '2026-03-01T09:00:00',
    '2026-11-01T17:00:00',
    'active',
    '2026-02-01T08:00:00'
);

$sample = dirname(__DIR__) . '/sample/enrolments_sample.csv';
$preview = importDry($sample);
check($preview[5]['action'] === 'skip' && $preview[5]['reason'] === 'invalid_email', 'bad email is invalid_email');
check($preview[10]['action'] === 'skip' && $preview[10]['reason'] === 'missing_field', 'empty last name is missing_field');
check($preview[15]['action'] === 'conflict' && $preview[15]['reason'] === 'role_conflict_in_file', 'user15 assistant conflicts');
check($preview[16]['action'] === 'conflict' && $preview[16]['reason'] === 'role_conflict_in_file', 'USER15 teacher conflicts');
check(count($preview) === 36, 'sample has 36 data rows');
$creates = count(array_filter($preview, static fn (array $row): bool => $row['action'] === 'create'));
check($creates === 32, 'sample dry-run creates 32 rows');
check((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() === 0, 'dry-run must not write enrolments');
check((int) $pdo->query('SELECT COUNT(*) FROM staged_rows')->fetchColumn() === 0, 'dry-run must not leave staged rows');

[$code, $out, $err] = cli(['import', '--file', $sample, '--format=json']);
check($code === 0, "apply failed: {$err}");
check((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() === 32, 'apply stores the 32 valid rows');
check(enrolment($pdo, 'user15@example.com', 'ENG120') === null, 'role conflict is not stored');
check(enrolment($pdo, 'user10@example.com', 'BIO150') === null, 'invalid row is not stored');
$stored = enrolment($pdo, 'user1@example.com', 'PHY210');
check($stored !== null && $stored['starts_utc'] === '2026-03-10 20:00:00', 'Auckland summer time is stored as UTC');
$obrien = enrolment($pdo, 'user13@example.com', 'ENG120');
check($obrien !== null && $obrien['last_name'] === "O'Brien", 'apostrophes in names are kept');

$again = importDry($sample);
$unchanged = count(array_filter($again, static fn (array $row): bool => $row['action'] === 'unchanged'));
check($unchanged === 32 && count(array_filter($again, static fn (array $row): bool => $row['action'] === 'create')) === 0, 'the same file twice changes nothing');
check((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() === 32, 'second dry-run still has 32 rows');

[$code] = cli(['import', '--file', $sample, '--format=text']);
check($code === 0, 'second apply should succeed');
check((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() === 32, 'second apply does not duplicate rows');

resetDb($pdo);

$newerLater = csvFile(HEADER . $default . row(
    'a@b.co',
    'Bea',
    'Lee',
    'CS101',
    'student',
    '2026-03-01T09:00:00',
    '2026-11-01T17:00:00',
    'active',
    '2026-05-01T08:00:00'
));
$dup = importDry($newerLater);
check($dup[1]['action'] === 'create' && $dup[1]['reason'] === 'ok', 'first duplicate wins');
check($dup[2]['action'] === 'skip' && $dup[2]['reason'] === 'duplicate_in_file', 'a newer later row is still a duplicate');
[$code] = cli(['import', '--file', $newerLater, '--format=json']);
check($code === 0, 'duplicate file should import');
$winner = enrolment($pdo, 'a@b.co', 'CS101');
check($winner !== null && $winner['first_name'] === 'Ann', 'the later newer name is not stored');
unlink($newerLater);

$olderLater = csvFile(HEADER . $default . row(
    'a@b.co',
    'Ann',
    'Lee',
    'CS101',
    'student',
    '2026-03-01T09:00:00',
    '2026-11-01T17:00:00',
    'active',
    '2026-01-01T08:00:00'
));
$staleFile = importDry($olderLater);
check($staleFile[2]['reason'] === 'stale_source' && $staleFile[1]['action'] === 'unchanged', 'an older later row is stale against the first row');
unlink($olderLater);

$roles = csvFile(HEADER . $default . row(
    'a@b.co',
    'Ann',
    'Lee',
    'CS101',
    'student',
    '2026-03-01T09:00:00',
    '2026-11-01T17:00:00',
    'active',
    '2026-03-01T08:00:00'
) . row(
    'a@b.co',
    'Ann',
    'Lee',
    'CS101',
    'teacher',
    '2026-03-01T09:00:00',
    '2026-11-01T17:00:00',
    'active',
    '2026-04-01T08:00:00'
));
$conflict = importDry($roles);
check(
    $conflict[1]['action'] === 'conflict'
    && $conflict[2]['action'] === 'conflict'
    && $conflict[3]['action'] === 'conflict',
    'every row in a role clash is a conflict, including duplicates'
);
[$code] = cli(['import', '--file', $roles, '--format=json']);
check($code === 0 && enrolment($pdo, 'a@b.co', 'CS101')['first_name'] === 'Ann', 'a conflict does not replace the stored row');
unlink($roles);

$staleDb = csvFile(HEADER . row(
    'a@b.co',
    'Newer',
    'Lee',
    'CS101',
    'teacher',
    '2026-03-01T09:00:00',
    '2026-11-01T17:00:00',
    'suspended',
    '2020-01-01T08:00:00'
));
$stalePreview = importDry($staleDb);
check($stalePreview[1]['action'] === 'skip' && $stalePreview[1]['reason'] === 'stale_source', 'older than the database is stale_source');
[$code] = cli(['import', '--file', $staleDb, '--format=json']);
check($code === 0 && enrolment($pdo, 'a@b.co', 'CS101')['first_name'] === 'Ann', 'stale data does not overwrite');
unlink($staleDb);

$update = csvFile(HEADER . row(
    'A@B.CO',
    'Ann  Marie',
    'Lee',
    'cs101',
    'teacher',
    '2026-03-01T09:00:00',
    '2026-11-01T17:00:00',
    'Active',
    '2026-06-01T08:00:00'
));
$updatePreview = importDry($update);
check($updatePreview[1]['action'] === 'update', 'a newer source with different fields is an update');
[$code] = cli(['import', '--file', $update, '--format=json']);
$updated = enrolment($pdo, 'a@b.co', 'CS101');
check(
    $code === 0
    && $updated !== null
    && $updated['first_name'] === 'Ann Marie'
    && $updated['role'] === 'teacher'
    && $updated['status'] === 'active'
    && $updated['course_code'] === 'CS101',
    'names, email, course, role and status are normalised on update'
);
unlink($update);

$sameInstant = csvFile(HEADER . row(
    'a@b.co',
    'Ann Marie',
    'Lee',
    'CS101',
    'teacher',
    '2026-03-01T09:00:00+13:00',
    '2026-11-01T17:00:00+13:00',
    'active',
    '2026-06-01T08:00:00+12:00'
));
$instant = importDry($sameInstant);
check($instant[1]['action'] === 'unchanged', 'an offset that is the same instant is unchanged');
unlink($sameInstant);

$winter = csvFile(HEADER . row(
    'winter@b.co',
    'Win',
    'Ter',
    'CS101',
    'student',
    '2026-07-01T09:00:00',
    '2026-07-02T09:00:00',
    'active',
    '2026-06-01T08:00:00'
));
[$code] = cli(['import', '--file', $winter, '--format=json']);
$winterRow = enrolment($pdo, 'winter@b.co', 'CS101');
check($code === 0 && $winterRow !== null && $winterRow['starts_utc'] === '2026-06-30 21:00:00', 'Auckland winter time is UTC+12');
unlink($winter);

$problems = csvFile(HEADER
    . row('', 'Ann', 'Lee', 'CS101', 'student', '2026-03-01T09:00:00', '2026-11-01T17:00:00', 'active', '2026-02-01T08:00:00')
    . row('bad', 'Ann', 'Lee', 'CS101', 'student', '2026-03-01T09:00:00', '2026-11-01T17:00:00', 'active', '2026-02-01T08:00:00')
    . row('c@b.co', 'Ann', 'Lee', 'CS101', 'marker', '2026-03-01T09:00:00', '2026-11-01T17:00:00', 'active', '2026-02-01T08:00:00')
    . row('d@b.co', 'Ann', 'Lee', 'CS101', 'student', '2026-02-31T09:00:00', '2026-11-01T17:00:00', 'active', '2026-02-01T08:00:00')
    . row('e@b.co', 'Ann', 'Lee', 'CS101', 'student', '2026-03-02T09:00:00', '2026-03-01T09:00:00', 'active', '2026-02-01T08:00:00')
    . row('f@b.co', 'Ann', 'Lee', 'CS101', 'student', '2026-03-01T09:00:00', '2026-03-01T09:00:00', 'active', '2026-02-01T08:00:00')
    . "\n"
    . row('g@b.co', 'Gina', 'Lee', 'CS102', 'student', '2026-03-01T09:00', '2026-11-01T17:00', 'active', '2026-02-01T08:00'));
$problemPreview = importDry($problems);
check($problemPreview[1]['reason'] === 'missing_field', 'empty email is missing_field');
check($problemPreview[2]['reason'] === 'invalid_email', 'malformed email is invalid_email');
check($problemPreview[3]['reason'] === 'missing_field', 'unknown role is missing_field');
check($problemPreview[4]['reason'] === 'bad_date', 'overflow dates are bad_date');
check($problemPreview[5]['reason'] === 'ends_before_start', 'end before start is rejected');
check($problemPreview[6]['action'] === 'create', 'equal start and end is valid');
check($problemPreview[7]['action'] === 'create', 'blank lines are not data rows and minutes-only times parse');
unlink($problems);

$alias = csvFile(
    "email_address,firstname,lastname,course,role,start,end,status,updated_at,notes\n"
    . "h@b.co,Hana,Lee,bio150,Assistant,2026-03-01 09:00:00,2026-11-01 17:00:00,suspended,2026-02-01 08:00:00,\"hello, notes\"\n"
);
$aliasPreview = importDry($alias);
check($aliasPreview[1]['action'] === 'create', 'header aliases and a notes column are accepted');
unlink($alias);

$missingCols = csvFile("email,first_name\n");
[$code, $out, $err] = cli(['import', '--file', $missingCols, '--dry-run', '--format=json']);
check($code === 1 && str_contains($err, 'missing required columns') && $out === '', 'a bad header fails the file');
unlink($missingCols);

[$code, $out, $err] = cli(['import', '--file', '/tmp/does-not-exist-enrolments.csv', '--dry-run']);
check($code === 1 && str_contains($err, 'File not found') && $out === '', 'missing file is an error');

[$code, $out, $err] = cli(['import', '--format=xml']);
check($code === 1 && str_contains($err, 'Missing --file'), 'missing --file is an error');

[$code, , $err] = cli(['import', '--file', $sample, '--format=xml']);
check($code === 1 && str_contains($err, 'Format must be json or text'), 'bad format is an error');

[$code] = cli(['nope']);
check($code === 1, 'unknown command is an error');

$headerOnly = csvFile(HEADER);
$empty = importDry($headerOnly);
check($empty === [], 'a header-only file has no rows');
unlink($headerOnly);

$locked = $pdo->query('SELECT pg_try_advisory_lock(' . SYNC_IMPORT_LOCK . ')')->fetchColumn();
check($locked === true, 'test could not take the import lock');
try {
    [$code, , $err] = cli(['import', '--file', $sample, '--dry-run', '--format=json']);
    check($code === 1 && str_contains($err, 'already running'), 'a second import fails while the lock is held');
} finally {
    $pdo->query('SELECT pg_advisory_unlock(' . SYNC_IMPORT_LOCK . ')');
}

$previewPath = csvFile(HEADER . row(
    '=a@b.co',
    'Ann',
    'Lee',
    'CS101',
    'student',
    'not-a-date',
    '2026-11-01T17:00:00',
    'active',
    '2026-02-01T08:00:00'
));
$apiPreview = previewFile($pdo, $previewPath, 10);
check($apiPreview['summary']['skip'] === 1, 'preview summary counts skips');
$rejects = fopen('php://temp', 'w+');
writeRejects($pdo, $apiPreview['token'], $rejects);
rewind($rejects);
$rejectText = stream_get_contents($rejects);
fclose($rejects);
check(is_string($rejectText) && str_contains($rejectText, "'=a@b.co"), 'rejects keep the original email and neutralise spreadsheet formulas');
try {
    applyFile($pdo, 'nope');
    check(false, 'a bad token must be refused');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'Preview the file'), 'bad token explains that a preview is required');
}
$applied = applyFile($pdo, $apiPreview['token']);
check($applied['applied'] === true && $applied['summary']['skip'] === 1, 'apply returns the preview summary');
try {
    applyFile($pdo, $apiPreview['token']);
    check(false, 'a token cannot be applied twice');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'already applied'), 'second apply is refused');
}
unlink($previewPath);

$large = tempnam(sys_get_temp_dir(), 'large');
check($large !== false, 'temp file');
$handle = fopen($large, 'w');
fwrite($handle, HEADER);
for ($i = 1; $i <= 200000; $i++) {
    fwrite($handle, "bulk{$i}@example.com,Ann,Lee,B{$i},student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00\n");
}
fclose($handle);
[$code, , $err] = cli(
    ['import', '--file', $large, '--format=json'],
    ['memory_limit' => '128M'],
    '/dev/null'
);
check($code === 0, "200k import failed: {$err}");
check((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() === 200002, '200k rows are stored on top of the existing two');
[$code, , $err] = cli(
    ['import', '--file', $large, '--dry-run', '--format=json'],
    ['memory_limit' => '128M'],
    '/dev/null'
);
check($code === 0, "200k dry-run failed: {$err}");
check((int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn() === 200002, '200k dry-run does not add rows');
unlink($large);
resetDb($pdo);

fwrite(STDOUT, "OK\n");
