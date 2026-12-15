export const SYNC_CLIENT_REV = '6279b67c';

export const API_BASE_URL = (
    import.meta.env.VITE_API_BASE_URL ?? 'http://localhost:8080'
).replace(/\/+$/, '');

// -----------------------------------------------------------------------------
// Types
// -----------------------------------------------------------------------------

export type ImportStatus =
    | 'pending'
    | 'previewed'
    | 'applying'
    | 'completed'
    | 'failed';

export type ImportAction =
    | 'create'
    | 'update'
    | 'unchanged'
    | 'skip'
    | 'conflict';

export type ImportReason =
    | 'ok'
    | 'invalid_email'
    | 'missing_field'
    | 'bad_date'
    | 'ends_before_start'
    | 'role_conflict_in_file'
    | 'stale_source'
    | 'duplicate_in_file';

export interface ImportBatch {
    id: number;
    filename: string;
    file_sha256: string;
    status: ImportStatus;
    total_rows: number;
    created: number;
    updated: number;
    unchanged: number;
    skipped: number;
    conflicts: number;
    created_at: string;
    completed_at: string | null;
}

export interface ImportRow {
    line: number;
    action: ImportAction;
    reason: ImportReason;
    data: Record<string, string>;
    errors: {
        message: string;
    } | null;
}

export interface Pagination {
    page: number;
    per_page: number;
    total: number;
    last_page: number;
}

export interface ImportSummary {
    batch: ImportBatch;
}

export interface ImportPreview {
    batch: ImportBatch;
    rows: ImportRow[];
    pagination: Pagination;
}

export interface ImportApplyResult {
    created: number;
    updated: number;
    unchanged: number;
    skipped: number;
    conflicts: number;
}

interface ApiResponse<T> {
    data: T;
}

interface ApiErrorResponse {
    error?: string;
}

export interface ImportUploadResult {
    batch_id: number;
    filename: string;
    file_sha256: string;
    total_rows: number;
    created: number;
    updated: number;
    unchanged: number;
    skipped: number;
    conflicts: number;
}

// -----------------------------------------------------------------------------
// Error handling
// -----------------------------------------------------------------------------

export class ApiError extends Error {
    constructor(
        message: string,
        public readonly status: number,
    ) {
        super(message);
        this.name = 'ApiError';
    }
}

async function request<T>(
    path: string,
    options: RequestInit = {},
): Promise<T> {
    let response: Response;

    try {
        response = await fetch(`${API_BASE_URL}${path}`, {
            ...options,
            headers: {
                Accept: 'application/json',
                ...options.headers,
            },
        });
    } catch {
        throw new ApiError(
            'Unable to connect to the Enrolment Sync API. Please check your connection and try again.',
            0,
        );
    }

    if (!response.ok) {
        let message = `API request failed with status ${response.status}.`;

        try {
            const body = (await response.json()) as ApiErrorResponse;

            if (body.error) {
                message = body.error;
            }
        } catch {
            // Keep the default error message if the response is not JSON.
        }

        throw new ApiError(message, response.status);
    }

    try {
        return (await response.json()) as T;
    } catch {
        throw new ApiError(
            'The API returned an invalid JSON response.',
            response.status,
        );
    }
}

// -----------------------------------------------------------------------------
// Import API
// -----------------------------------------------------------------------------

export interface GetImportOptions {
    page?: number;
    per_page?: number;
    action?: ImportAction;
}

export async function uploadImport(
    file: File,
): Promise<ApiResponse<ImportUploadResult>> {
    const formData = new FormData();

    formData.append('file', file);

    return request<ApiResponse<ImportUploadResult>>('/api/imports', {
        method: 'POST',
        body: formData,
    });
}

export async function getImport(
    batchId: number,
    options: GetImportOptions = {},
): Promise<ApiResponse<ImportPreview>> {
    const query = new URLSearchParams();

    if (options.page !== undefined) {
        query.set('page', String(options.page));
    }

    if (options.per_page !== undefined) {
        query.set('per_page', String(options.per_page));
    }

    if (options.action) {
        query.set('action', options.action);
    }

    const queryString = query.toString();
    const path = `/api/imports/${batchId}${queryString ? `?${queryString}` : ''
        }`;

    return request<ApiResponse<ImportPreview>>(path);
}

export async function applyImport(
    batchId: number,
): Promise<ApiResponse<ImportApplyResult>> {
    return request<ApiResponse<ImportApplyResult>>(
        `/api/imports/${batchId}/apply`,
        {
            method: 'POST',
        },
    );
}

export async function downloadRejects(
    batchId: number,
): Promise<Blob> {
    let response: Response;

    try {
        response = await fetch(
            `${API_BASE_URL}/api/imports/${batchId}/rejects.csv`,
            {
                method: 'GET',
                headers: {
                    Accept: 'text/csv',
                },
            },
        );
    } catch {
        throw new ApiError(
            'Unable to connect to the Enrolment Sync API. Please try again.',
            0,
        );
    }

    if (!response.ok) {
        let message = `Failed to download rejected rows. Status: ${response.status}.`;

        try {
            const body = (await response.json()) as ApiErrorResponse;

            if (body.error) {
                message = body.error;
            }
        } catch {
            // Keep the default error message.
        }

        throw new ApiError(message, response.status);
    }

    return response.blob();
}