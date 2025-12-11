<?php
namespace CsvImporter;

class JobQueue {
    protected $pdo;
    public function __construct(\PDO $pdo){
        $this->pdo = $pdo;
    }

    public function createJob($filePath, $originalFilename, array $options = []){
        $stmt = $this->pdo->prepare('INSERT INTO import_jobs (file_path, original_filename, options, status) VALUES (:fp,:on, :opts, "pending")');
        $stmt->execute([':fp'=>$filePath, ':on'=>$originalFilename, ':opts'=>json_encode($options)]);
        return $this->pdo->lastInsertId();
    }

    public function fetchPendingJob(){
        $this->pdo->beginTransaction();
        try{
            $stmt = $this->pdo->query("SELECT * FROM import_jobs WHERE status='pending' ORDER BY id ASC LIMIT 1 FOR UPDATE");
            $job = $stmt->fetch(\PDO::FETCH_ASSOC);
            if($job){
                $upd = $this->pdo->prepare("UPDATE import_jobs SET status='processing', started_at=NOW() WHERE id=:id");
                $upd->execute([':id'=>$job['id']]);
            }
            $this->pdo->commit();
            return $job ?: null;
        }catch(\Exception $e){
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function markCompleted($id, $logs = ''){
        $stmt = $this->pdo->prepare('UPDATE import_jobs SET status="completed", finished_at=NOW(), logs=:logs WHERE id=:id');
        $stmt->execute([':id'=>$id, ':logs'=>$logs]);
    }

    public function markFailed($id, $logs = ''){
        $stmt = $this->pdo->prepare('UPDATE import_jobs SET status="failed", finished_at=NOW(), logs=:logs WHERE id=:id');
        $stmt->execute([':id'=>$id, ':logs'=>$logs]);
    }
}
