<?php
/**
 * FINAL INTEGRATED SOLUTION
 * card_checker.php - Works with bot.php, authnet_fixed.php, functions.php
 * 
 * This is the BRIDGE that makes everything work together
 */

require_once 'functions.php';
require_once 'authnet_fixed.php';

/**
 * Main function to check a card
 * Called by: bot.php → checkCard($card)
 * Calls: authnet_fixed.php
 */
function checkCard($card) {
    try {
        // Validate and parse card format
        $parts = explode('|', trim($card));
        
        if (count($parts) !== 4) {
            return "❌ *INVALID FORMAT*\n\nExpected: `cardnumber|month|year|cvv`";
        }

        $cardNumber = trim($parts[0]);
        $month = trim($parts[1]);
        $year = trim($parts[2]);
        $cvv = trim($parts[3]);

        // Basic validation
        if (!is_numeric($cardNumber) || strlen($cardNumber) < 13) {
            return "❌ *INVALID CARD NUMBER*";
        }

        if (!is_numeric($month) || $month < 1 || $month > 12) {
            return "❌ *INVALID MONTH*";
        }

        if (!is_numeric($year) || strlen($year) < 2) {
            return "❌ *INVALID YEAR*";
        }

        // CVV validation - allow 1-4 digits (since we use it as quantity in authnet_fixed.php)
        if (!is_numeric($cvv) || strlen($cvv) < 1 || strlen($cvv) > 4) {
            return "❌ *INVALID CVV/QUANTITY*";
        }

        // Format year to 2 digits if needed
        if (strlen($year) === 4) {
            $year = substr($year, -2);
        }

        // Pad month with leading zero
        $month = str_pad($month, 2, '0', STR_PAD_LEFT);

        error_log("Card check initiated: " . maskCard($cardNumber));

        // ✅ CRITICAL: Call performCardCheck which runs authnet_fixed.php
        $result = performCardCheck($cardNumber, $month, $year, $cvv, $card);

        error_log("Card check result: " . substr($result, 0, 100));

        return formatResponse($result, $card);

    } catch (Exception $e) {
        error_log("Error in checkCard: " . $e->getMessage());
        return "❌ *ERROR* " . $e->getMessage();
    }
}

/**
 * Execute authnet_fixed.php with proper variable passing
 */
function performCardCheck($cardNumber, $month, $year, $cvv, $card) {
    ob_start();
    
    // ✅ THESE GLOBALS ARE WHAT authnet_fixed.php NEEDS
    $GLOBALS['cc'] = $cardNumber;
    $GLOBALS['mm'] = $month;
    $GLOBALS['yy'] = $year;
    $GLOBALS['cvv2'] = $cvv;
    $GLOBALS['card'] = $card;
    
    // Call the function in authnet_fixed.php
    $result = runAuthNetCheck();
    
    ob_end_clean();
    return $result;
}

/**
* Format response for Telegram
*/
function formatResponse($responseData, $card) {
    if (empty($responseData)) {
        // Instead of generic NO RESPONSE, check what actually happened
        error_log("ERROR: Empty response from authnet_fixed.php");
        error_log("This means runAuthNetCheck() returned nothing");
        return "❌ *ERROR: Card checker returned empty response*\n\nPlease check the PHP error log for details.";
    }
    
    // Just return the response as-is since authnet_fixed.php already has the header
    return $responseData;
}

function extractStatus($responseData) {
    $clean = strip_tags($responseData);
    // Check for formatted LIVE character (𝐋𝐈𝐕𝐄) or plain LIVE
    if (preg_match('/(𝐋𝐈𝐕𝐄|LIVE)/i', $clean)) return 'LIVE';
    if (preg_match('/(𝐃𝐄𝐀𝐃|DEAD)/i', $clean)) return 'DEAD';
    if (preg_match('/CVV|WRONG/i', $clean)) return 'CVV';
    if (preg_match('/ERROR|FAIL/i', $clean)) return 'ERROR';
    return 'RESULT';
}

function extractMessage($responseData) {
    $clean = htmlspecialchars_decode(strip_tags($responseData));
    $clean = preg_replace('/^(DEAD|LIVE|RESULT|ERROR)\s*\|\s*/i', '', $clean);
    $clean = preg_replace('/𝐂𝐚𝐫𝐝:\s*[^\n]*/i', '', $clean);
    $clean = preg_replace('/𝐌𝐞𝐬𝐬𝐚𝐠𝐞:\s*/i', '', $clean);
    return trim(preg_replace('/\n+/', '\n', $clean));
}

function maskCard($cardNumber) {
    if (strlen($cardNumber) > 4) {
        return str_repeat('*', strlen($cardNumber) - 4) . substr($cardNumber, -4);
    }
    return $cardNumber;
}

?>