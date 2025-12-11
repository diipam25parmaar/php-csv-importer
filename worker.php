<?php
require __DIR__ . '/vendor/autoload.php';
use CsvImporter\JobQueue;
use CsvImporter\Importer;

// load .env if exists
if(file_exists(__DIR__ . '/.env')){
    $lines = file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach($lines as $l){ if(strpos(trim($l),'#')===0) continue; putenv(trim($l)); }
}

$dsn = getenv('DB_DSN');
$user = getenv('DB_USER');
$pass = getenv('DB_PASS');
if(!$dsn){ echo "DB_DSN not set. Copy .env.example to .env and edit.\n"; exit(1); }
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$queue = new JobQueue($pdo);
$importer = new Importer($pdo);

echo "Worker started...\n";
while(true){
    try{
        $job = $queue->fetchPendingJob();
        if(!$job){
            sleep(3);
            continue;
        }
        echo "Processing job: {$job['id']} ({$job['file_path']})\n";
        $res = $importer->process($job);
        $msg = json_encode($res);
        $queue->markCompleted($job['id'], $msg);
        echo "Job {$job['id']} completed.\n";
    }catch(Exception $e){
        echo "Error: " . $e->getMessage() . "\n";
        if(isset($job) && $job) $queue->markFailed($job['id'], $e->getMessage());
        sleep(5);
    }
}
