<?php
require __DIR__ . '/../vendor/autoload.php';
use CsvImporter\JobQueue;

// basic env load
if(file_exists(__DIR__ . '/../.env')){
    $lines = file(__DIR__ . '/../.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach($lines as $l){ if(strpos(trim($l),'#')===0) continue; putenv(trim($l)); }
}
$dsn = getenv('DB_DSN');
$user = getenv('DB_USER');
$pass = getenv('DB_PASS');
if(!$dsn){ echo "DB_DSN not set. Copy .env.example to .env and edit."; exit; }
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$queue = new JobQueue($pdo);

if($_SERVER['REQUEST_METHOD'] !== 'POST') exit('Only POST');
if(!isset($_FILES['csvfile'])) exit('No file');

$targetDir = realpath(__DIR__ . '/../storage/jobs');
if(!$targetDir) { mkdir(__DIR__ . '/../storage/jobs',0777,true); $targetDir = realpath(__DIR__ . '/../storage/jobs'); }

$uploaded = $_FILES['csvfile'];
$original = basename($uploaded['name']);
$dest = $targetDir . '/' . uniqid('csv_') . '_' . $original;
if(!move_uploaded_file($uploaded['tmp_name'], $dest)) exit('Upload failed');

$options = [];
$options['delimiter'] = $_POST['delimiter'] ?? ',';
$options['batch_size'] = isset($_POST['batch_size']) ? (int)$_POST['batch_size'] : null;
$omit = trim($_POST['omit_columns'] ?? '');
$options['omit_columns'] = $omit ? array_map('trim', explode(',', $omit)) : [];

// create chunks: default rowsPerChunk based on POST or 100000
$rowsPerChunk = isset($_POST['rows_per_chunk']) ? (int)$_POST['rows_per_chunk'] : 100000;
$chunksDir = realpath(__DIR__ . '/../storage/chunks');
if(!$chunksDir){ mkdir(__DIR__ . '/../storage/chunks',0777,true); $chunksDir = realpath(__DIR__ . '/../storage/chunks'); }
$jobUid = uniqid('job_');
$jobChunksDir = $chunksDir . '/' . $jobUid;
mkdir($jobChunksDir, 0777, true);

// stream original CSV and create chunk files (with header on each)
$spl = new SplFileObject($dest);
$spl->setFlags(SplFileObject::READ_CSV);
$spl->setCsvControl($options['delimiter'], '"', '\\');

$header = null;
$chunkIndex = 0;
$rowsInChunk = 0;
$chunkHandle = null;
while(!$spl->eof()){
    $row = $spl->fgetcsv();
    if($row === [null] || $row === false) continue;
    if($header === null){
        $header = $row;
        continue;
    }
    if($rowsInChunk === 0){
        // open new chunk file and write header
        $chunkIndex++;
        $chunkPath = $jobChunksDir . '/chunk_' . $chunkIndex . '.csv';
        $chunkHandle = fopen($chunkPath, 'w');
        // write header
        fputcsv($chunkHandle, $header);
    }
    fputcsv($chunkHandle, $row);
    $rowsInChunk++;
    if($rowsInChunk >= $rowsPerChunk){
        fclose($chunkHandle);
        $rowsInChunk = 0;
    }
}
if($chunkHandle && is_resource($chunkHandle)) fclose($chunkHandle);

// count chunks and set options
$chunksCount = 0;
$files = glob($jobChunksDir . '/chunk_*.csv');
if($files) $chunksCount = count($files);

$options['chunks_dir'] = $jobChunksDir;
$options['chunks_count'] = $chunksCount;
$options['current_chunk'] = 0;

// create job - store original file path for reference too
$jobId = $queue->createJob($dest, $original, $options);

echo "Job queued with ID: " . $jobId . "\n";
echo "Chunks created: " . $chunksCount . "\n";
