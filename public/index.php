<?php
// Simple upload + preview UI (no frameworks)
// Copy this file to a web-accessible public folder and point your webserver to it.
$base = realpath(__DIR__ . '/../');
$storage = $base . '/storage/jobs';
if(!is_dir($storage)) mkdir($storage, 0777, true);
?>
<!doctype html>
<html>
<head><meta charset="utf-8"><title>CSV Importer - Upload</title></head>
<body>
<h1>CSV Importer</h1>
<form action="upload_handler.php" method="post" enctype="multipart/form-data">
  <label>CSV file: <input type="file" name="csvfile" accept=".csv" required></label><br><br>
  <label>Delimiter: <input type="text" name="delimiter" value="," maxlength="1" style="width:40px"></label><br>
  <label>Batch size: <input type="number" name="batch_size" value="1000"></label><br>
  <label>Columns to omit (comma separated): <input type="text" name="omit_columns" placeholder="col1,col2"></label><br>
  <button type="submit">Upload & Enqueue</button>
</form>
</body>
</html>
