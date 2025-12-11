<?php
require __DIR__ . '/vendor/autoload.php';
use CsvImporter\JobQueue;
use CsvImporter\Importer;

// load .env if exists
if(file_exists(__DIR__ . '/.env')){
    $lines = file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach($lines as $l){ if(strpos(trim($l),'#')===0) continue; putenv(trim($l)); }
}

$mode = 'continue'; // default - process whole job (all chunks)
if(isset($argv[1]) && $argv[1] === 'step') $mode = 'step';

$dsn = getenv('DB_DSN');
$user = getenv('DB_USER');
$pass = getenv('DB_PASS');
if(!$dsn){ echo "DB_DSN not set. Copy .env.example to .env and edit.\n"; exit(1); }
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$queue = new JobQueue($pdo);
$importer = new Importer($pdo);

echo "Worker started in mode: {$mode}\n";

if($mode === 'step') {
    // process only a single chunk for one pending job, then exit
    $job = $queue->fetchPendingJob();
    if(!$job){ echo "No pending job.\n"; exit(0); }
    echo "Processing job (step mode): {$job['id']}\n";
    try{
        $res = $importer->processNextChunk($job);
        // update job options: increment current_chunk if processed
        $opts = json_decode($job['options'] ?? '{}', true) ?: [];
        if(isset($res['chunkIndex']) && $res['chunkIndex'] !== null){
            $opts['current_chunk'] = $res['chunkIndex'];
            $queue->updateJobOptions($job['id'], $opts);
        }
        if($res['completed']){
            $queue->markCompleted($job['id'], json_encode($res));
            echo "Job {$job['id']} completed (all chunks done).\n";
        } else {
            // set back to pending so next step-run picks it up (or keep processing)
            $stmt = $pdo->prepare("UPDATE import_jobs SET status='pending' WHERE id=:id");
            $stmt->execute([':id'=>$job['id']]);
            echo "Processed chunk {$res['chunkIndex']} for job {$job['id']}.\n";
        }
    }catch(Exception $e){
        echo "Error: " . $e->getMessage() . "\n";
        $queue->markFailed($job['id'], $e->getMessage());
    }
    exit(0);
}

// continuous mode - process jobs fully (all chunks) in loop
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
