<?php


require_once 'config.php';

class Database {
    private $usersFile;
    private $logsFile;
    private $giftCodesFile;
    
    public function __construct() {
        $this->usersFile = USERS_FILE;
        $this->logsFile = LOGS_FILE;
        $this->giftCodesFile = DATA_DIR . '/gift_codes.json';
        $this->initStorage();
    }
    
    public function initStorage() {

        if (!file_exists(DATA_DIR)) {
            if (!@mkdir(DATA_DIR, 0755, true)) {
                error_log("Failed to create data directory: " . DATA_DIR);
                throw new Exception("Failed to create data directory");
            }
        }
        

        if (!file_exists($this->usersFile)) {
            if (@file_put_contents($this->usersFile, json_encode([])) === false) {
                error_log("Failed to create users file: " . $this->usersFile);
                throw new Exception("Failed to create users file");
            }
        }
        

        if (!file_exists($this->logsFile)) {
            if (@file_put_contents($this->logsFile, json_encode([])) === false) {
                error_log("Failed to create logs file: " . $this->logsFile);
                throw new Exception("Failed to create logs file");
            }
        }
        

        if (!file_exists($this->giftCodesFile)) {
            $defaultCodes = [
                [
                    'code' => 'BOBO-EV9I-9Q4S-5B4U',
                    'points' => 25,
                    'is_used' => false,
                    'redeemed_by' => null,
                    'redeemed_at' => null,
                    'created_at' => date('Y-m-d H:i:s')
                ],
                [
                    'code' => 'BOBO-QPBJ-C9YB-HDBZ',
                    'points' => 25,
                    'is_used' => false,
                    'redeemed_by' => null,
                    'redeemed_at' => null,
                    'created_at' => date('Y-m-d H:i:s')
                ],
                [
                    'code' => 'BOBO-477Y-Y113-A0DD',
                    'points' => 25,
                    'is_used' => false,
                    'redeemed_by' => null,
                    'redeemed_at' => null,
                    'created_at' => date('Y-m-d H:i:s')
                ],
                [
                    'code' => 'BOBO-STV6-QKSE-A8HM',
                    'points' => 25,
                    'is_used' => false,
                    'redeemed_by' => null,
                    'redeemed_at' => null,
                    'created_at' => date('Y-m-d H:i:s')
                ],
                [
                    'code' => 'BOBO-9V1E-57AX-GT6R',
                    'points' => 25,
                    'is_used' => false,
                    'redeemed_by' => null,
                    'redeemed_at' => null,
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ];
            if (@file_put_contents($this->giftCodesFile, json_encode($defaultCodes, JSON_PRETTY_PRINT)) === false) {
                error_log("Failed to create gift codes file: " . $this->giftCodesFile);
                throw new Exception("Failed to create gift codes file");
            }
        }
    }
    
    private function readUsers() {
        if (!file_exists($this->usersFile)) {
            error_log("Users file does not exist: " . $this->usersFile);
            return [];
        }
        
        $fp = fopen($this->usersFile, 'r');
        if (!$fp) {
            error_log("Failed to open users file: " . $this->usersFile);
            return [];
        }
        
        // Acquire shared lock for reading
        if (flock($fp, LOCK_SH)) {
            $content = stream_get_contents($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            return json_decode($content, true) ?: [];
        }
        
        fclose($fp);
        error_log("Failed to acquire lock on users file");
        return [];
    }
    
    private function writeUsers($users) {
        $fp = fopen($this->usersFile, 'c');
        if (!$fp) {
            error_log("Failed to open users file for writing: " . $this->usersFile);
            throw new Exception("Failed to save user data");
        }
        
        // Acquire exclusive lock for writing
        if (flock($fp, LOCK_EX)) {
            ftruncate($fp, 0);
            fwrite($fp, json_encode($users, JSON_PRETTY_PRINT));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            return;
        }
        
        fclose($fp);
        error_log("Failed to acquire exclusive lock on users file");
        throw new Exception("Failed to save user data - file locked");
    }
    
    private function readLogs() {
        if (!file_exists($this->logsFile)) {
            error_log("Logs file does not exist: " . $this->logsFile);
            return [];
        }
        
        $fp = fopen($this->logsFile, 'r');
        if (!$fp) {
            error_log("Failed to open logs file: " . $this->logsFile);
            return [];
        }
        
        // Acquire shared lock for reading
        if (flock($fp, LOCK_SH)) {
            $content = stream_get_contents($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            return json_decode($content, true) ?: [];
        }
        
        fclose($fp);
        error_log("Failed to acquire lock on logs file");
        return [];
    }
    
    private function writeLogs($logs) {
        $fp = fopen($this->logsFile, 'c');
        if (!$fp) {
            error_log("Failed to open logs file for writing: " . $this->logsFile);
            throw new Exception("Failed to save logs");
        }
        
        // Acquire exclusive lock for writing
        if (flock($fp, LOCK_EX)) {
            ftruncate($fp, 0);
            fwrite($fp, json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            return;
        }
        
        fclose($fp);
        error_log("Failed to acquire exclusive lock on logs file");
        throw new Exception("Failed to save logs - file locked");
    }
    
    public function getUser($userId) {
        $users = $this->readUsers();
        return isset($users[$userId]) ? $users[$userId] : null;
    }
    
    public function createUser($userId, $username = null, $firstName = null, $lastName = null) {
        $users = $this->readUsers();
        
        if (!isset($users[$userId])) {
            $users[$userId] = [
                'user_id' => $userId,
                'username' => $username,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'points' => DEFAULT_POINTS,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s')
            ];
        } else {
            // Update existing user info
            $users[$userId]['username'] = $username;
            $users[$userId]['first_name'] = $firstName;
            $users[$userId]['last_name'] = $lastName;
            $users[$userId]['updated_at'] = date('Y-m-d H:i:s');
        }
        
        $this->writeUsers($users);
    }
    
    public function updateUserPoints($userId, $points) {
        $users = $this->readUsers();
        
        if (isset($users[$userId])) {
            $users[$userId]['points'] += $points;
            $users[$userId]['updated_at'] = date('Y-m-d H:i:s');
            $this->writeUsers($users);
        }
    }
    
    public function deductPoints($userId, $points) {
        $users = $this->readUsers();
        
        if (isset($users[$userId])) {
            $users[$userId]['points'] = max(0, $users[$userId]['points'] - $points);
            $users[$userId]['updated_at'] = date('Y-m-d H:i:s');
            $this->writeUsers($users);
        }
    }
    
    public function updateLastFreeClaim($userId, $date) {
        $users = $this->readUsers();
        
        if (isset($users[$userId])) {
            $users[$userId]['last_free_claim'] = $date;
            $users[$userId]['updated_at'] = date('Y-m-d H:i:s');
            $this->writeUsers($users);
        }
    }
    
    public function logCheck($userId, $cardNumber, $result, $pointsUsed = 1) {
        $logs = $this->readLogs();
        
        // Extract just the message from result
        $message = '';
        if (preg_match('/𝐌𝐞𝐬𝐬𝐚𝐠𝐞:\s*(.+?)(?:\n|$)/u', $result, $matches)) {
            $message = trim($matches[1]);
        } elseif (preg_match('/Message:\s*(.+?)(?:\n|$)/i', $result, $matches)) {
            $message = trim($matches[1]);
        }
        
        $logEntry = [
            'id' => uniqid(),
            'user_id' => $userId,
            'card_number' => $cardNumber,
            'message' => $message,
            'result' => $result,
            'points_used' => $pointsUsed,
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $logs[] = $logEntry;
        
        // Keep only last 1000 logs to prevent file from growing too large
        if (count($logs) > 1000) {
            $logs = array_slice($logs, -1000);
        }
        
        $this->writeLogs($logs);
    }
    
    public function getCheckHistory($userId, $limit = 10) {
        $logs = $this->readLogs();
        
        // Filter logs for this user and sort by date
        $userLogs = array_filter($logs, function($log) use ($userId) {
            return $log['user_id'] == $userId;
        });
        
        // Sort by created_at descending
        usort($userLogs, function($a, $b) {
            return strtotime($b['created_at']) - strtotime($a['created_at']);
        });
        
        return array_slice($userLogs, 0, $limit);
    }
    
    public function getAllUsers() {
        return $this->readUsers();
    }
    
    public function getUserStats() {
        $users = $this->readUsers();
        $logs = $this->readLogs();
        
        $totalUsers = count($users);
        $totalPoints = array_sum(array_column($users, 'points'));
        $totalChecks = count($logs);
        
        return [
            'total_users' => $totalUsers,
            'total_points' => $totalPoints,
            'total_checks' => $totalChecks
        ];
    }
    
    private function readGiftCodes() {
        if (!file_exists($this->giftCodesFile)) {
            error_log("Gift codes file does not exist: " . $this->giftCodesFile);
            return [];
        }
        
        $fp = fopen($this->giftCodesFile, 'r');
        if (!$fp) {
            error_log("Failed to open gift codes file: " . $this->giftCodesFile);
            return [];
        }
        
        // Acquire shared lock for reading
        if (flock($fp, LOCK_SH)) {
            $content = stream_get_contents($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            return json_decode($content, true) ?: [];
        }
        
        fclose($fp);
        error_log("Failed to acquire lock on gift codes file");
        return [];
    }
    
    private function writeGiftCodes($codes) {
        $fp = fopen($this->giftCodesFile, 'c');
        if (!$fp) {
            error_log("Failed to open gift codes file for writing: " . $this->giftCodesFile);
            throw new Exception("Failed to save gift codes data");
        }
        
        // Acquire exclusive lock for writing
        if (flock($fp, LOCK_EX)) {
            ftruncate($fp, 0);
            fwrite($fp, json_encode($codes, JSON_PRETTY_PRINT));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            return;
        }
        
        fclose($fp);
        error_log("Failed to acquire exclusive lock on gift codes file");
        throw new Exception("Failed to save gift codes - file locked");
    }
    
    public function getAvailableGiftCodes() {
        $codes = $this->readGiftCodes();
        
        // Filter out used codes
        return array_filter($codes, function($code) {
            return !$code['is_used'];
        });
    }
    
    public function getGiftCode($codeStr) {
        $codes = $this->readGiftCodes();
        
        foreach ($codes as $code) {
            if (strtoupper($code['code']) === strtoupper($codeStr)) {
                return $code;
            }
        }
        
        return null;
    }
    
    public function redeemGiftCode($codeStr, $userId) {
        $codes = $this->readGiftCodes();
        
        foreach ($codes as &$code) {
            if (strtoupper($code['code']) === strtoupper($codeStr)) {
                $code['is_used'] = true;
                $code['redeemed_by'] = $userId;
                $code['redeemed_at'] = date('Y-m-d H:i:s');
                break;
            }
        }
        
        $this->writeGiftCodes($codes);
    }
    
    public function createGiftCode($codeStr, $points) {
        $codes = $this->readGiftCodes();
        
        $newCode = [
            'code' => strtoupper($codeStr),
            'points' => $points,
            'is_used' => false,
            'redeemed_by' => null,
            'redeemed_at' => null,
            'created_at' => date('Y-m-d H:i:s')
        ];
        
        $codes[] = $newCode;
        
        $this->writeGiftCodes($codes);
    }
}
?>
