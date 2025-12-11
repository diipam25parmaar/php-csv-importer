#!/usr/bin/env bash
# Start worker in background
php worker.php > storage/logs/worker.out 2>&1 &
