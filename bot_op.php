<?php
// ============================================
// TELEGRAM BOT - OPTIMIZED FOR HIGH TRAFFIC
// Long Polling + Async + Worker Limits
// ============================================

require_once 'config.php';
require_once 'database.php';
require_once 'functions.php';
require_once 'card_checker.php';

class TelegramBot {
    private $botToken;
    private $ownerId;
    private $db;
    private $offset = 0;
    
    // Performance settings
    private $maxWorkers = 20;           // Maximum concurrent workers
    private $lastCleanup = 0;
    private $cleanupInterval = 300;     // Cleanup every 5 minutes
    private $maxJobAge = 180;           // Max job age: 3 minutes
    private $maxCookieAge = 86400;      // Max cookie age: 24 hours
    private $workerPriority = 10;       // Nice priority for Linux workers

    public function __construct() {
        $this->botToken = BOT_TOKEN;
        $this->ownerId = OWNER_ID;
        $this->db = new Database();
        
        // Performance tuning
        ini_set('memory_limit', '256M');
        ini_set('max_execution_time', '0'); // Unlimited for polling
        
        // Create required directories
        $this->ensureDirectories();
        
        echo "🚀 Bot started in OPTIMIZED polling mode\n";
        echo "⚡ Max concurrent workers: {$this->maxWorkers}\n";
        echo "🧹 Auto-cleanup: Every {$this->cleanupInterval}s\n";
        echo "📡 Waiting for messages...\n\n";
    }

    private function ensureDirectories() {
        $dirs = [
            __DIR__ . '/data/jobs',
            __DIR__ . '/tmp_cookies'
        ];
        
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
        }
    }

    public function startPolling() {
        while (true) {
            try {
                // Periodic maintenance
                $this->periodicCleanup();
                
                // Get updates with batching
                $updates = $this->getUpdates();
                
                if (!empty($updates)) {
                    foreach ($updates as $update) {
                        $this->handleUpdate($update);
                        $this->offset = $update['update_id'] + 1;
                    }
                }
                
                // Small delay to prevent excessive API calls
                usleep(100000); // 0.1 seconds
                
            } catch (Exception $e) {
                error_log("Polling error: " . $e->getMessage());
                echo "❌ Error: " . $e->getMessage() . "\n";
                sleep(5);
            }
        }
    }

    private function periodicCleanup() {
        $now = time();
        
        if ($now - $this->lastCleanup > $this->cleanupInterval) {
            $this->lastCleanup = $now;
            
            echo "\n🧹 Running periodic cleanup...\n";
            
            // Clean old jobs
            $jobsCleaned = $this->cleanOldJobs();
            echo "   ✓ Cleaned $jobsCleaned old job(s)\n";
            
            // Clean old cookies
            $cookiesCleaned = $this->cleanOldCookies();
            echo "   ✓ Cleaned $cookiesCleaned old cookie(s)\n";
            
            // Show current load
            $activeWorkers = $this->countActiveWorkers();
            echo "   📊 Active workers: $activeWorkers / {$this->maxWorkers}\n";
            
            // Memory usage
            $memUsage = round(memory_get_usage() / 1024 / 1024, 2);
            echo "   💾 Memory usage: {$memUsage}MB\n\n";
        }
    }

    private function cleanOldJobs() {
        $jobDir = __DIR__ . '/data/jobs';
        if (!is_dir($jobDir)) return 0;
        
        $files = glob($jobDir . '/*.json');
        $cleaned = 0;
        $now = time();
        
        foreach ($files as $file) {
            $age = $now - filemtime($file);
            if ($age > $this->maxJobAge) {
                @unlink($file);
                $cleaned++;
            }
        }
        
        // Clean old log files (1 hour)
        $logFiles = glob($jobDir . '/worker_*.log');
        foreach ($logFiles as $file) {
            $age = $now - filemtime($file);
            if ($age > 3600) {
                @unlink($file);
            }
        }
        
        return $cleaned;
    }

    private function cleanOldCookies() {
        $cookieDir = __DIR__ . '/tmp_cookies';
        if (!is_dir($cookieDir)) return 0;
        
        $files = glob($cookieDir . '/cookies_*.txt');
        $cleaned = 0;
        $now = time();
        
        foreach ($files as $file) {
            $age = $now - filemtime($file);
            if ($age > $this->maxCookieAge) {
                @unlink($file);
                $cleaned++;
            }
        }
        
        return $cleaned;
    }

    private function countActiveWorkers() {
        $isWindows = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN');
        
        if ($isWindows) {
            $output = @shell_exec('tasklist /FI "IMAGENAME eq php.exe" 2>NUL | find /C "php.exe"');
            return (int)trim($output);
        } else {
            $output = @shell_exec('ps aux | grep "card_worker.php" | grep -v grep | wc -l');
            return (int)trim($output);
        }
    }

    private function getUpdates() {
        $url = "https://api.telegram.org/bot{$this->botToken}/getUpdates";
        $params = [
            'offset' => $this->offset,
            'limit' => 100,              // Process up to 100 messages at once
            'timeout' => 40,             // Long polling timeout
            'allowed_updates' => ['message']
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url . '?' . http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 35,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            throw new Exception("cURL error: $error");
        }

        if ($httpCode !== 200) {
            throw new Exception("HTTP error: $httpCode");
        }

        $data = json_decode($response, true);
        
        if (!$data || !isset($data['ok']) || !$data['ok']) {
            $errorMsg = isset($data['description']) ? $data['description'] : 'Unknown error';
            throw new Exception("API error: $errorMsg");
        }

        return $data['result'] ?? [];
    }

    public function handleUpdate($update) {
        if (!isset($update['message'])) {
            return;
        }

        $message = $update['message'];
        $chatId = $message['chat']['id'];
        $userId = $message['from']['id'];
        $text = $message['text'] ?? '';
        $username = $message['from']['username'] ?? null;
        $firstName = $message['from']['first_name'] ?? null;
        $lastName = $message['from']['last_name'] ?? null;

        echo "📨 [{$userId}] $text\n";

        try {
            $this->db->createUser($userId, $username, $firstName, $lastName);
        } catch (Exception $e) {
            error_log("Error creating user: " . $e->getMessage());
        }

        // Route commands
        if (strpos($text, '/start') === 0) {
            $this->handleStart($chatId, $userId);
        } elseif (strpos($text, '/avs') === 0 || strpos($text, '/chk') === 0) {
            $this->handleAvs($chatId, $userId, $text);
        } elseif (strpos($text, '.addpoints') === 0) {
            $this->handleAddPoints($chatId, $userId, $text);
        } elseif (strpos($text, '/addpts') === 0) {
            $this->handleAddPts($chatId, $userId);
        } elseif (strpos($text, '/redeem') === 0) {
            $this->handleRedeem($chatId, $userId, $text);
        } elseif (strpos($text, '/creategift') === 0) {
            $this->handleCreateGift($chatId, $userId, $text);
        } elseif (strpos($text, '/balance') === 0) {
            $this->handleBalance($chatId, $userId);
        } elseif (strpos($text, '/help') === 0) {
            $this->handleHelp($chatId);
        } elseif (strpos($text, '/stats') === 0) {
            $this->handleStats($chatId, $userId);
        }
    }

    private function handleStart($chatId, $userId) {
        try {
            $user = $this->db->getUser($userId);
            $points = $user['points'] ?? 0;

            $message = "💩 *HAHAHA BOBO* 💩\n\n";
            $message .= "👤 *Welcome Back!*\n";
            $message .= "💰 Balance: `{$points} points`\n\n";
            $message .= "📋 *Available Commands:*\n";
            $message .= "• `/avs` or `/chk` - Check card\n";
            $message .= "• `/balance` - View points\n";
            $message .= "• `/redeem` - Redeem code\n";
            $message .= "• `/help` - Show help\n\n";
            $message .= "🖥️ *Gateway Status:*\n";
            $message .= "• AVS Checker: 🟢 *ONLINE*\n";
            $message .= "• CHK Checker: 🔴 *OFFLINE*\n\n";
            $message .= "💡 Each check costs *1 point*\n";
            $message .= "🎁 Hulaan mo sino owner!";

            $this->sendMessage($chatId, $message);
        } catch (Exception $e) {
            error_log("Error in handleStart: " . $e->getMessage());
            $this->sendMessage($chatId, "❌ *SYSTEM ERROR*\n\nFailed to start. Please contact the owner.");
        }
    }

    private function handleAvs($chatId, $userId, $text) {
        try {
            $user = $this->db->getUser($userId);
            $points = $user['points'] ?? 0;

            if ($points < POINTS_PER_CHECK) {
                $this->sendMessage($chatId, "❌ *INSUFFICIENT POINTS*\n\n💰 Current Balance: `{$points} points`\n🎯 Required: `" . POINTS_PER_CHECK . " points`\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Contact owner for points");
                return;
            }

            $card = trim(str_replace(['/avs', '/chk'], '', $text));
            
            if (empty($card)) {
                $this->sendMessage($chatId, "❌ *INVALID FORMAT*\n\n📝 *Usage:*\n`/avs card|mm|yyyy|cvv`\n`/chk card|mm|yyyy|cvv`\n\n💳 *Example:*\n`/avs 4111111111111111|12|2025|123`\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Format: card|month|year|cvv");
                return;
            }

            echo "🔍 [{$userId}] Card check started (ASYNC)...\n";

            $processingResponse = $this->sendMessage($chatId, "🔄 *PROCESSING...*\n\n⏳ Checking card...\n🔜 Please wait...");
            $processingData = json_decode($processingResponse, true);
            $processingMessageId = $processingData['result']['message_id'] ?? null;

            $this->db->deductPoints($userId, POINTS_PER_CHECK);

            // Launch async worker with load balancing
            $this->checkCardAsync($chatId, $userId, $card, $processingMessageId);

        } catch (Exception $e) {
            error_log("Error in handleAvs: " . $e->getMessage());
            $this->sendMessage($chatId, "❌ *SYSTEM ERROR*\n\n⚠️ An error occurred\n\n📝 Error: " . substr($e->getMessage(), 0, 50) . "...\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Please try again or contact owner");
        }
    }

    private function checkCardAsync($chatId, $userId, $card, $processingMessageId) {
        try {
            // Check worker load
            $activeWorkers = $this->countActiveWorkers();
            
            // If max workers reached, fallback to sync
            if ($activeWorkers >= $this->maxWorkers) {
                echo "⚠️  [{$userId}] Max workers ($activeWorkers/{$this->maxWorkers}) - Using SYNC\n";
                return $this->processSynchronous($chatId, $userId, $card, $processingMessageId);
            }
            
            // Create job
            $jobId = uniqid('job_', true);
            $jobDir = __DIR__ . '/data/jobs';
            $jobFile = $jobDir . '/' . $jobId . '.json';
            
            $user = $this->db->getUser($userId);
            $username = isset($user['username']) && $user['username'] ? "@" . $user['username'] : "User ID: $userId";
            
            $jobData = [
                'chatId' => $chatId,
                'userId' => $userId,
                'card' => $card,
                'processingMessageId' => $processingMessageId,
                'botToken' => $this->botToken,
                'username' => $username,
                'createdAt' => time()
            ];
            
            if (!file_put_contents($jobFile, json_encode($jobData))) {
                throw new Exception("Failed to create job file");
            }
            
            // Launch worker
            $workerScript = __DIR__ . '/card_worker.php';
            $phpBinary = PHP_BINARY;
            $isWindows = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN');
            
            if ($isWindows) {
                $command = "start /B \"\" \"$phpBinary\" \"$workerScript\" \"$jobId\" >NUL 2>&1";
                pclose(popen($command, "r"));
            } else {
                // Linux with nice priority for better load distribution
                $logFile = $jobDir . '/worker_' . $jobId . '.log';
                $command = sprintf(
                    'nice -n %d %s %s %s > %s 2>&1 &',
                    $this->workerPriority,
                    escapeshellarg($phpBinary),
                    escapeshellarg($workerScript),
                    escapeshellarg($jobId),
                    escapeshellarg($logFile)
                );
                exec($command);
            }
            
            echo "✅ [{$userId}] Worker launched: $jobId (Load: $activeWorkers/{$this->maxWorkers})\n";
            
        } catch (Exception $e) {
            error_log("checkCardAsync error: " . $e->getMessage());
            echo "⚠️  [{$userId}] Async failed - Using SYNC fallback\n";
            $this->processSynchronous($chatId, $userId, $card, $processingMessageId);
        }
    }

    private function processSynchronous($chatId, $userId, $card, $processingMessageId) {
        $result = checkCard($card);
        
        if ($processingMessageId) {
            $this->deleteMessage($chatId, $processingMessageId);
        }
        
        $user = $this->db->getUser($userId);
        $username = isset($user['username']) && $user['username'] ? "@" . $user['username'] : "User ID: $userId";
        $remainingPoints = $user['points'] ?? 0;
        
        $result = $result . "\n━━━━━━━━━━━━━━━━━━━━━━━\n💰 *Remaining:* `{$remainingPoints} points`\nUser: {$username}";
        
        $this->db->logCheck($userId, $card, $result, POINTS_PER_CHECK);
        $this->sendMessage($chatId, $result);
        
        echo "✅ [{$userId}] Card check completed (SYNC)\n";
    }

    // ... (Include all other methods: handleAddPoints, handleAddPts, handleRedeem, etc.)
    // Copy from original bot_polling.php starting from line 418

    private function handleAddPoints($chatId, $userId, $text) {
        try {
            if ($userId != $this->ownerId) {
                $this->sendMessage($chatId, "❌ *ACCESS DENIED*\n\n🚫 Owner-only command");
                return;
            }

            $parts = explode(' ', $text, 3);
            if (count($parts) < 3) {
                $this->sendMessage($chatId, "❌ *INVALID FORMAT*\n\n📝 *Usage:*\n`.addpoints user_id amount`\n\n💳 *Example:*\n`.addpoints 123456789 100`");
                return;
            }

            $targetUserId = intval($parts[1]);
            $amount = intval($parts[2]);

            if ($amount <= 0) {
                $this->sendMessage($chatId, "❌ *INVALID AMOUNT*\n\n⚠️ Amount must be positive");
                return;
            }

            $this->db->updateUserPoints($targetUserId, $amount);
            $this->sendMessage($chatId, "✅ *SUCCESS*\n\n💰 Added: `{$amount} points`\n👤 User: `{$targetUserId}`\n\n━━━━━━━━━━━━━━━━━━━━━━━\n✨ Points updated successfully");
        } catch (Exception $e) {
            error_log("Error in handleAddPoints: " . $e->getMessage());
            $this->sendMessage($chatId, "❌ *SYSTEM ERROR*\n\n⚠️ Failed to add points");
        }
    }

    private function handleAddPts($chatId, $userId) {
        try {
            $availableCodes = $this->db->getAvailableGiftCodes();

            if (empty($availableCodes)) {
                $this->sendMessage($chatId, "🎁 *GIFT CODES*\n\n❌ No codes available\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Check back later");
                return;
            }

            $message = "🎁 *GIFT CODES*\n\n📋 *Available Codes:*\n━━━━━━━━━━━━━━━━━━━━━━━\n";
            $index = 1;
            foreach ($availableCodes as $code) {
                $codeStr = $code['code'];
                $points = $code['points'];
                $message .= "`{$index}.` `{$codeStr}`\n   💰 {$points} points\n\n";
                $index++;
            }

            $message .= "━━━━━━━━━━━━━━━━━━━━━━━\n📝 *How to redeem:*\n`/redeem [CODE]`\n\n💡 Example:\n`/redeem BOBO-9V1E-57AX-GT6R`";

            $this->sendMessage($chatId, $message);
        } catch (Exception $e) {
            error_log("Error in handleAddPts: " . $e->getMessage());
            $this->sendMessage($chatId, "❌ *SYSTEM ERROR*\n\n⚠️ Failed to load gift codes");
        }
    }

    private function handleRedeem($chatId, $userId, $text) {
        try {
            $parts = explode(' ', $text, 2);
            if (count($parts) < 2) {
                $this->sendMessage($chatId, "❌ *INVALID FORMAT*\n\n📝 *Usage:*\n`/redeem [CODE]`\n\n💡 *Example:*\n`/redeem BOBO-9V1E-57AX-GT6R`\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Type `/addpts` to view codes");
                return;
            }

            $code = strtoupper(trim($parts[1]));

            $giftCode = $this->db->getGiftCode($code);
            if (!$giftCode) {
                $this->sendMessage($chatId, "❌ *INVALID CODE*\n\n🚫 Code does not exist\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Type `/addpts` for available codes");
                return;
            }

            if ($giftCode['is_used']) {
                $this->sendMessage($chatId, "❌ *CODE USED*\n\n⚠️ Code already redeemed\n\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Type `/addpts` for available codes");
                return;
            }

            $points = $giftCode['points'];
            $this->db->redeemGiftCode($code, $userId);
            $this->db->updateUserPoints($userId, $points);

            $user = $this->db->getUser($userId);
            $newBalance = $user['points'] ?? 0;

            $message = "✅ *SUCCESS!*\n\n🎫 *Code:* `{$code}`\n💰 *Received:* `{$points} points`\n💵 *New Balance:* `{$newBalance} points`\n\n━━━━━━━━━━━━━━━━━━━━━━━\n🎉 Enjoy your points!";

            $this->sendMessage($chatId, $message);
        } catch (Exception $e) {
            error_log("Error in handleRedeem: " . $e->getMessage());
            $this->sendMessage($chatId, "❌ *SYSTEM ERROR*\n\n⚠️ Failed to redeem code");
        }
    }

    private function handleCreateGift($chatId, $userId, $text) {
        try {
            if ($userId != $this->ownerId) {
                $this->sendMessage($chatId, "❌ *ACCESS DENIED*\n\n🚫 Owner-only command");
                return;
            }

            $parts = explode(' ', $text);
            if (count($parts) < 3) {
                $this->sendMessage($chatId, "❌ *INVALID FORMAT*\n\n📝 *Usage:*\n`/creategift [COUNT] [POINTS]`\n\n💡 *Example:*\n`/creategift 5 25`");
                return;
            }

            $count = intval($parts[1]);
            $points = intval($parts[2]);

            if ($count <= 0 || $count > 20) {
                $this->sendMessage($chatId, "❌ *INVALID COUNT*\n\n⚠️ Count: 1-20 codes only");
                return;
            }

            if ($points <= 0) {
                $this->sendMessage($chatId, "❌ *INVALID POINTS*\n\n⚠️ Points must be positive");
                return;
            }

            $createdCodes = [];
            for ($i = 0; $i < $count; $i++) {
                $code = $this->generateGiftCode();
                $this->db->createGiftCode($code, $points);
                $createdCodes[] = $code;
            }

            $message = "✅ *CODES CREATED*\n\n💰 Points: `{$points}` per code\n🎫 Total: `{$count}` codes\n\n━━━━━━━━━━━━━━━━━━━━━━━\n📋 *Generated Codes:*\n\n";
            $index = 1;
            foreach ($createdCodes as $code) {
                $message .= "`{$index}.` `{$code}`\n";
                $index++;
            }
            $message .= "\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Users can redeem with:\n`/redeem [CODE]`";

            $this->sendMessage($chatId, $message);
        } catch (Exception $e) {
            error_log("Error in handleCreateGift: " . $e->getMessage());
            $this->sendMessage($chatId, "❌ *SYSTEM ERROR*\n\n⚠️ Failed to create codes");
        }
    }

    private function generateGiftCode() {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $parts = [];
        for ($i = 0; $i < 4; $i++) {
            $part = '';
            for ($j = 0; $j < 4; $j++) {
                $part .= $chars[rand(0, strlen($chars) - 1)];
            }
            $parts[] = $part;
        }
        return "BOBO-" . implode('-', $parts);
    }

    private function handleBalance($chatId, $userId) {
        try {
            $user = $this->db->getUser($userId);
            $points = $user['points'] ?? 0;

            $message = "💰 *YOUR BALANCE*\n\n💵 Points: `{$points}`\n━━━━━━━━━━━━━━━━━━━━━━━\n💳 Cost per check: `" . POINTS_PER_CHECK . " point(s)`\n\n";

            if ($points < POINTS_PER_CHECK) {
                $message .= "❌ *Insufficient Points*\n━━━━━━━━━━━━━━━━━━━━━━━\n💡 Contact owner for points";
            } else {
                $checksRemaining = floor($points / POINTS_PER_CHECK);
                $message .= "✅ *Available Checks*\n━━━━━━━━━━━━━━━━━━━━━━━\n🔢 You can check: `{$checksRemaining}` card(s)";
            }

            $this->sendMessage($chatId, $message);
        } catch (Exception $e) {
            error_log("Error in handleBalance: " . $e->getMessage());
            $this->sendMessage($chatId, "❌ *SYSTEM ERROR*\n\n⚠️ Failed to retrieve balance");
        }
    }

    private function handleHelp($chatId) {
        $message = "📋 *COMMANDS*\n\n🔰 *Basic Commands:*\n━━━━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "├ `/start` - Start bot & view balance\n";
        $message .= "├ `/avs` or `/chk` - Check card\n";
        $message .= "├ `/balance` - View points\n";
        $message .= "├ `/addpts` - View gift codes\n";
        $message .= "├ `/redeem [code]` - Redeem code\n";
        $message .= "├ `/help` - Show this help\n";
        $message .= "└ `/stats` - Bot stats (owner)\n\n";
        $message .= "💳 *Card Format:*\n━━━━━━━━━━━━━━━━━━━━━━━\n`card|month|year|cvv`\n\n";
        $message .= "📝 *Examples:*\n━━━━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "`/avs 4111111111111111|12|2025|123`\n";
        $message .= "`/chk 4111111111111111|12|2025|123`\n\n";
        $message .= "💰 *Points System:*\n━━━━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "• Each check: `1 point`\n";
        $message .= "• Get points: Redeem gift codes\n";
        $message .= "• Check balance: `/balance`";

        $this->sendMessage($chatId, $message);
    }

    private function handleStats($chatId, $userId) {
        try {
            if ((int)$userId !== (int)$this->ownerId) {
                $this->sendMessage($chatId, "❌ *ACCESS DENIED*\n\n🚫 Owner-only command");
                return;
            }

            $stats = $this->db->getUserStats();
            $users = $this->db->getAllUsers();
            $activeWorkers = $this->countActiveWorkers();

            $message = "📊 *BOT STATISTICS*\n\n📈 *Overview:*\n━━━━━━━━━━━━━━━━━━━━━━━\n";
            $message .= "👥 Users: `{$stats['total_users']}`\n";
            $message .= "💰 Points: `{$stats['total_points']}`\n";
            $message .= "🔍 Checks: `{$stats['total_checks']}`\n";
            $message .= "⚡ Workers: `{$activeWorkers} / {$this->maxWorkers}`\n\n";
            $message .= "👤 *Recent Users:*\n━━━━━━━━━━━━━━━━━━━━━━━\n";

            $recentUsers = array_slice($users, -5, 5, true);
            foreach ($recentUsers as $uid => $user) {
                $username = isset($user['username']) && $user['username'] ? "@" . $user['username'] : "No username";
                $username = str_replace(['_', '*', '[', ']', '(', ')', '~', '`', '>', '#', '+', '-', '=', '|', '{', '}', '.', '!'], 
                                       ['\\_', '\\*', '\\[', '\\]', '\\(', '\\)', '\\~', '\\`', '\\>', '\\#', '\\+', '\\-', '\\=', '\\|', '\\{', '\\}', '\\.', '\\!'], 
                                       $username);
                $points = isset($user['points']) ? $user['points'] : 0;
                $message .= "• {$username}\n  💰 {$points} pts\n";
            }
            
            $message .= "\n━━━━━━━━━━━━━━━━━━━━━━━\n✨ System running smoothly";

            $this->sendMessage($chatId, $message);
        } catch (Exception $e) {
            error_log("Error in handleStats: " . $e->getMessage());
            $this->sendMessage($chatId, "❌ *SYSTEM ERROR*\n\n⚠️ Failed to retrieve stats");
        }
    }

    private function sendMessage($chatId, $text, $parseMode = 'Markdown') {
        $url = "https://api.telegram.org/bot{$this->botToken}/sendMessage";
        $data = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $result = curl_exec($ch);
        curl_close($ch);

        return $result;
    }

    private function deleteMessage($chatId, $messageId) {
        $url = "https://api.telegram.org/bot{$this->botToken}/deleteMessage";
        $data = [
            'chat_id' => $chatId,
            'message_id' => $messageId
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $result = curl_exec($ch);
        curl_close($ch);

        return $result;
    }
}

// Start the optimized bot
try {
    $bot = new TelegramBot();
    $bot->startPolling();
} catch (Exception $e) {
    error_log("Fatal error: " . $e->getMessage());
    echo "❌ Fatal error: " . $e->getMessage() . "\n";
    exit(1);
}
?>
