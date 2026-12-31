<?php
/**
 * E2E test for the receipt-scanning (OCR) feature.
 * Run: php tests/ocr_test.php
 * Prereq: Apache on 8080, MySQL up, test images generated (see tests/make_receipt.ps1).
 * Database settings come from ET_DB_HOST, ET_DB_USER, ET_DB_PASS, ET_DB_NAME.
 */

declare(strict_types=1);

const BASE = 'http://localhost:8080/ExpenseTracker';
const OTP_LOG = __DIR__ . '/../otp_test_capture.txt';
const FLAG = __DIR__ . '/../.otp_capture_enabled';
const IMG_OK = __DIR__ . '/receipt_test.png';
const IMG_BLANK = __DIR__ . '/blank_test.png';
const IMG_TEXT = __DIR__ . '/not_an_image.txt';

$pass = 0;
$fail = 0;
$failures = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; $failures[] = "$name" . ($detail !== '' ? " — $detail" : ''); echo "  FAIL  $name  [$detail]\n"; }
}

function makeJar(): string { return tempnam(sys_get_temp_dir(), 'ocrjar'); }

function req(string $url, ?array $post = null, ?string $jar = null, bool $follow = true, array $headers = []): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($post !== null) {
        $hasFile = (bool) array_filter($post, function ($v) { return $v instanceof CURLFile; });
        $opts[CURLOPT_POST] = true;
        if ($hasFile) {
            $opts[CURLOPT_POSTFIELDS] = $post;   // multipart with boundary
            if ($headers) $opts[CURLOPT_HTTPHEADER] = $headers;
        } else {
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }
    } elseif ($headers) {
        $opts[CURLOPT_HTTPHEADER] = $headers;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch); curl_close($ch);
        return ['status' => 0, 'headers' => '', 'body' => '', 'error' => $err];
    }
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $headers = substr($raw, 0, $hs);
    $location = preg_match('/^Location:\s*(.+?)\r?$/mi', $headers, $m) ? trim($m[1]) : '';
    return ['status' => (int) $code, 'headers' => $headers, 'body' => substr($raw, $hs), 'location' => $location, 'error' => ''];
}

function csrfOf(string $html): ?string
{
    return preg_match('/name="_csrf"\s+value="([a-f0-9]{64})"/', $html, $m) ? $m[1] : null;
}

foreach ([IMG_OK, IMG_BLANK, IMG_TEXT] as $f) {
    if (!file_exists($f)) { fwrite(STDERR, "Missing test image: $f (run tests/make_receipt.ps1 first)\n"); exit(2); }
}

$DB_HOST = getenv('ET_DB_HOST') ?: 'localhost';
$DB_USER = getenv('ET_DB_USER') ?: 'root';
$DB_PASS = getenv('ET_DB_PASS') ?: '';
$DB_NAME = getenv('ET_DB_NAME') ?: 'expense_tracker';
$conn = @new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
if ($conn->connect_error) { fwrite(STDERR, "DB: " . $conn->connect_error . "\n"); exit(2); }

$EMAIL = 'et_ocr_user@example.com';
$stmt = $conn->prepare("DELETE e FROM expenses e JOIN users u ON e.user_id=u.id WHERE u.email=?");
$stmt->bind_param('s', $EMAIL); $stmt->execute(); $stmt->close();
$stmt = $conn->prepare("DELETE FROM users WHERE email=?");
$stmt->bind_param('s', $EMAIL); $stmt->execute(); $stmt->close();
$stmt = $conn->prepare("DELETE FROM otp_verification WHERE email=?");
$stmt->bind_param('s', $EMAIL); $stmt->execute(); $stmt->close();
$stmt = $conn->prepare("DELETE FROM rate_limits WHERE identifier LIKE ?");
$ocrLike = '%et\\_ocr%';
$stmt->bind_param('s', $ocrLike); $stmt->execute(); $stmt->close();
@unlink(OTP_LOG);
file_put_contents(FLAG, '');
register_shutdown_function(function () { @unlink(FLAG); @unlink(OTP_LOG); });

echo "== Setup: register & login (OTP) ==\n";
$jar = makeJar();
$r = req(BASE . '/register.php', null, $jar);
$csrf = csrfOf($r['body']);
$r = req(BASE . '/register.php', ['name' => 'Ocr Tester', 'email' => $EMAIL, 'mobile_number' => '',
    'password' => 'Passw0rdOcr1', 'register' => '1', '_csrf' => $csrf], $jar);
check('register', strpos($r['body'], 'Registration Successful') !== false, substr(strip_tags($r['body']), 0, 120));

$r = req(BASE . '/login.php', null, $jar);
$csrf = csrfOf($r['body']);
$r = req(BASE . '/login.php', ['email' => $EMAIL, 'send_otp' => '1', '_csrf' => $csrf], $jar, false);
check('send_otp', $r['status'] === 302, "status={$r['status']}");
$otp = null;
foreach (array_filter(explode(PHP_EOL, (string) @file_get_contents(OTP_LOG))) as $line) {
    [$e, $c] = array_pad(explode('|', $line, 2), 2, '');
    if (trim($e) === $EMAIL) $otp = trim($c);
}
check('otp captured', $otp !== null && preg_match('/^\d{6}$/', $otp) === 1);
$r = req(BASE . '/verify_otp.php', null, $jar);
$csrf = csrfOf($r['body']);
$r = req(BASE . '/verify_otp.php', ['otp' => $otp, 'verify' => '1', '_csrf' => $csrf], $jar, false);
check('login', $r['status'] === 302 && str_contains($r['location'], 'dashboard.php'), "status={$r['status']}");

$r = req(BASE . '/add_expense.php', null, $jar);
$csrf = csrfOf($r['body']);
check('csrf token', $csrf !== null);
@unlink(FLAG);   // done with OTP seam

echo "\n== Endpoint guards ==\n";
$noAuth = makeJar();
$r = req(BASE . '/api/scan_receipt.php', ['x' => '1'], $noAuth, false);
check('unauthenticated -> 401', $r['status'] === 401, "status={$r['status']} body=" . substr($r['body'], 0, 80));

$r = req(BASE . '/api/scan_receipt.php', ['x' => '1'], $jar, false);   // no CSRF header
check('missing CSRF -> 403', $r['status'] === 403, "status={$r['status']}");

$r = req(BASE . '/api/scan_receipt.php', ['dummy' => '1'], $jar, false, ['X-CSRF-TOKEN: ' . $csrf]);
$j = json_decode($r['body'], true);
check('missing file -> 400', $r['status'] === 400 && strpos($j['error'] ?? '', 'No image received') !== false, "status={$r['status']} body=" . substr($r['body'], 0, 120));

$r = req(BASE . '/api/scan_receipt.php', ['receipt' => new CURLFile(IMG_TEXT, 'text/plain', 'notes.txt')], $jar, false, ['X-CSRF-TOKEN: ' . $csrf]);
$j = json_decode($r['body'], true);
check('non-image file -> 400', $r['status'] === 400 && strpos($j['error'] ?? '', 'Not a valid image') !== false, "status={$r['status']} body=" . substr($r['body'], 0, 140));

echo "\n== OCR: valid receipt ==\n";
$r = req(BASE . '/api/scan_receipt.php', ['receipt' => new CURLFile(IMG_OK, 'image/png', 'receipt.png')], $jar, false, ['X-CSRF-TOKEN: ' . $csrf]);
$j = json_decode($r['body'], true);
check('scan succeeds (200)', $r['status'] === 200 && ($j['success'] ?? false) === true, "status={$r['status']} body=" . substr($r['body'], 0, 300));
check('amount extracted = 225.00', (float) ($j['fields']['amount'] ?? 0) === 225.0, 'got ' . var_export($j['fields']['amount'] ?? null, true));
$expectedDate = trim((string) @file_get_contents(__DIR__ . '/receipt_test.date.txt'));
if ($expectedDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expectedDate)) $expectedDate = date('Y-m-d');
check('date extracted = receipt date', ($j['fields']['date'] ?? '') === $expectedDate, 'got ' . var_export($j['fields']['date'] ?? null, true) . " expected $expectedDate");
check('merchant extracted', stripos((string) ($j['fields']['merchant'] ?? ''), 'GREEN GROCERS') !== false, 'got ' . var_export($j['fields']['merchant'] ?? null, true));
check('category = Food', ($j['fields']['category'] ?? '') === 'Food', 'got ' . var_export($j['fields']['category'] ?? null, true));
check('raw_text returned', isset($j['raw_text']) && strlen($j['raw_text']) > 20, 'len=' . strlen($j['raw_text'] ?? ''));
check('no warnings when all fields found', is_array($j['warnings']) && count($j['warnings']) === 0, json_encode($j['warnings'] ?? null));

echo "\n== OCR: unreadable image ==\n";
$r = req(BASE . '/api/scan_receipt.php', ['receipt' => new CURLFile(IMG_BLANK, 'image/png', 'blank.png')], $jar, false, ['X-CSRF-TOKEN: ' . $csrf]);
$j = json_decode($r['body'], true);
check('blank image rejected gracefully', $r['status'] === 422 && ($j['success'] ?? true) === false, "status={$r['status']} body=" . substr($r['body'], 0, 200));
check('error message is human-readable', isset($j['error']) && strlen($j['error']) > 15, 'got ' . var_export($j['error'] ?? null, true));

// cleanup
$stmt = $conn->prepare("DELETE FROM users WHERE email=?");
$stmt->bind_param('s', $EMAIL); $stmt->execute(); $stmt->close();
$stmt = $conn->prepare("DELETE FROM otp_verification WHERE email=?");
$stmt->bind_param('s', $EMAIL); $stmt->execute(); $stmt->close();
$stmt = $conn->prepare("DELETE FROM rate_limits WHERE identifier LIKE ?");
$ocrLike = '%et\\_ocr%';
$stmt->bind_param('s', $ocrLike); $stmt->execute(); $stmt->close();
$conn->close();

echo "\n" . str_repeat('=', 55) . "\n";
echo "RESULT: $pass passed, $fail failed, " . ($pass + $fail) . " total\n";
if ($fail > 0) { foreach ($failures as $f) echo "  - $f\n"; }
exit($fail > 0 ? 1 : 0);
