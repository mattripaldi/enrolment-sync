<?php

declare(strict_types=1);

const SYNC_IMPORT_LOCK = 804218070;

function importLog(array $fields): void
{
    $fields['batch_origin'] = '0ba22bdb';
    file_put_contents('php://stderr', json_encode($fields, JSON_THROW_ON_ERROR) . "\n");
}

function dbBool(mixed $value): bool
{
    return $value === true || $value === 1 || $value === '1' || $value === 't';
}

function assertToken(string $token): void
{
    if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
        throw new RuntimeException('Unknown preview token. Preview the file before applying it.');
    }
}

function withImportLock(PDO $pdo, callable $work): mixed
{
    $locked = $pdo->query('SELECT pg_try_advisory_lock(' . SYNC_IMPORT_LOCK . ')')->fetchColumn();
    if (!dbBool($locked)) {
        throw new RuntimeException('Another import is already running');
    }

    try {
        return $work();
    } finally {
        $pdo->query('SELECT pg_advisory_unlock(' . SYNC_IMPORT_LOCK . ')');
    }
}

function canonHeader(string $header): string
{
    $key = strtolower(trim($header));
    $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? $key;
    $key = trim($key, '_');
    $aliases = [
        'e_mail' => 'email',
        'email_address' => 'email',
        'firstname' => 'first_name',
        'first' => 'first_name',
        'lastname' => 'last_name',
        'last' => 'last_name',
        'course' => 'course_code',
        'course_id' => 'course_code',
        'start' => 'starts_at',
        'start_date' => 'starts_at',
        'end' => 'ends_at',
        'end_date' => 'ends_at',
        'updated_at' => 'source_updated_at',
        'source_updated' => 'source_updated_at',
    ];

    return $aliases[$key] ?? $key;
}

function csvCell(array $row, array $index, string $key): string
{
    $value = $row[$index[$key]] ?? '';

    return trim((string) $value);
}

function normaliseName(string $name): string
{
    $name = preg_replace('/\s+/u', ' ', trim($name));

    return $name ?? '';
}

function normaliseEmail(string $email): ?string
{
    $email = strtolower(trim($email));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }

    return $email;
}

function normaliseCourse(string $code): string
{
    return strtoupper(trim($code));
}

function parseWhen(string $value): ?DateTimeImmutable
{
    $zone = new DateTimeZone('Pacific/Auckland');
    foreach (['Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value, $zone);
        if ($parsed instanceof DateTimeImmutable && $parsed->format($format) === $value) {
            return $parsed;
        }
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $value) === 1) {
        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }

    return null;
}

function sqlTime(DateTimeImmutable $time): string
{
    return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
}

function rowIsBlank(array $row): bool
{
    foreach ($row as $cell) {
        if ($cell !== null && trim((string) $cell) !== '') {
            return false;
        }
    }

    return true;
}

function validateRow(array $row, array $index): array
{
    $keys = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];
    $raw = [];
    foreach ($keys as $key) {
        $raw[$key] = csvCell($row, $index, $key);
    }

    $parsed = [
        'email' => '',
        'first_name' => '',
        'last_name' => '',
        'course_code' => '',
        'role' => '',
        'starts_at' => null,
        'ends_at' => null,
        'status' => '',
        'source_updated_at' => null,
        'action' => 'skip',
        'reason' => 'missing_field',
        'raw' => json_encode($raw, JSON_THROW_ON_ERROR),
    ];

    foreach ($raw as $value) {
        if ($value === '') {
            return $parsed;
        }
    }

    $email = normaliseEmail($raw['email']);
    if ($email === null) {
        $parsed['reason'] = 'invalid_email';

        return $parsed;
    }

    $role = strtolower($raw['role']);
    $status = strtolower($raw['status']);
    if (
        !in_array($role, ['student', 'teacher', 'assistant'], true)
        || !in_array($status, ['active', 'suspended'], true)
    ) {
        return $parsed;
    }

    $starts = parseWhen($raw['starts_at']);
    $ends = parseWhen($raw['ends_at']);
    $updated = parseWhen($raw['source_updated_at']);
    if ($starts === null || $ends === null || $updated === null) {
        $parsed['reason'] = 'bad_date';

        return $parsed;
    }

    $parsed['email'] = $email;
    $parsed['first_name'] = normaliseName($raw['first_name']);
    $parsed['last_name'] = normaliseName($raw['last_name']);
    $parsed['course_code'] = normaliseCourse($raw['course_code']);
    $parsed['role'] = $role;
    $parsed['status'] = $status;
    $parsed['starts_at'] = sqlTime($starts);
    $parsed['ends_at'] = sqlTime($ends);
    $parsed['source_updated_at'] = sqlTime($updated);

    if ($ends < $starts) {
        $parsed['reason'] = 'ends_before_start';

        return $parsed;
    }

    $parsed['action'] = 'pending';
    $parsed['reason'] = 'ok';

    return $parsed;
}

function openCsv(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('File not found: ' . $path);
    }
    if (!is_readable($path)) {
        throw new RuntimeException('File is not readable: ' . $path);
    }

    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('File is not readable: ' . $path);
    }

    $header = fgetcsv($handle);
    if ($header === false || $header === [null]) {
        fclose($handle);
        throw new RuntimeException('CSV has no header row');
    }

    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? (string) $header[0];
    $index = [];
    foreach ($header as $position => $name) {
        if ($name === null) {
            continue;
        }
        $key = canonHeader((string) $name);
        if ($key !== '' && !isset($index[$key])) {
            $index[$key] = (int) $position;
        }
    }

    $required = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];
    $missing = array_values(array_filter(
        $required,
        static fn (string $key): bool => !isset($index[$key])
    ));
    if ($missing !== []) {
        fclose($handle);
        throw new RuntimeException('CSV is missing required columns: ' . implode(', ', $missing));
    }

    return [$handle, $index];
}

function insertBatch(PDO $pdo, string $token, array $rows): void
{
    if ($rows === []) {
        return;
    }

    $values = [];
    $params = [];
    foreach ($rows as $row) {
        $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))';
        array_push(
            $params,
            $token,
            $row['line'],
            $row['email'],
            $row['first_name'],
            $row['last_name'],
            $row['course_code'],
            $row['role'],
            $row['starts_at'],
            $row['ends_at'],
            $row['status'],
            $row['source_updated_at'],
            $row['action'],
            $row['reason'],
            $row['raw']
        );
    }

    $sql = 'INSERT INTO staged_rows (
        token, line, email, first_name, last_name, course_code, role,
        starts_at, ends_at, status, source_updated_at, action, reason, raw
    ) VALUES ' . implode(', ', $values);
    $pdo->prepare($sql)->execute($params);
}

function classify(PDO $pdo, string $token): void
{
    // First row wins. A later row is stale_source only when its source_updated_at is older.
    $pdo->prepare(
        "UPDATE staged_rows AS i
         SET action = 'conflict', reason = 'role_conflict_in_file'
         WHERE i.token = ?
           AND i.action = 'pending'
           AND EXISTS (
             SELECT 1 FROM staged_rows AS o
             WHERE o.token = i.token
               AND o.action = 'pending'
               AND o.email = i.email
               AND o.course_code = i.course_code
               AND o.role <> i.role
           )"
    )->execute([$token]);

    $pdo->prepare(
        "WITH firsts AS (
            SELECT DISTINCT ON (email, course_code, role)
                   line, email, course_code, role, source_updated_at
            FROM staged_rows
            WHERE token = ? AND action = 'pending'
            ORDER BY email, course_code, role, line
         )
         UPDATE staged_rows AS i
         SET action = 'skip',
             reason = CASE
                 WHEN i.source_updated_at < f.source_updated_at THEN 'stale_source'
                 ELSE 'duplicate_in_file'
             END
         FROM firsts AS f
         WHERE i.token = ?
           AND i.action = 'pending'
           AND i.email = f.email
           AND i.course_code = f.course_code
           AND i.role = f.role
           AND i.line <> f.line"
    )->execute([$token, $token]);

    $pdo->prepare(
        "UPDATE staged_rows AS i
         SET action = 'skip', reason = 'stale_source'
         FROM enrolments AS e
         WHERE i.token = ?
           AND i.action = 'pending'
           AND e.email = i.email
           AND e.course_code = i.course_code
           AND i.source_updated_at < e.source_updated_at"
    )->execute([$token]);

    $pdo->prepare(
        "UPDATE staged_rows AS i
         SET action = 'unchanged', reason = 'ok'
         FROM enrolments AS e
         WHERE i.token = ?
           AND i.action = 'pending'
           AND e.email = i.email
           AND e.course_code = i.course_code
           AND i.first_name = e.first_name
           AND i.last_name = e.last_name
           AND i.role = e.role
           AND i.starts_at = e.starts_at
           AND i.ends_at = e.ends_at
           AND i.status = e.status
           AND i.source_updated_at = e.source_updated_at"
    )->execute([$token]);

    $pdo->prepare(
        "UPDATE staged_rows AS i
         SET action = 'update', reason = 'ok'
         WHERE i.token = ?
           AND i.action = 'pending'
           AND EXISTS (
             SELECT 1 FROM enrolments AS e
             WHERE e.email = i.email AND e.course_code = i.course_code
           )"
    )->execute([$token]);

    $pdo->prepare(
        "UPDATE staged_rows SET action = 'create', reason = 'ok' WHERE token = ? AND action = 'pending'"
    )->execute([$token]);

    $left = $pdo->prepare("SELECT COUNT(*) FROM staged_rows WHERE token = ? AND action = 'pending'");
    $left->execute([$token]);
    if ((int) $left->fetchColumn() > 0) {
        throw new RuntimeException('Import failed to classify every row');
    }
}

function stageImport(PDO $pdo, string $path): string
{
    [$handle, $index] = openCsv($path);
    $token = bin2hex(random_bytes(16));

    try {
        // shortcut: previews older than a day are deleted on the next import.
        $pdo->exec(
            "DELETE FROM staged_rows WHERE token IN (
                SELECT token FROM import_tokens WHERE created_at < now() - interval '1 day'
            )"
        );
        $pdo->exec("DELETE FROM import_tokens WHERE created_at < now() - interval '1 day'");

        $batch = [];
        $line = 0;
        while (($row = fgetcsv($handle)) !== false) {
            if (rowIsBlank($row)) {
                continue;
            }
            $width = 0;
            foreach ($row as $cell) {
                $width += strlen((string) $cell);
            }
            if ($width > 1000000) {
                throw new RuntimeException('Malformed CSV: a row is too large');
            }

            $line++;
            $validated = validateRow($row, $index);
            $validated['line'] = $line;
            $batch[] = $validated;
            if (count($batch) >= 200) {
                insertBatch($pdo, $token, $batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            insertBatch($pdo, $token, $batch);
        }

        classify($pdo, $token);
        $pdo->prepare('INSERT INTO import_tokens (token) VALUES (?)')->execute([$token]);
    } finally {
        fclose($handle);
    }

    return $token;
}

function summary(PDO $pdo, string $token): array
{
    $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'conflict' => 0];
    $stmt = $pdo->prepare('SELECT action, COUNT(*) AS n FROM staged_rows WHERE token = ? GROUP BY action');
    $stmt->execute([$token]);
    while ($row = $stmt->fetch()) {
        if (isset($counts[$row['action']])) {
            $counts[$row['action']] = (int) $row['n'];
        }
    }

    return $counts;
}

function writeReport(PDO $pdo, string $token, string $format, mixed $out): void
{
    assertToken($token);
    if ($format !== 'json' && $format !== 'text') {
        throw new RuntimeException('Format must be json or text');
    }

    $pdo->exec(
        'DECLARE sync_report CURSOR FOR SELECT line, action, reason, email, course_code, role
         FROM staged_rows WHERE token = ' . $pdo->quote($token) . ' ORDER BY line'
    );

    if ($format === 'json') {
        fwrite($out, '{"rows":[');
    }

    $first = true;
    $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'conflict' => 0];
    while (true) {
        $chunk = $pdo->query('FETCH 200 FROM sync_report')->fetchAll();
        if ($chunk === []) {
            break;
        }
        foreach ($chunk as $row) {
            $action = (string) $row['action'];
            if (isset($counts[$action])) {
                $counts[$action]++;
            }
            if ($format === 'json') {
                if (!$first) {
                    fwrite($out, ',');
                }
                $first = false;
                fwrite($out, json_encode([
                    'line' => (int) $row['line'],
                    'action' => $action,
                    'reason' => $row['reason'],
                ], JSON_THROW_ON_ERROR));
                continue;
            }

            fwrite($out, implode("\t", [
                (string) $row['line'],
                $action,
                (string) $row['reason'],
                (string) $row['email'],
                (string) $row['course_code'],
                (string) $row['role'],
            ]) . "\n");
        }
    }
    $pdo->exec('CLOSE sync_report');

    if ($format === 'json') {
        fwrite($out, "]}\n");

        return;
    }

    fwrite($out, sprintf(
        "create: %d, update: %d, unchanged: %d, skip: %d, conflict: %d\n",
        $counts['create'],
        $counts['update'],
        $counts['unchanged'],
        $counts['skip'],
        $counts['conflict']
    ));
}

function applyStaged(PDO $pdo, string $token, bool $keep): void
{
    assertToken($token);
    $stmt = $pdo->prepare('SELECT used FROM import_tokens WHERE token = ?');
    $stmt->execute([$token]);
    $found = $stmt->fetch();
    if ($found === false) {
        throw new RuntimeException('Unknown preview token. Preview the file before applying it.');
    }
    if (dbBool($found['used'])) {
        throw new RuntimeException('This preview was already applied.');
    }

    $pdo->prepare(
        "INSERT INTO enrolments (
            email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at
         )
         SELECT email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at
         FROM staged_rows
         WHERE token = ? AND action = 'create'"
    )->execute([$token]);

    $pdo->prepare(
        "UPDATE enrolments AS e
         SET first_name = i.first_name,
             last_name = i.last_name,
             role = i.role,
             starts_at = i.starts_at,
             ends_at = i.ends_at,
             status = i.status,
             source_updated_at = i.source_updated_at
         FROM staged_rows AS i
         WHERE i.token = ?
           AND i.action = 'update'
           AND e.email = i.email
           AND e.course_code = i.course_code"
    )->execute([$token]);

    if ($keep) {
        $pdo->prepare('UPDATE import_tokens SET used = TRUE WHERE token = ?')->execute([$token]);

        return;
    }

    $pdo->prepare('DELETE FROM staged_rows WHERE token = ?')->execute([$token]);
    $pdo->prepare('DELETE FROM import_tokens WHERE token = ?')->execute([$token]);
}

function runImport(PDO $pdo, string $path, bool $dryRun, string $format, mixed $out): void
{
    if ($format !== 'json' && $format !== 'text') {
        throw new RuntimeException('Format must be json or text');
    }

    importLog(['event' => 'import', 'dry_run' => $dryRun, 'file' => $path]);

    withImportLock($pdo, static function () use ($pdo, $path, $dryRun, $format, $out): void {
        $pdo->beginTransaction();
        $tmp = fopen('php://temp', 'w+');
        if ($tmp === false) {
            $pdo->rollBack();
            throw new RuntimeException('Could not buffer the report');
        }

        try {
            $token = stageImport($pdo, $path);
            writeReport($pdo, $token, $format, $tmp);
            if ($dryRun) {
                $pdo->rollBack();
            } else {
                applyStaged($pdo, $token, false);
                $pdo->commit();
            }
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fclose($tmp);
            throw $error;
        }

        rewind($tmp);
        stream_copy_to_stream($tmp, $out);
        fclose($tmp);
    });
}

function previewFile(PDO $pdo, string $path, int $limit): array
{
    if ($limit < 1) {
        $limit = 1;
    }

    importLog(['event' => 'preview', 'file' => $path]);

    return withImportLock($pdo, static function () use ($pdo, $path, $limit): array {
        $pdo->beginTransaction();
        try {
            $token = stageImport($pdo, $path);
            $rows = previewRows($pdo, $token, $limit);
            $payload = [
                'token' => $token,
                'summary' => summary($pdo, $token),
                'rows' => $rows,
            ];
            $pdo->commit();

            return $payload;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    });
}

function previewRows(PDO $pdo, string $token, int $limit): array
{
    $stmt = $pdo->prepare(
        "SELECT line, action, reason, email, first_name, last_name, course_code, role, status,
                to_char(starts_at AT TIME ZONE 'Pacific/Auckland', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS starts_at,
                to_char(ends_at AT TIME ZONE 'Pacific/Auckland', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS ends_at,
                to_char(source_updated_at AT TIME ZONE 'Pacific/Auckland', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS source_updated_at
         FROM staged_rows
         WHERE token = ?
         ORDER BY line
         LIMIT ?"
    );
    $stmt->bindValue(1, $token);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();

    $rows = [];
    while ($row = $stmt->fetch()) {
        $row['line'] = (int) $row['line'];
        $rows[] = $row;
    }

    return $rows;
}

function applyFile(PDO $pdo, string $token): array
{
    assertToken($token);
    importLog(['event' => 'apply', 'token' => $token]);

    return withImportLock($pdo, static function () use ($pdo, $token): array {
        $pdo->beginTransaction();
        try {
            $counts = summary($pdo, $token);
            applyStaged($pdo, $token, true);
            $pdo->commit();

            return ['applied' => true, 'summary' => $counts];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    });
}

function csvSafe(string $value): string
{
    if ($value !== '' && str_contains('=+-@', $value[0])) {
        return "'" . $value;
    }

    return $value;
}

function writeRejects(PDO $pdo, string $token, mixed $out): void
{
    assertToken($token);
    $exists = $pdo->prepare('SELECT 1 FROM import_tokens WHERE token = ?');
    $exists->execute([$token]);
    if ($exists->fetch() === false) {
        throw new RuntimeException('Unknown preview token. Preview the file before applying it.');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        fputcsv($out, [
            'line',
            'reason',
            'email',
            'first_name',
            'last_name',
            'course_code',
            'role',
            'starts_at',
            'ends_at',
            'status',
            'source_updated_at',
        ]);

        $pdo->exec(
            'DECLARE sync_rejects CURSOR FOR SELECT line, reason, raw FROM staged_rows WHERE token = '
            . $pdo->quote($token)
            . " AND action IN ('skip', 'conflict') ORDER BY line"
        );

        while (true) {
            $chunk = $pdo->query('FETCH 200 FROM sync_rejects')->fetchAll();
            if ($chunk === []) {
                break;
            }
            foreach ($chunk as $row) {
                $raw = json_decode((string) $row['raw'], true);
                if (!is_array($raw)) {
                    $raw = [];
                }
                fputcsv($out, [
                    $row['line'],
                    $row['reason'],
                    csvSafe((string) ($raw['email'] ?? '')),
                    csvSafe((string) ($raw['first_name'] ?? '')),
                    csvSafe((string) ($raw['last_name'] ?? '')),
                    csvSafe((string) ($raw['course_code'] ?? '')),
                    csvSafe((string) ($raw['role'] ?? '')),
                    csvSafe((string) ($raw['starts_at'] ?? '')),
                    csvSafe((string) ($raw['ends_at'] ?? '')),
                    csvSafe((string) ($raw['status'] ?? '')),
                    csvSafe((string) ($raw['source_updated_at'] ?? '')),
                ]);
            }
        }
        $pdo->exec('CLOSE sync_rejects');
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}
