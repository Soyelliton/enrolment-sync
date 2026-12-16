<?php

declare(strict_types=1);

use EnrolmentSync\Import\Apply\ImportApplier;
use EnrolmentSync\Import\Classification\DatabaseDiffEngine;
use EnrolmentSync\Import\Classification\InFileClassifier;
use EnrolmentSync\Import\Csv\CsvReader;
use EnrolmentSync\Import\Preview\ImportPreviewService;
use EnrolmentSync\Import\Validation\EmailNormalizer;
use EnrolmentSync\Import\Validation\LocalDateTimeParser;
use EnrolmentSync\Import\Validation\NameNormalizer;
use EnrolmentSync\Import\Validation\RowValidator;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;

require_once dirname(__DIR__) . '/vendor/autoload.php';

header('Access-Control-Allow-Origin: ' . (
    getenv('API_ALLOWED_ORIGIN') ?: 'http://localhost:5173'
));
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');
header('Access-Control-Max-Age: 86400');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (!is_string($path)) {
    $path = '/';
}

/**
 * Send a JSON response and terminate the request.
 */
function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        $data,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
    );

    exit;
}

/**
 * Send a standard API error response.
 */
function errorResponse(
    string $message,
    int $status,
    array $details = [],
): never {
    jsonResponse(
        array_merge([
            'error' => $message,
        ], $details),
        $status
    );
}

/**
 * Decode a PostgreSQL JSON/JSONB value.
 */
function decodeJsonValue(mixed $value): mixed
{
    if ($value === null) {
        return null;
    }

    if (is_array($value)) {
        return $value;
    }

    return json_decode(
        (string) $value,
        true,
        512,
        JSON_THROW_ON_ERROR
    );
}

/**
 * Validate and return a positive import batch ID.
 */
function getBatchId(string $value): int
{
    $batchId = filter_var($value, FILTER_VALIDATE_INT);

    if ($batchId === false || $batchId <= 0) {
        errorResponse('Invalid import batch ID.', 400);
    }

    return $batchId;
}

/**
 * Create the shared application services.
 */
function createApplicationServices(): array
{
    $pdo = ConnectionFactory::create();

    $csvReader = new CsvReader();

    $rowValidator = new RowValidator(
        new EmailNormalizer(),
        new NameNormalizer(),
        new LocalDateTimeParser(),
    );

    $inFileClassifier = new InFileClassifier($pdo);

    $databaseDiffEngine = new DatabaseDiffEngine($pdo);

    $previewService = new ImportPreviewService(
        $pdo,
        $csvReader,
        $rowValidator,
        $inFileClassifier,
        $databaseDiffEngine,
    );

    $applier = new ImportApplier($pdo);

    return [
        'pdo' => $pdo,
        'preview' => $previewService,
        'applier' => $applier,
    ];
}

/**
 * Handle CORS preflight requests.
 */
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Health check does not require a database connection.
 */
if ($method === 'GET' && $path === '/health') {
    jsonResponse([
        'status' => 'ok',
        'service' => 'enrolment-sync-api',
    ]);
}

/**
 * Reject unsupported routes before creating application services.
 */
if (
    !in_array($method, ['GET', 'POST'], true)
    || !str_starts_with($path, '/api/')
) {
    errorResponse('Not found.', 404);
}

try {
    $services = createApplicationServices();

    /** @var PDO $pdo */
    $pdo = $services['pdo'];

    /** @var ImportPreviewService $previewService */
    $previewService = $services['preview'];

    /** @var ImportApplier $applier */
    $applier = $services['applier'];

    /*
     * POST /api/imports
     *
     * Upload a CSV file and generate its preview.
     */
    if ($method === 'POST' && $path === '/api/imports') {
        if (!isset($_FILES['file'])) {
            errorResponse(
                'A CSV file is required. Use the "file" upload field.',
                400
            );
        }

        $uploadedFile = $_FILES['file'];

        if (!is_array($uploadedFile)) {
            errorResponse('Invalid uploaded file.', 400);
        }

        $uploadError = $uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE;

        if ($uploadError !== UPLOAD_ERR_OK) {
            $message = match ($uploadError) {
                UPLOAD_ERR_INI_SIZE,
                UPLOAD_ERR_FORM_SIZE => 'The uploaded file exceeds the allowed size.',
                UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded.',
                UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                UPLOAD_ERR_NO_TMP_DIR => 'The server upload temporary directory is missing.',
                UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file.',
                UPLOAD_ERR_EXTENSION => 'A server extension stopped the upload.',
                default => 'The file upload failed.',
            };

            errorResponse($message, 400);
        }

        $temporaryPath = $uploadedFile['tmp_name'] ?? null;
        $originalName = $uploadedFile['name'] ?? '';

        if (
            !is_string($temporaryPath)
            || !is_uploaded_file($temporaryPath)
            || !is_string($originalName)
        ) {
            errorResponse('Invalid uploaded file.', 400);
        }

        if (
            strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'csv'
        ) {
            errorResponse('Only CSV files are supported.', 422);
        }

        $summary = $previewService->preview(
            $temporaryPath,
            $originalName,
        );

        jsonResponse([
            'message' => 'Import preview created successfully.',
            'data' => $summary,
        ], 201);
    }

    /*
     * GET /api/imports/{id}
     *
     * Retrieve batch information and paginated preview rows.
     *
     * Optional query parameters:
     *   page=1
     *   per_page=50
     *   action=create|update|unchanged|skip|conflict
     */
    if (
        $method === 'GET'
        && preg_match('#^/api/imports/([0-9]+)$#', $path, $matches)
    ) {
        $batchId = getBatchId($matches[1]);

        $batchStatement = $pdo->prepare(
            <<<'SQL'
                SELECT
                    id,
                    original_filename,
                    file_sha256,
                    status,
                    total_rows,
                    created_rows,
                    updated_rows,
                    unchanged_rows,
                    skipped_rows,
                    conflict_rows,
                    created_at,
                    completed_at
                FROM import_batches
                WHERE id = :batch_id
                SQL
        );

        $batchStatement->execute([
            'batch_id' => $batchId,
        ]);

        $batch = $batchStatement->fetch(PDO::FETCH_ASSOC);

        if ($batch === false) {
            errorResponse('Import batch not found.', 404);
        }

        $page = filter_var(
            $_GET['page'] ?? 1,
            FILTER_VALIDATE_INT
        );

        $perPage = filter_var(
            $_GET['per_page'] ?? 50,
            FILTER_VALIDATE_INT
        );

        if ($page === false || $page < 1) {
            errorResponse('The page parameter must be a positive integer.', 400);
        }

        if ($perPage === false || $perPage < 1 || $perPage > 200) {
            errorResponse(
                'The per_page parameter must be between 1 and 200.',
                400
            );
        }

        $allowedActions = [
            'create',
            'update',
            'unchanged',
            'skip',
            'conflict',
        ];

        $action = $_GET['action'] ?? null;

        if ($action !== null && !in_array($action, $allowedActions, true)) {
            errorResponse('Invalid action filter.', 400);
        }

        $where = 'WHERE batch_id = :batch_id';
        $parameters = [
            'batch_id' => $batchId,
        ];

        if ($action !== null) {
            $where .= ' AND action = :action';
            $parameters['action'] = $action;
        }

        $countStatement = $pdo->prepare(
            "SELECT COUNT(*) FROM import_rows {$where}"
        );

        $countStatement->execute($parameters);

        $totalRows = (int) $countStatement->fetchColumn();

        $offset = ($page - 1) * $perPage;

        $rowsStatement = $pdo->prepare(
            <<<SQL
                SELECT
                    line_number,
                    action,
                    reason,
                    raw_row::text AS raw_row,
                    error_details::text AS error_details
                FROM import_rows
                {$where}
                ORDER BY line_number ASC
                LIMIT :limit
                OFFSET :offset
                SQL
        );

        foreach ($parameters as $name => $value) {
            $rowsStatement->bindValue(
                ':' . $name,
                $value,
                is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
            );
        }

        $rowsStatement->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $rowsStatement->bindValue(':offset', $offset, PDO::PARAM_INT);

        $rowsStatement->execute();

        $rows = [];

        while ($row = $rowsStatement->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'line' => (int) $row['line_number'],
                'action' => $row['action'],
                'reason' => $row['reason'],
                'data' => decodeJsonValue($row['raw_row']),
                'errors' => decodeJsonValue($row['error_details']),
            ];
        }

        jsonResponse([
            'data' => [
                'batch' => [
                    'id' => (int) $batch['id'],
                    'filename' => $batch['original_filename'],
                    'file_sha256' => $batch['file_sha256'],
                    'status' => $batch['status'],
                    'total_rows' => (int) $batch['total_rows'],
                    'created' => (int) $batch['created_rows'],
                    'updated' => (int) $batch['updated_rows'],
                    'unchanged' => (int) $batch['unchanged_rows'],
                    'skipped' => (int) $batch['skipped_rows'],
                    'conflicts' => (int) $batch['conflict_rows'],
                    'created_at' => $batch['created_at'],
                    'completed_at' => $batch['completed_at'],
                ],
                'rows' => $rows,
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $totalRows,
                    'last_page' => max(1, (int) ceil($totalRows / $perPage)),
                ],
            ],
        ]);
    }

    /*
     * POST /api/imports/{id}/apply
     *
     * Apply a previously previewed import batch.
     */
    if (
        $method === 'POST'
        && preg_match('#^/api/imports/([0-9]+)/apply$#', $path, $matches)
    ) {
        $batchId = getBatchId($matches[1]);

        $batchStatement = $pdo->prepare(
            'SELECT id FROM import_batches WHERE id = :batch_id'
        );

        $batchStatement->execute([
            'batch_id' => $batchId,
        ]);

        if ($batchStatement->fetchColumn() === false) {
            errorResponse('Import batch not found.', 404);
        }

        $result = $applier->apply($batchId);

        jsonResponse([
            'message' => 'Import applied successfully.',
            'data' => [
                'batch_id' => $batchId,
                'status' => 'completed',
                ...$result,
            ],
        ]);
    }

    /*
     * GET /api/imports/{id}/rejects.csv
     *
     * Export skipped and conflicting rows with classification details.
     */
    if (
        $method === 'GET'
        && preg_match(
            '#^/api/imports/([0-9]+)/rejects\.csv$#',
            $path,
            $matches
        )
    ) {
        $batchId = getBatchId($matches[1]);

        $batchStatement = $pdo->prepare(
            'SELECT id FROM import_batches WHERE id = :batch_id'
        );

        $batchStatement->execute([
            'batch_id' => $batchId,
        ]);

        if ($batchStatement->fetchColumn() === false) {
            errorResponse('Import batch not found.', 404);
        }

        /*
         * Discover every source column present in rejected rows.
         *
         * JSONB does not preserve the original CSV column order,
         * so known enrolment columns are exported in canonical order
         * and additional columns are appended alphabetically.
         */
        $columnStatement = $pdo->prepare(
            <<<'SQL'
                SELECT DISTINCT keys.key
                FROM import_rows
                CROSS JOIN LATERAL jsonb_object_keys(raw_row) AS keys(key)
                WHERE batch_id = :batch_id
                  AND action IN ('skip', 'conflict')
                ORDER BY keys.key
            SQL
        );

        $columnStatement->execute([
            'batch_id' => $batchId,
        ]);

        $availableColumns = $columnStatement->fetchAll(PDO::FETCH_COLUMN);

        $canonicalColumns = [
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

        $extraColumns = array_values(array_diff(
            $availableColumns,
            $canonicalColumns,
        ));

        sort($extraColumns, SORT_STRING);

        $csvHeaders = [
            'line_number',
            'action',
            'reason',
            'error_message',
            ...array_values(array_intersect(
                $canonicalColumns,
                $availableColumns,
            )),
            ...$extraColumns,
        ];

        /*
         * Rejected rows are read through a server-side cursor in bounded
         * chunks. A plain SELECT makes libpq buffer the entire result in
         * the PHP process before the first row is returned (outside
         * memory_limit accounting): about 170 MB RSS for 320k rejects.
         * The read-only transaction also gives the export one consistent
         * snapshot.
         */
        $pdo->beginTransaction();
        $pdo->exec('SET TRANSACTION READ ONLY');

        $cursorStatement = $pdo->prepare(
            <<<'SQL'
                DECLARE rejects_cursor NO SCROLL CURSOR FOR
                SELECT
                    line_number,
                    action,
                    reason,
                    raw_row::text AS raw_row,
                    error_details::text AS error_details
                FROM import_rows
                WHERE batch_id = :batch_id
                  AND action IN ('skip', 'conflict')
                ORDER BY line_number ASC
            SQL
        );

        $cursorStatement->execute([
            'batch_id' => $batchId,
        ]);

        $rejectsFetchSize = 5000;

        $rowsStatement = $pdo->prepare(
            "FETCH FORWARD {$rejectsFetchSize} FROM rejects_cursor"
        );

        $output = fopen('php://output', 'wb');

        if ($output === false) {
            throw new RuntimeException(
                'Unable to open CSV output stream.'
            );
        }

        header('Content-Type: text/csv; charset=utf-8');
        header(
            'Content-Disposition: attachment; filename="rejects-'
            . $batchId
            . '.csv"'
        );
        header('Cache-Control: no-store, no-cache, must-revalidate');

        // UTF-8 BOM helps spreadsheet applications identify the encoding.
        fwrite($output, "\xEF\xBB\xBF");

        fputcsv($output, $csvHeaders, ',', '"', '');

        do {
            $rowsStatement->execute();
            $chunk = $rowsStatement->fetchAll(PDO::FETCH_ASSOC);
            $rowsStatement->closeCursor();

            foreach ($chunk as $row) {
                $data = decodeJsonValue($row['raw_row']);
                $errors = decodeJsonValue($row['error_details']);

                if (!is_array($data)) {
                    $data = [];
                }

                $errorMessage = is_array($errors)
                    ? (string) ($errors['message'] ?? '')
                    : '';

                $csvRow = [
                    (int) $row['line_number'],
                    $row['action'],
                    $row['reason'],
                    $errorMessage,
                ];

                foreach (array_slice($csvHeaders, 4) as $headerName) {
                    $value = $data[$headerName] ?? '';

                    $csvRow[] = is_scalar($value)
                        ? (string) $value
                        : '';
                }

                fputcsv($output, $csvRow, ',', '"', '');
            }
        } while (count($chunk) === $rejectsFetchSize);

        $pdo->exec('CLOSE rejects_cursor');
        $pdo->commit();

        fclose($output);
        exit;
    }

    errorResponse('Not found.', 404);

} catch (PDOException $exception) {
    error_log(
        'Enrolment Sync API database error: ' . $exception->getMessage()
    );

    errorResponse(
        'A database error occurred while processing the request.',
        500
    );

} catch (InvalidArgumentException $exception) {
    errorResponse($exception->getMessage(), 422);

} catch (RuntimeException $exception) {
    errorResponse($exception->getMessage(), 422);

} catch (Throwable $exception) {
    error_log(
        'Enrolment Sync API unexpected error: ' . $exception->getMessage()
    );

    errorResponse(
        'An unexpected server error occurred.',
        500
    );
}
