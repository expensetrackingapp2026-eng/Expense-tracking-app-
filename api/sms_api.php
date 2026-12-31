<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../sms_engine/sms_engine.php';

function generateApiToken() {
    return bin2hex(random_bytes(32));
}

function authenticateUser() {
    global $conn;

    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

    // Some Apache/PHP setups (mod_php without CGI env passthrough) expose the
    // Authorization header only through the request-headers API.
    if ($authHeader === '') {
        $requestHeaders = function_exists('getallheaders')
            ? getallheaders()
            : (function_exists('apache_request_headers') ? apache_request_headers() : []);
        foreach ($requestHeaders as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $authHeader = $value;
                break;
            }
        }
    }

    if ($authHeader !== '') {
        $token = preg_replace('/^Bearer\s+/i', '', $authHeader);
        $token = trim($token);

        if (strlen($token) !== 64) return null;

        $stmt = $conn->prepare("SELECT user_id FROM sms_api_tokens WHERE api_token = ? AND is_active = 1");
        $stmt->bind_param("s", $token);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $stmt->close();

            $update = $conn->prepare("UPDATE sms_api_tokens SET last_used = NOW() WHERE api_token = ?");
            $update->bind_param("s", $token);
            $update->execute();
            $update->close();

            return $row['user_id'];
        }
        $stmt->close();
    }

    return null;
}

function jsonResponse($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data);
    exit;
}

$action = isset($_GET['action']) ? preg_replace('/[^a-z_]/', '', $_GET['action']) : '';

switch ($action) {

    case 'generate_token':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['error' => 'POST required'], 405);
        }
        if (!isset($_SESSION['user_id'])) {
            jsonResponse(['error' => 'Login required'], 401);
        }
        Security::verifyCsrf();

        $rate = Security::checkRateLimit('api_token_' . $_SESSION['user_id'], 5, 3600);
        if (!$rate['allowed']) {
            jsonResponse(['error' => $rate['message']], 429);
        }

        $token = generateApiToken();
        $device = Security::sanitizeString($_POST['device_name'] ?? 'Unknown Device');
        $user_id = $_SESSION['user_id'];

        $stmt = $conn->prepare("INSERT INTO sms_api_tokens(user_id, api_token, device_name) VALUES(?, ?, ?)");
        $stmt->bind_param("iss", $user_id, $token, $device);
        $stmt->execute();
        $stmt->close();

        jsonResponse(['success' => true, 'token' => $token, 'message' => 'Use this token in the Android app']);
        break;

    case 'receive_sms':
        $user_id = authenticateUser();
        if (!$user_id) {
            jsonResponse(['error' => 'Unauthorized. Invalid or missing API token.'], 401);
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['error' => 'POST required'], 405);
        }

        $rate = Security::checkRateLimit('sms_api_' . $user_id, 30, 60);
        if (!$rate['allowed']) {
            jsonResponse(['error' => $rate['message']], 429);
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['sender']) || !isset($input['body'])) {
            jsonResponse(['error' => 'Missing sender or body field'], 400);
        }

        $sender = trim($input['sender']);
        $body = trim($input['body']);

        if (strlen($sender) < 3 || strlen($sender) > 20) {
            jsonResponse(['error' => 'Invalid sender ID length'], 400);
        }
        if (strlen($body) < 10 || strlen($body) > 1000) {
            jsonResponse(['error' => 'Invalid SMS body length'], 400);
        }

        $engine = new SMSEngine($conn, $user_id);
        $result = $engine->validateAndProcess($sender, $body);

        jsonResponse($result);
        break;

    case 'receive_bulk':
        $user_id = authenticateUser();
        if (!$user_id) {
            jsonResponse(['error' => 'Unauthorized'], 401);
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['error' => 'POST required'], 405);
        }

        $rate = Security::checkRateLimit('sms_bulk_' . $user_id, 10, 60);
        if (!$rate['allowed']) {
            jsonResponse(['error' => $rate['message']], 429);
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['messages']) || !is_array($input['messages'])) {
            jsonResponse(['error' => 'Missing messages array'], 400);
        }

        $engine = new SMSEngine($conn, $user_id);
        $results = [];
        $count = 0;
        foreach ($input['messages'] as $msg) {
            if ($count >= 50) break;
            if (isset($msg['sender']) && isset($msg['body'])) {
                $results[] = $engine->validateAndProcess(trim($msg['sender']), trim($msg['body']));
                $count++;
            }
        }

        $processed = count($results);
        $accepted = count(array_filter($results, function($r) { return $r['valid']; }));

        jsonResponse(['success' => true, 'processed' => $processed, 'accepted' => $accepted, 'results' => $results]);
        break;

    case 'get_pending':
        if (!isset($_SESSION['user_id'])) {
            jsonResponse(['error' => 'Login required'], 401);
        }
        $engine = new SMSEngine($conn, $_SESSION['user_id']);
        jsonResponse(['success' => true, 'transactions' => $engine->getPendingTransactions()]);
        break;

    case 'verify':
        if (!isset($_SESSION['user_id'])) {
            jsonResponse(['error' => 'Login required'], 401);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['error' => 'POST required'], 405);
        }
        Security::verifyCsrf();

        $id = Security::validateInt($_POST['id'] ?? 0);
        if (!$id) {
            jsonResponse(['error' => 'Invalid transaction ID'], 400);
        }
        $verified = isset($_POST['verified']) && $_POST['verified'] === '1';
        $engine = new SMSEngine($conn, $_SESSION['user_id']);
        $engine->verifyTransaction($id, $verified);
        jsonResponse(['success' => true]);
        break;

    case 'get_stats':
        // Web pages use the session. The Android SMS app uses a Bearer token.
        $user_id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : authenticateUser();
        if (!$user_id) {
            jsonResponse(['error' => 'Login required'], 401);
        }
        $engine = new SMSEngine($conn, $user_id);
        jsonResponse(['success' => true, 'stats' => $engine->getStats()]);
        break;

    case 'get_all':
        if (!isset($_SESSION['user_id'])) {
            jsonResponse(['error' => 'Login required'], 401);
        }
        $uid = intval($_SESSION['user_id']);

        $allowed_statuses = ['pending', 'auto_verified', 'verified', 'rejected'];
        $status_filter = $_GET['status'] ?? '';
        if ($status_filter && !in_array($status_filter, $allowed_statuses)) {
            jsonResponse(['error' => 'Invalid status filter'], 400);
        }

        $params = [$uid];
        $types = "i";
        $where = "user_id = ?";
        if ($status_filter) {
            $where .= " AND status = ?";
            $params[] = $status_filter;
            $types .= "s";
        }

        $stmt = $conn->prepare("SELECT * FROM sms_transactions WHERE $where ORDER BY created_at DESC LIMIT 100");
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $results = [];
        while ($row = $result->fetch_assoc()) {
            $results[] = $row;
        }
        $stmt->close();

        jsonResponse(['success' => true, 'transactions' => $results]);
        break;

    default:
        jsonResponse(['error' => 'Unknown action'], 400);
        break;
}
?>