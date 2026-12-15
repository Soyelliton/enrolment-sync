
import { useEffect, useRef, useState } from 'react';
import {
    ApiError,
    applyImport,
    downloadRejects,
    getImport,
    uploadImport,
    type ImportAction,
    type ImportBatch,
    type ImportRow,
} from './api-client';
import './App.css';
import Swal from 'sweetalert2';
import 'sweetalert2/dist/sweetalert2.min.css';

type ActionFilter = 'all' | ImportAction;

const PAGE_SIZE = 10;

const ACTION_LABELS: Record<ImportAction, string> = {
    create: 'Create',
    update: 'Update',
    unchanged: 'Unchanged',
    skip: 'Skipped',
    conflict: 'Conflict',
};

function getErrorMessage(error: unknown): string {
    if (error instanceof ApiError) {
        return error.message;
    }

    if (error instanceof Error) {
        return error.message;
    }

    return 'Something went wrong. Please try again.';
}

function formatDate(value: string | null): string {
    if (!value) return '—';

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) return value;

    return date.toLocaleString();
}

function App() {
    const fileInputRef = useRef<HTMLInputElement>(null);

    const [batch, setBatch] = useState<ImportBatch | null>(null);
    const [rows, setRows] = useState<ImportRow[]>([]);
    const [page, setPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const [totalRows, setTotalRows] = useState(0);
    const [filter, setFilter] = useState<ActionFilter>('all');

    const [selectedFile, setSelectedFile] = useState<File | null>(null);
    const [uploading, setUploading] = useState(false);
    const [loadingRows, setLoadingRows] = useState(false);
    const [applying, setApplying] = useState(false);
    const [downloading, setDownloading] = useState(false);

    const [error, setError] = useState('');
    const [success, setSuccess] = useState('');

    async function loadPreview(
        batchId: number,
        requestedPage: number,
        requestedFilter: ActionFilter,
    ) {
        setLoadingRows(true);
        setError('');

        try {
            const response = await getImport(batchId, {
                page: requestedPage,
                per_page: PAGE_SIZE,
                ...(requestedFilter !== 'all'
                    ? { action: requestedFilter }
                    : {}),
            });

            const preview = response.data;

            setBatch(preview.batch);
            setRows(preview.rows);
            setPage(preview.pagination.page);
            setLastPage(preview.pagination.last_page);
            setTotalRows(preview.pagination.total);
        } catch (err) {
            setError(getErrorMessage(err));
        } finally {
            setLoadingRows(false);
        }
    }

    useEffect(() => {
        if (!batch) return;

        void loadPreview(batch.id, page, filter);

        // Reload when the batch, page, or filter changes.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [batch?.id, page, filter]);

    function handleFileChange(
        event: React.ChangeEvent<HTMLInputElement>,
    ) {
        const file = event.target.files?.[0] ?? null;

        setSelectedFile(file);
        setError('');
        setSuccess('');
    }

    async function handleUpload(
        event: React.FormEvent<HTMLFormElement>,
    ) {
        event.preventDefault();

        if (!selectedFile) {
            setError('Please select a CSV file first.');
            return;
        }

        if (!selectedFile.name.toLowerCase().endsWith('.csv')) {
            setError('Only CSV files are supported.');
            return;
        }

        setUploading(true);
        setError('');
        setSuccess('');

        try {
            // Step 1: Upload CSV and create preview batch.
            const uploadResponse = await uploadImport(selectedFile);
            const batchId = uploadResponse.data.batch_id;

            // console.log('Upload completed. Batch ID:', batchId);

            // Step 2: Fetch the complete preview from the API.
            const previewResponse = await getImport(batchId, {
                page: 1,
                per_page: PAGE_SIZE,
            });

            // console.log('Preview GET completed:', previewResponse);

            const preview = previewResponse.data;

            // Step 3: Update dashboard state.
            setSelectedFile(null);
            setFilter('all');
            setPage(preview.pagination.page);
            setBatch(preview.batch);
            setRows(preview.rows);
            setLastPage(preview.pagination.last_page);
            setTotalRows(preview.pagination.total);

            setSuccess('CSV uploaded and preview generated successfully.');

            if (fileInputRef.current) {
                fileInputRef.current.value = '';
            }

            // console.log('Dashboard preview state updated.');
        } catch (err) {
            console.error('Import upload/preview failed:', err);
            setError(getErrorMessage(err));
        } finally {
            setUploading(false);
        }
    }

    async function handleApply() {
        if (!batch || batch.status !== 'previewed') return;

        const batchId = batch.id;

        const result = await Swal.fire({
            title: 'Apply Import?',
            html: `
                <div style="text-align: left; line-height: 1.8;">
                    <p>Are you sure you want to apply batch <strong>#${batchId}</strong>?</p>
                    <hr />
                    <div style="display: flex; justify-content: space-between;">
                        <span>Create</span><strong>${batch.created}</strong>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span>Update</span><strong>${batch.updated}</strong>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span>Unchanged</span><strong>${batch.unchanged}</strong>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span>Skipped</span><strong>${batch.skipped}</strong>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span>Conflicts</span><strong>${batch.conflicts}</strong>
                    </div>
                    <hr />
                    <p style="color: #dc2626; font-size: 13px;">
                        This operation will modify the database.
                    </p>
                </div>
            `,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, Apply Import',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#4f46e5',
            reverseButtons: true,
            focusCancel: true,
        });

        if (!result.isConfirmed) return;

        setApplying(true);
        setError('');
        setSuccess('');

        try {
            Swal.fire({
                title: 'Applying Import...',
                text: 'Please wait while enrolment records are processed.',
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: () => {
                    Swal.showLoading();
                },
            });

            await applyImport(batchId);

            await loadPreview(batchId, page, filter);

            Swal.fire({
                title: 'Import Applied!',
                text: `Batch #${batchId} has been applied successfully.`,
                icon: 'success',
                confirmButtonText: 'Done',
                confirmButtonColor: '#4f46e5',
            });

            setSuccess('Import applied successfully.');
        } catch (err) {
            const message = getErrorMessage(err);

            setError(message);

            Swal.fire({
                title: 'Import Failed',
                text: message,
                icon: 'error',
                confirmButtonText: 'Close',
                confirmButtonColor: '#4f46e5',
            });
        } finally {
            setApplying(false);
        }
    }

    async function handleDownloadRejects() {
        if (!batch) return;

        setDownloading(true);
        setError('');

        try {
            const blob = await downloadRejects(batch.id);
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');

            link.href = url;
            link.download = `rejects-${batch.id}.csv`;

            document.body.appendChild(link);
            link.click();
            link.remove();

            URL.revokeObjectURL(url);
        } catch (err) {
            setError(getErrorMessage(err));
        } finally {
            setDownloading(false);
        }
    }

    function handleFilterChange(value: ActionFilter) {
        setFilter(value);
        setPage(1);
    }

    const hasRejects = Boolean(batch && batch.skipped + batch.conflicts > 0);

    const stats = batch
        ? [
            {
                label: 'Total rows',
                value: batch.total_rows,
                className: 'stat-total',
            },
            {
                label: 'Create',
                value: batch.created,
                className: 'stat-create',
            },
            {
                label: 'Update',
                value: batch.updated,
                className: 'stat-update',
            },
            {
                label: 'Unchanged',
                value: batch.unchanged,
                className: 'stat-unchanged',
            },
            {
                label: 'Skipped',
                value: batch.skipped,
                className: 'stat-skip',
            },
            {
                label: 'Conflicts',
                value: batch.conflicts,
                className: 'stat-conflict',
            },
        ]
        : [];

    return (
        <main className="app-shell">
            <header className="topbar">
                <div className="brand">
                    <div className="brand-icon">ES</div>
                    <div>
                        <h1>Enrolment Sync</h1>
                        <span>SIS Data Synchronisation</span>
                    </div>
                </div>

                <div className="topbar-right">
                    <span className="system-indicator">
                        <span className="status-dot" />
                        API Integration
                    </span>
                </div>
            </header>

            <div className="dashboard">
                <section className="page-heading">
                    <div>
                        <span className="eyebrow">IMPORT MANAGEMENT</span>
                        <h2>Enrolment Dashboard</h2>
                        <p>
                            Import, validate and synchronise SIS enrolment
                            records.
                        </p>
                    </div>

                    {batch && (
                        <div className="batch-reference">
                            <span>Current batch</span>
                            <strong>#{batch.id}</strong>
                        </div>
                    )}
                </section>

                {error && (
                    <div className="alert alert-error" role="alert">
                        <span className="alert-icon">!</span>
                        <span>{error}</span>
                        <button
                            type="button"
                            className="alert-close"
                            onClick={() => setError('')}
                            aria-label="Dismiss error"
                        >
                            ×
                        </button>
                    </div>
                )}

                {success && (
                    <div className="alert alert-success" role="status">
                        <span className="alert-icon">✓</span>
                        <span>{success}</span>
                        <button
                            type="button"
                            className="alert-close"
                            onClick={() => setSuccess('')}
                            aria-label="Dismiss success"
                        >
                            ×
                        </button>
                    </div>
                )}

                <section className="panel upload-panel">
                    <div className="section-heading">
                        <div>
                            <h3>Upload CSV file</h3>
                            <p>
                                Select an SIS export file to generate an
                                import preview.
                            </p>
                        </div>
                        <span className="step-label">STEP 01</span>
                    </div>

                    <form onSubmit={handleUpload}>
                        <div className="upload-controls">
                            <label className="file-picker">
                                <input
                                    ref={fileInputRef}
                                    type="file"
                                    accept=".csv,text/csv"
                                    onChange={handleFileChange}
                                    disabled={uploading}
                                />
                                <span className="file-icon">↑</span>
                                <span className="file-details">
                                    <strong>
                                        {selectedFile
                                            ? selectedFile.name
                                            : 'Choose a CSV file'}
                                    </strong>
                                    <small>
                                        {selectedFile
                                            ? `${(selectedFile.size / 1024).toFixed(1)} KB`
                                            : 'CSV format only'}
                                    </small>
                                </span>
                                <span className="browse-label">Browse</span>
                            </label>

                            <button
                                type="submit"
                                className="button button-primary"
                                disabled={!selectedFile || uploading}
                            >
                                {uploading ? (
                                    <>
                                        <span className="spinner" />
                                        Uploading...
                                    </>
                                ) : (
                                    'Upload & Preview'
                                )}
                            </button>
                        </div>

                        <div className="upload-hint">
                            <span>ⓘ</span>
                            Uploading creates a preview. It does not modify
                            enrolment records until you apply the import.
                        </div>
                    </form>
                </section>

                {batch && (
                    <>
                        <section className="stats-grid">
                            {stats.map((stat) => (
                                <div
                                    className={`stat-card ${stat.className}`}
                                    key={stat.label}
                                >
                                    <span>{stat.label}</span>
                                    <strong>{stat.value.toLocaleString()}</strong>
                                </div>
                            ))}
                        </section>

                        <section className="panel batch-panel">
                            <div className="section-heading">
                                <div>
                                    <h3>Import details</h3>
                                    <p>
                                        Review the current import batch and its
                                        processing status.
                                    </p>
                                </div>

                                <span
                                    className={`status-badge status-${batch.status}`}
                                >
                                    {batch.status}
                                </span>
                            </div>

                            <div className="batch-details">
                                <div>
                                    <span>File name</span>
                                    <strong>{batch.filename}</strong>
                                </div>
                                <div>
                                    <span>Batch ID</span>
                                    <strong>#{batch.id}</strong>
                                </div>
                                <div>
                                    <span>Created at</span>
                                    <strong>{formatDate(batch.created_at)}</strong>
                                </div>
                                <div>
                                    <span>Completed at</span>
                                    <strong>
                                        {formatDate(batch.completed_at)}
                                    </strong>
                                </div>
                            </div>

                            <div className="batch-actions">
                                <button
                                    type="button"
                                    className="button button-primary"
                                    onClick={handleApply}
                                    disabled={
                                        batch.status !== 'previewed' ||
                                        applying ||
                                        loadingRows
                                    }
                                >
                                    {applying ? (
                                        <>
                                            <span className="spinner" />
                                            Applying...
                                        </>
                                    ) : batch.status === 'completed' ? (
                                        'Import completed'
                                    ) : (
                                        'Apply Import'
                                    )}
                                </button>

                                <button
                                    type="button"
                                    className="button button-secondary"
                                    onClick={handleDownloadRejects}
                                    disabled={!hasRejects || downloading}
                                >
                                    {downloading
                                        ? 'Preparing CSV...'
                                        : '↓ Download rejects.csv'}
                                </button>
                            </div>
                        </section>

                        <section className="panel preview-panel">
                            <div className="section-heading preview-heading">
                                <div>
                                    <h3>Import preview</h3>
                                    <p>
                                        Review row classifications before
                                        applying the import.
                                    </p>
                                </div>

                                <span className="record-count">
                                    {totalRows.toLocaleString()} records
                                </span>
                            </div>

                            <div className="table-toolbar">
                                <div className="filter-control">
                                    <label htmlFor="action-filter">
                                        Filter by action
                                    </label>
                                    <select
                                        id="action-filter"
                                        value={filter}
                                        onChange={(event) =>
                                            handleFilterChange(
                                                event.target.value as ActionFilter,
                                            )
                                        }
                                    >
                                        <option value="all">All actions</option>
                                        <option value="create">Create</option>
                                        <option value="update">Update</option>
                                        <option value="unchanged">Unchanged</option>
                                        <option value="skip">Skipped</option>
                                        <option value="conflict">Conflict</option>
                                    </select>
                                </div>

                                <span className="page-size-label">
                                    {PAGE_SIZE} rows per page
                                </span>
                            </div>

                            <div className="table-container">
                                <table className="preview-table">
                                    <thead>
                                        <tr>
                                            <th>Line</th>
                                            <th>Email</th>
                                            <th>Name</th>
                                            <th>Course</th>
                                            <th>Role</th>
                                            <th>Action</th>
                                            <th>Reason</th>
                                        </tr>
                                    </thead>

                                    <tbody>
                                        {loadingRows ? (
                                            <tr>
                                                <td
                                                    colSpan={7}
                                                    className="table-message"
                                                >
                                                    <span className="spinner spinner-dark" />
                                                    Loading preview...
                                                </td>
                                            </tr>
                                        ) : rows.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={7}
                                                    className="table-message"
                                                >
                                                    No records found for this
                                                    filter.
                                                </td>
                                            </tr>
                                        ) : (
                                            rows.map((row) => (
                                                <PreviewTableRow
                                                    key={row.line}
                                                    row={row}
                                                />
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>

                            <div className="pagination">
                                <span>
                                    Showing{' '}
                                    <strong>
                                        {totalRows === 0
                                            ? 0
                                            : (page - 1) * PAGE_SIZE + 1}
                                        –
                                        {Math.min(page * PAGE_SIZE, totalRows)}
                                    </strong>{' '}
                                    of <strong>{totalRows}</strong>
                                </span>

                                <div className="pagination-controls">
                                    <button
                                        type="button"
                                        className="page-button"
                                        disabled={page <= 1 || loadingRows}
                                        onClick={() => setPage((current) => current - 1)}
                                    >
                                        Previous
                                    </button>

                                    <span>
                                        Page <strong>{page}</strong> of{' '}
                                        <strong>{lastPage}</strong>
                                    </span>

                                    <button
                                        type="button"
                                        className="page-button"
                                        disabled={
                                            page >= lastPage || loadingRows
                                        }
                                        onClick={() => setPage((current) => current + 1)}
                                    >
                                        Next
                                    </button>
                                </div>
                            </div>
                        </section>
                    </>
                )}

                {!batch && (
                    <section className="empty-state">
                        <div className="empty-icon">⇧</div>
                        <h3>Ready to synchronise</h3>
                        <p>
                            Upload your SIS CSV file to start validating and
                            previewing enrolment records.
                        </p>
                    </section>
                )}

                <footer className="app-footer">
                    <span>Enrolment Sync</span>
                    <span>SIS Data Synchronisation Platform</span>
                </footer>
            </div>
        </main>
    );
}

function PreviewTableRow({ row }: { row: ImportRow }) {
    const fullName = [
        row.data.first_name,
        row.data.last_name,
    ]
        .filter(Boolean)
        .join(' ');

    return (
        <tr>
            <td className="line-number">{row.line}</td>
            <td className="email-cell">{row.data.email || '—'}</td>
            <td>{fullName || '—'}</td>
            <td>{row.data.course_code || '—'}</td>
            <td>
                <span className="role-label">
                    {row.data.role || '—'}
                </span>
            </td>
            <td>
                <span className={`action-badge action-${row.action}`}>
                    {ACTION_LABELS[row.action]}
                </span>
            </td>
            <td>
                <div className="reason-cell">
                    <span>{row.reason}</span>
                    {row.errors?.message && (
                        <span
                            className="reason-tooltip"
                            title={row.errors.message}
                        >
                            ⓘ
                        </span>
                    )}
                </div>
            </td>
        </tr>
    );
}

export default App;
