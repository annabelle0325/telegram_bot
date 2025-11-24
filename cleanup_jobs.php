<?php
/**
 * ============================================
 * JOB CLEANUP SCRIPT
 * Removes stale job files older than 5 minutes
 * Run via cron or manually
 * ============================================
 */

$jobDir = __DIR__ . '/data/jobs';

// Create jobs directory if not exists
if (!is_dir($jobDir)) {
    mkdir($jobDir, 0755, true);
    exit(0);
}

// Get all job files
$files = glob($jobDir . '/job_*.json');
$now = time();
$maxAge = 300; // 5 minutes
$cleaned = 0;

foreach ($files as $file) {
    $fileAge = $now - filemtime($file);
    
    if ($fileAge > $maxAge) {
        if (@unlink($file)) {
            error_log("Cleanup: Removed stale job file: " . basename($file) . " (age: {$fileAge}s)");
            $cleaned++;
        }
    }
}

if ($cleaned > 0) {
    error_log("Cleanup: Removed $cleaned stale job files");
}

exit(0);
?>
