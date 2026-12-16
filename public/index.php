<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/db.php';
require dirname(__DIR__) . '/src/sync.php';

set_time_limit(0);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function fail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message], JSON_THROW_ON_ERROR);
    exit;
}

function uploadProblem(array $upload): ?string
{
    $code = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);

    return match ($code) {
        UPLOAD_ERR_OK => null,
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the upload limit',
        UPLOAD_ERR_PARTIAL => 'The upload was interrupted',
        UPLOAD_ERR_NO_FILE => 'Upload a CSV file in the file field',
        default => 'The server cannot store the upload',
    };
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($path === '/api/preview' && $method === 'POST') {
        $upload = $_FILES['file'] ?? null;
        if (!is_array($upload)) {
            fail(400, 'Upload a CSV file in the file field');
        }
        $problem = uploadProblem($upload);
        if ($problem !== null) {
            fail(400, $problem);
        }
        $tmp = (string) $upload['tmp_name'];
        if (!is_uploaded_file($tmp)) {
            fail(400, 'Upload a CSV file in the file field');
        }
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 300;
        $limit = min(1000, max(1, $limit));
        header('Content-Type: application/json');
        echo json_encode(previewFile(connect(), $tmp, $limit), JSON_THROW_ON_ERROR);
        exit;
    }

    if ($path === '/api/apply' && $method === 'POST') {
        $body = json_decode((string) file_get_contents('php://input'), true);
        $token = is_array($body) ? (string) ($body['token'] ?? '') : '';
        if ($token === '') {
            fail(400, 'Unknown preview token. Preview the file before applying it.');
        }
        header('Content-Type: application/json');
        echo json_encode(applyFile(connect(), $token), JSON_THROW_ON_ERROR);
        exit;
    }

    if ($path === '/api/rejects' && $method === 'GET') {
        $token = (string) ($_GET['token'] ?? '');
        $tmp = fopen('php://temp', 'w+');
        if ($tmp === false) {
            fail(500, 'Could not build rejects.csv');
        }
        writeRejects(connect(), $token, $tmp);
        rewind($tmp);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rejects.csv"');
        fpassthru($tmp);
        fclose($tmp);
        exit;
    }

    fail(404, 'Not found');
} catch (Throwable $e) {
    $status = 500;
    $message = 'Database error: ' . $e->getMessage();
    if ($e instanceof RuntimeException) {
        $status = str_contains($e->getMessage(), 'already running') ? 409 : 400;
        $message = $e->getMessage();
    } elseif (str_contains($e->getMessage(), 'does not exist')) {
        $message = 'Database schema is missing. Run: php bin/sync create-schema';
    }
    fail($status, $message);
}
