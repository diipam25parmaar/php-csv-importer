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
if(!$dsn){ echo "DB_DSN not set. Copy .env.example to .env and edit."; exit;
}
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

$jobId = $queue->createJob($dest, $original, $options);

echo "Job queued with ID: " . $jobId;
