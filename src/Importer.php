<?php
namespace CsvImporter;

class Importer {
    protected $pdo;
    protected $batchSize;
    protected $delimiter;
    protected $enclosure;
    protected $escape;
    protected $targetTable;
    protected $logDir;
    protected $outputDir;

    public function __construct(\PDO $pdo, array $options = []){
        $this->pdo = $pdo;
        $this->batchSize = isset($options['batch_size']) ? (int)$options['batch_size'] : (int)getenv('BATCH_SIZE') ?: 1000;
        $this->delimiter = $options['delimiter'] ?? ',';
        $this->enclosure = $options['enclosure'] ?? '"';
        $this->escape = $options['escape'] ?? '\\';
        $this->targetTable = $options['target_table'] ?? 'imported_data';
        $this->logDir = $options['log_dir'] ?? __DIR__ . '/../storage/logs';
        $this->outputDir = $options['output_dir'] ?? __DIR__ . '/../storage/outputs';
        if(!is_dir($this->logDir)) mkdir($this->logDir, 0777, true);
        if(!is_dir($this->outputDir)) mkdir($this->outputDir, 0777, true);
    }

    /**
     * Process a single full-job (legacy single CSV) - kept for backward compatibility.
     */
    public function process($job){
        // if job has chunk info, prefer chunked processing
        $opts = json_decode($job['options'] ?? '{}', true) ?: [];
        if(isset($opts['chunks_dir']) && isset($opts['chunks_count']) && $opts['chunks_count'] > 0){
            // process all chunks sequentially (legacy call)
            return $this->processChunksSequential($job, $opts);
        }
        // legacy single-file processing retained (not chunked)
        return $this->processWholeFile($job);
    }

    /**
     * Process all chunks sequentially.
     */
    public function processChunksSequential($job, $opts){
        $chunksDir = $opts['chunks_dir'];
        $chunksCount = (int)$opts['chunks_count'];
        $current = isset($opts['current_chunk']) ? (int)$opts['current_chunk'] : 0;

        $totalImported = 0; $totalFailed = 0;
        for($i = $current+1; $i <= $chunksCount; $i++){
            $chunkFile = rtrim($chunksDir, '/') . '/chunk_' . $i . '.csv';
            if(!file_exists($chunkFile)) continue;
            $res = $this->processChunkFile($chunkFile, $job, $i);
            $totalImported += $res['imported'];
            $totalFailed += $res['failed'];
            // update progress by writing to a progress file alongside chunks
            file_put_contents($chunksDir . '/progress.json', json_encode(['last_processed_chunk'=>$i,'imported'=>$totalImported,'failed'=>$totalFailed]));
        }
        return ['imported'=>$totalImported,'failed'=>$totalFailed];
    }

    /**
     * Process next single chunk only - used for step-mode worker.
     * Returns array with keys: completed (bool), imported, failed, chunkIndex
     */
    public function processNextChunk($job){
        $opts = json_decode($job['options'] ?? '{}', true) ?: [];
        if(!isset($opts['chunks_dir']) || !isset($opts['chunks_count'])){
            // no chunks - fallback to whole file
            $res = $this->processWholeFile($job);
            return ['completed'=>true,'imported'=>$res['imported'],'failed'=>$res['failed'],'chunkIndex'=>0];
        }
        $chunksDir = $opts['chunks_dir'];
        $chunksCount = (int)$opts['chunks_count'];
        $current = isset($opts['current_chunk']) ? (int)$opts['current_chunk'] : 0;
        $next = $current + 1;
        if($next > $chunksCount) return ['completed'=>true,'imported'=>0,'failed'=>0,'chunkIndex'=>null];
        $chunkFile = rtrim($chunksDir, '/') . '/chunk_' . $next . '.csv';
        if(!file_exists($chunkFile)) {
            return ['completed'=>false,'imported'=>0,'failed'=>0,'chunkIndex'=>$next];
        }
        $res = $this->processChunkFile($chunkFile, $job, $next);
        return ['completed'=>($next >= $chunksCount),'imported'=>$res['imported'],'failed'=>$res['failed'],'chunkIndex'=>$next];
    }

    /**
     * Process a chunk CSV file and insert rows in batches, return counts and write outputs.
     */
    public function processChunkFile($chunkFile, $job, $chunkIndex){
        $opts = json_decode($job['options'] ?? '{}', true) ?: [];
        $omit = isset($opts['omit_columns']) ? $opts['omit_columns'] : [];
        $batchSize = isset($opts['batch_size']) ? (int)$opts['batch_size'] : $this->batchSize;

        $successFile = $this->outputDir . "/ImportedRecords_{$job['id']}_chunk_{$chunkIndex}.csv";
        $failedFile = $this->outputDir . "/FailedRecords_{$job['id']}_chunk_{$chunkIndex}.csv";
        $logFile = $this->logDir . "/import_{$job['id']}_chunk_{$chunkIndex}.log";

        $fhSuccess = fopen($successFile, 'w');
        $fhFailed = fopen($failedFile, 'w');
        $log = fopen($logFile, 'a');

        try{
            $spl = new \SplFileObject($chunkFile);
            $spl->setFlags(\SplFileObject::READ_CSV);
            $spl->setCsvControl($this->delimiter, $this->enclosure, $this->escape);

            $header = null;
            $rowCount = 0;
            $importedCount = 0;
            $failedCount = 0;
            $batch = [];
            $columns = [];

            foreach ($spl as $row){
                if($row === [null] || $row === false) continue; // skip empty lines
                if(!$header){
                    $header = $row;
                    foreach($header as $i => $col){
                        if(in_array($col, $omit)) continue;
                        $columns[] = $col;
                    }
                    fputcsv($fhSuccess, $columns);
                    fputcsv($fhFailed, array_merge($columns, ['_error']));
                    continue;
                }

                $rowCount++;
                $assoc = [];
                foreach($header as $i => $col){
                    if(in_array($col, $omit)) continue;
                    $assoc[$col] = isset($row[$i]) ? $row[$i] : null;
                }

                $allEmpty = true;
                foreach($assoc as $v) if($v !== null && $v !== '') { $allEmpty = false; break; }
                if($allEmpty){
                    $failedCount++;
                    fputcsv($fhFailed, array_merge(array_values($assoc), ['empty_row']));
                    continue;
                }

                $batch[] = $assoc;
                if(count($batch) >= $batchSize){
                    list($ins,$fail) = $this->insertBatch($batch, $columns);
                    $importedCount += $ins;
                    $failedCount += $fail;
                    foreach($batch as $r){ fputcsv($fhSuccess, array_values($r)); }
                    $batch = [];
                }
            }

            if(count($batch)){
                list($ins,$fail) = $this->insertBatch($batch, $columns);
                $importedCount += $ins;
                $failedCount += $fail;
                foreach($batch as $r){ fputcsv($fhSuccess, array_values($r)); }
            }

            fwrite($log, "Chunk {$chunkIndex} Imported: {$importedCount}, Failed: {$failedCount}, RowsProcessed: {$rowCount}\n");

            fclose($fhSuccess);
            fclose($fhFailed);
            fclose($log);
            return ['imported'=>$importedCount,'failed'=>$failedCount,'total'=>$rowCount,'success_file'=>$successFile,'failed_file'=>$failedFile, 'log'=>$logFile];
        }catch(\Exception $e){
            fwrite($log, "Exception: " . $e->getMessage() . "\n");
            fclose($fhSuccess);
            fclose($fhFailed);
            fclose($log);
            throw $e;
        }
    }

    // legacy whole-file support
    protected function processWholeFile($job){
        $file = $job['file_path'];
        $opts = json_decode($job['options'] ?? '{}', true) ?: [];
        $omit = isset($opts['omit_columns']) ? $opts['omit_columns'] : [];
        $batchSize = isset($opts['batch_size']) ? (int)$opts['batch_size'] : $this->batchSize;

        $successFile = $this->outputDir . "/ImportedRecords_{$job['id']}.csv";
        $failedFile = $this->outputDir . "/FailedRecords_{$job['id']}.csv";
        $logFile = $this->logDir . "/import_{$job['id']}.log";

        $fhSuccess = fopen($successFile, 'w');
        $fhFailed = fopen($failedFile, 'w');
        $log = fopen($logFile, 'a');

        try{
            $spl = new \SplFileObject($file);
            $spl->setFlags(\SplFileObject::READ_CSV);
            $spl->setCsvControl($this->delimiter, $this->enclosure, $this->escape);

            $header = [];
            $rowCount = 0;
            $importedCount = 0;
            $failedCount = 0;
            $batch = [];
            foreach ($spl as $row){
                if($row === [null] || $row === false) continue;
                if(!$header){
                    $header = $row;
                    $columns = [];
                    foreach($header as $i => $col){
                        if(in_array($col, $omit)) continue;
                        $columns[] = $col;
                    }
                    fputcsv($fhSuccess, $columns);
                    fputcsv($fhFailed, array_merge($columns, ['_error']));
                    continue;
                }

                $rowCount++;
                $assoc = [];
                foreach($header as $i => $col){
                    if(in_array($col, $omit)) continue;
                    $assoc[$col] = isset($row[$i]) ? $row[$i] : null;
                }

                $allEmpty = true;
                foreach($assoc as $v) if($v !== null && $v !== '') { $allEmpty = false; break; }
                if($allEmpty){
                    $failedCount++;
                    fputcsv($fhFailed, array_merge(array_values($assoc), ['empty_row']));
                    continue;
                }

                $batch[] = $assoc;

                if(count($batch) >= $batchSize){
                    list($ins,$fail) = $this->insertBatch($batch, $columns);
                    $importedCount += $ins;
                    $failedCount += $fail;
                    foreach($batch as $r){ fputcsv($fhSuccess, array_values($r)); }
                    $batch = [];
                }
            }

            if(count($batch)){
                list($ins,$fail) = $this->insertBatch($batch, $columns);
                $importedCount += $ins;
                $failedCount += $fail;
                foreach($batch as $r){ fputcsv($fhSuccess, array_values($r)); }
            }

            fwrite($log, "Imported: {$importedCount}, Failed: {$failedCount}, TotalRows: {$rowCount}\n");

            fclose($fhSuccess);
            fclose($fhFailed);
            fclose($log);
            return ['imported'=>$importedCount,'failed'=>$failedCount,'total'=>$rowCount,'success_file'=>$successFile,'failed_file'=>$failedFile, 'log'=>$logFile];
        }catch(\Exception $e){
            fwrite($log, "Exception: " . $e->getMessage() . "\n");
            fclose($fhSuccess);
            fclose($fhFailed);
            fclose($log);
            throw $e;
        }
    }

    protected function insertBatch(array $rows, array $columns){
        if(empty($rows)) return [0,0];
        $cols = array_map(function($c){ return "`".str_replace("`","``",$c)."`"; }, $columns);
        $placeholders = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
        $sql = "INSERT INTO `{$this->targetTable}` (" . implode(',', $cols) . ") VALUES ";
        $values = [];
        $parts = [];
        foreach($rows as $r){
            $parts[] = $placeholders;
            foreach($columns as $c){ $values[] = isset($r[$c]) ? $r[$c] : null; }
        }
        $sql .= implode(',', $parts);

        try{
            $this->pdo->beginTransaction();
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($values);
            $count = $stmt->rowCount();
            $this->pdo->commit();
            return [$count, 0];
        }catch(\PDOException $e){
            $this->pdo->rollBack();
            $ins = 0; $fail = 0;
            foreach($rows as $r){
                try{
                    $place = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
                    $sqlOne = "INSERT INTO `{$this->targetTable}` (" . implode(',', $cols) . ") VALUES " . $place;
                    $stmt = $this->pdo->prepare($sqlOne);
                    $vals = [];
                    foreach($columns as $c) $vals[] = isset($r[$c]) ? $r[$c] : null;
                    $stmt->execute($vals);
                    $ins++;
                }catch(\Exception $ex){
                    $fail++;
                }
            }
            return [$ins,$fail];
        }
    }
}
