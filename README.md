# PHP CSV Importer (Framework-agnostic)

**Overview**

This package provides a **generic**, framework-agnostic CSV importer for PHP projects (works with Core PHP, Laravel, Symfony, CodeIgniter, and custom frameworks). It supports large CSV files (1–2M rows) by streaming + batching inserts and running in a background worker so the main application is not interrupted.

**Key features**

- Streamed CSV parsing using `SplFileObject` to keep memory usage low.
- Batch inserts using PDO prepared statements and transactions — tuned to insert large datasets (configurable batch size, default 1000).
- Background worker (`worker.php`) that polls a jobs table or job files and processes imports asynchronously. Can be run under Supervisor or as a systemd service or in a detached shell.
- UI: minimal `public/index.php` + `public/upload_handler.php` that lets users upload CSV, preview columns, choose columns to omit, and enqueue import jobs.
- Job logging and two CSV outputs per job: `ImportedRecords_<jobid>.csv` and `FailedRecords_<jobid>.csv` in `storage/outputs/`.
- Works with PHP 7.2+ (including PHP 8.x).

---

## Files included (top-level)

```
php-csv-importer-package/
├─ composer.json
├─ README.md
├─ .env.example
├─ migrations/
│  └─ create_import_jobs_table.sql
├─ src/
│  ├─ Importer.php
│  └─ JobQueue.php
├─ worker.php
├─ public/
│  ├─ index.php
│  └─ upload_handler.php
├─ storage/
│  ├─ jobs/
│  ├─ outputs/
│  └─ logs/
└─ scripts/
   ├─ start-worker.sh
   └─ start-worker.ps1
```

---

## Quick install (Core PHP / generic)

1. Copy the package into your project or place it in a directory. Example: `C:\projects\csv-importer` (Windows) or `/srv/csv-importer` (Linux).
2. Install composer autoload (if you use Composer):

```bash
cd /path/to/php-csv-importer-package
composer install
```

> If your host does not support composer, you can `require` `src/Importer.php` directly in your code — it is plain PHP.

3. Create database table for jobs and your target data table. See `migrations/create_import_jobs_table.sql` for the jobs table. You must also provide a table where imported rows will be inserted — see README section "Target table schema".

4. Configure database credentials by copying `.env.example` to `.env` and editing DB settings.

5. (Optional) Make `public/` accessible in your webserver for the upload UI or integrate the upload form into your app.

6. Start the worker:

Linux / macOS:
```bash
cd /path/to/php-csv-importer-package
bash ./scripts/start-worker.sh &
```

Windows (PowerShell):
```powershell
cd C:\path\to\php-csv-importer-package
.
Start-Process -NoNewWindow -FilePath php -ArgumentList "worker.php" -WorkingDirectory .
```

7. Upload CSV via the UI or call `upload_handler.php` to enqueue a new job.

---

## Usage / Flow

1. User uploads CSV via `public/index.php` (or custom integration). The upload handler stores the file in `storage/jobs/` and creates a `jobs` DB record with options (columns to omit, batch size, delimiter, etc.).
2. The background worker (`worker.php`) polls pending jobs, processes CSV streamingly, inserts batches into target table, writes two CSV outputs (success/failed), and logs progress to `storage/logs/`.
3. Worker marks job complete and report files are available for download.

---

## Performance & Tuning

- Default batch size is **1000** rows per insert — adjust in `.env` or when enqueuing job.
- Use database bulk-insert with prepared statements to maximize throughput.
- Use indexes on target table only after import for faster inserts.
- Run worker on a machine with enough disk I/O and CPU. For 1–2M rows, expect run time depending on row complexity and DB speed.

---

## Safety & NFRs

- The importer uses prepared statements to avoid SQL injection.
- Uploaded CSV files are stored in `storage/jobs/` — secure this directory.

---

Read the rest of the README inside the package for step-by-step commands and examples.


## Chunking and step-by-step processing

This release adds CSV chunking support: the upload handler now splits large CSV files into smaller chunk files (default 100,000 rows per chunk) stored in `storage/chunks/<job_uid>/`. The worker can run in two modes:

- `continuous` (default): the worker processes all chunks of a job sequentially in a single run.
- `step` mode: the worker processes exactly one chunk for a job and exits — useful for controlled, step-by-step execution and monitoring. Use `php worker.php step` or `scripts/start-worker-step.sh` to run in step mode.

After each chunk is processed, per-chunk output CSVs and logs are written to `storage/outputs/` and `storage/logs/` respectively; progress is also written to `storage/chunks/<job_uid>/progress.json`.
