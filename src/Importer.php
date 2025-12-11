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

    public function process($job){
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
                if($row === [null] || $row === false) continue; // skip empty lines
                if(!$header){
                    $header = $row;
                    // filter out omitted columns at header stage
                    $columns = [];
                    foreach($header as $i => $col){
                        if(in_array($col, $omit)) continue;
                        $columns[] = $col;
                    }
                    // write headers to success/failed CSVs
                    fputcsv($fhSuccess, $columns);
                    fputcsv($fhFailed, array_merge($columns, ['_error']));
                    continue;
                }

                $rowCount++;
                // map to associative
                $assoc = [];
                foreach($header as $i => $col){
                    if(in_array($col, $omit)) continue;
                    $assoc[$col] = isset($row[$i]) ? $row[$i] : null;
                }

                // validate - simple example: skip rows where all fields empty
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
                    // write successes to file
                    foreach($batch as $r){ fputcsv($fhSuccess, array_values($r)); }
                    $batch = [];
                }
            }

            // remaining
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
            // fallback: insert rows one by one to capture failures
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
