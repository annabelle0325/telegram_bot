<?php
/**
 * ============================================
 * ASYNC CARD CHECKER WORKER (ENHANCED)
 * Processes card checks in background
 * Handles concurrent users properly
 * ============================================
 */

// Prevent direct execution without job ID
if (!isset($argv[1])) {
    error_log("Worker: No job ID provided");
    exit(1);
}

$jobId = $argv[1];
$pid = getmypid();
error_log("Worker started: Job $jobId, PID $pid");

try {
    // Set execution parameters
    set_time_limit(120); // 2 minutes max
    ini_set('memory_limit', '128M');
    
    // Get job file path
    $jobDir = __DIR__ . '/data/jobs';
    $jobFile = $jobDir . '/' . $jobId . '.json';
    
    // Check if job file exists
    if (!file_exists($jobFile)) {
        error_log("Worker: Job file not found: $jobFile");
        exit(1);
    }
    
    // Read job data with file locking (prevent corruption)
    $fp = fopen($jobFile, 'r');
    if (!$fp) {
        error_log("Worker: Cannot open job file: $jobFile");
        exit(1);
    }
    
    if (!flock($fp, LOCK_SH)) {
        error_log("Worker: Cannot lock job file: $jobFile");
        fclose($fp);
        exit(1);
    }
    
    $jobDataJson = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    
    $jobData = json_decode($jobDataJson, true);
    
    if (!$jobData) {
        error_log("Worker: Invalid job data in $jobFile");
        @unlink($jobFile);
        exit(1);
    }
    
    // Extract job parameters
    $chatId = $jobData['chatId'];
    $userId = $jobData['userId'];
    $card = $jobData['card'];
    $processingMessageId = $jobData['processingMessageId'];
    $botToken = $jobData['botToken'];
    $username = $jobData['username'] ?? "User ID: $userId";
    
    error_log("Worker: Processing - User: $userId, Card: " . substr($card, 0, 4) . "****");
    
    // Include required files
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/functions.php';
    require_once __DIR__ . '/card_checker.php';
    
    // Verify required functions exist
    if (!function_exists('checkCard')) {
        error_log("Worker ERROR: checkCard() function not found!");
        throw new Exception("checkCard() function not available");
    }
    
    if (!function_exists('runAuthNetCheck')) {
        error_log("Worker ERROR: runAuthNetCheck() function not found!");
        throw new Exception("runAuthNetCheck() function not available");
    }
    
    error_log("Worker: All required functions loaded successfully");
    
    // Initialize database
    $db = new Database();
    
    // ===== PERFORM CARD CHECK =====
    error_log("Worker: Starting checkCard()");
    error_log("Worker: About to call checkCard() from card_checker.php");
    error_log("Worker: Card data: " . substr($card, 0, 6) . "****");
    
    $startTime = microtime(true);
    
    // Call checkCard function (defined in card_checker.php)
    $result = checkCard($card);
    
    $duration = round(microtime(true) - $startTime, 2);
    error_log("Worker: checkCard() completed in {$duration}s");
    error_log("Worker: Result preview: " . substr($result, 0, 100));
    
    // Validate result
    if (empty($result)) {
        error_log("Worker: Empty result from checkCard()");
        $result = "❌ *CHECK FAILED*\n\nNo response from card checker\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Please try again";
    } else {
        // Get updated user points
        $user = $db->getUser($userId);
        $remainingPoints = $user['points'] ?? 0;
        
        // Add points and user info to result
        $result = $result . "\n━━━━━━━━━━━━━━━━━━━━━━━\n💰 *Remaining:* `{$remainingPoints} points`\nUser: {$username}";
        
        // Log the check with file locking
        $db->logCheck($userId, $card, $result, POINTS_PER_CHECK);
        error_log("Worker: Check logged to database");
    }
    
    // Delete processing message if exists
    if ($processingMessageId) {
        $deleted = deleteMessage($botToken, $chatId, $processingMessageId);
        if ($deleted) {
            error_log("Worker: Processing message deleted (ID: $processingMessageId)");
        } else {
            error_log("Worker: Failed to delete processing message");
        }
    }
    
    // Send final result
    $sent = sendMessage($botToken, $chatId, $result);
    if ($sent) {
        error_log("Worker: Result sent to chat $chatId");
    } else {
        error_log("Worker: Failed to send result");
    }
    
    // Clean up job file
    if (@unlink($jobFile)) {
        error_log("Worker: Job file deleted successfully");
    } else {
        error_log("Worker: Warning - Could not delete job file: $jobFile");
    }
    
    error_log("Worker: Job $jobId completed successfully (Total time: " . round(microtime(true) - $startTime, 2) . "s)");
    exit(0);
    
} catch (Exception $e) {
    error_log("Worker EXCEPTION: " . $e->getMessage());
    error_log("Worker Stack trace: " . $e->getTraceAsString());
    
    // Try to notify user of error
    if (isset($botToken) && isset($chatId)) {
        $errorText = "❌ *PROCESSING ERROR*\n\n⚠️ Card check failed\n\n📝 Error: " . substr($e->getMessage(), 0, 100) . "\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Please try again or contact owner";
        sendMessage($botToken, $chatId, $errorText);
    }
    
    // Clean up job file
    if (isset($jobFile) && file_exists($jobFile)) {
        @unlink($jobFile);
    }
    
    exit(1);
}

/**
 * Send message to Telegram with error handling
 */
function sendMessage($botToken, $chatId, $text) {
    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    
    $data = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'Markdown'
    ];
    
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    
    if ($curlError) {
        error_log("Worker: sendMessage cURL error: $curlError");
        return false;
    }
    
    if ($httpCode !== 200) {
        error_log("Worker: sendMessage HTTP error $httpCode: " . substr($response, 0, 200));
        return false;
    }
    
    return true;
}

/**
 * Delete message from Telegram with error handling
 */
function deleteMessage($botToken, $chatId, $messageId) {
    $url = "https://api.telegram.org/bot{$botToken}/deleteMessage";
    
    $data = [
        'chat_id' => $chatId,
        'message_id' => $messageId
    ];
    
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    
    if ($curlError) {
        error_log("Worker: deleteMessage cURL error: $curlError");
        return false;
    }
    
    if ($httpCode !== 200) {
        error_log("Worker: deleteMessage HTTP error $httpCode: " . substr($response, 0, 200));
        return false;
    }
    
    return true;
}
?>
