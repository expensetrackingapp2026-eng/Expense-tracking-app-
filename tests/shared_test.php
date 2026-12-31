<?php
/**
 * End-to-end test: Shared Budgets & Bill Splitting.
 * Run: php tests/shared_test.php
 * Requires: Apache :8080, MySQL running, OTP capture seam (auto-enabled).
 * Database settings come from ET_DB_HOST, ET_DB_USER, ET_DB_PASS, ET_DB_NAME.
 *
 * Covers: workspace lifecycle, invitations, membership guards,
 * split types (equal/exact/percent validation), balances, transfers,
 * settlements, permissions, leave/ownership promotion, and SSE sync.
 */

declare(strict_types=1);

const BASE = 'http://localhost:8080/ExpenseTracker';
const OTP_LOG = __DIR__ . '/../otp_test_capture.txt';
define('FLAG', dirname(__DIR__) . '/.otp_capture_enabled');

$pass = 0;
$fail = 0;
$failures = [];
$section = '';

function section(string $name): void
{
    global $section;
    $section = $name;
    echo PHP_EOL . "== $name ==" . PHP_EOL;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail, $failures, $section;
    if ($ok) {
        $pass++;
        echo "  PASS  $name" . PHP_EOL;
    } else {
        $fail++;
        $failures[] = "[$section] $name" . ($detail !== '' ? " — $detail" : '');
        echo "  FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . PHP_EOL;
    }
}

function makeJar(): string
{
    return tempnam(sys_get_temp_dir(), 'wsjar');
}

function req(string $url, ?array $post = null, ?string $jar = null, bool $follow = true): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($post !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => 0, 'headers' => '', 'body' => '', 'location' => '', 'error' => $err];
    }
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $headers = substr($raw, 0, $hs);
    $location = preg_match('/^Location:\s*(.+?)\r?$/mi', $headers, $m) ? trim($m[1]) : '';
    return ['status' => (int) $code, 'headers' => $headers, 'body' => substr($raw, $hs), 'location' => $location, 'error' => ''];
}

/** API request with X-CSRF-TOKEN header; returns [status, json]. */
function api(string $path, ?array $post, ?string $csrf, ?string $jar): array
{
    $ch = curl_init(BASE . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($post !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        $h = ['Content-Type: application/x-www-form-urlencoded'];
        if ($csrf !== null) $h[] = 'X-CSRF-TOKEN: ' . $csrf;
        $opts[CURLOPT_HTTPHEADER] = $h;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return [0, ['success' => false, 'error' => $err]];
    }
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = json_decode(substr($raw, $hs), true);
    if (!is_array($json)) $json = ['success' => false, 'error' => 'non-JSON: ' . substr((string) $raw, 0, 80)];
    return [(int) $code, $json];
}

function csrfFrom(string $html): ?string
{
    if (preg_match('/name="_csrf"\s+value="([a-f0-9]{64})"/', $html, $m)) return $m[1];
    if (preg_match('/name="csrf-token"\s+content="([a-f0-9]{64})"/', $html, $m)) return $m[1];
    return null;
}

function lastOtpFor(string $email): ?string
{
    if (!file_exists(OTP_LOG)) return null;
    $otp = null;
    foreach (array_filter(explode(PHP_EOL, file_get_contents(OTP_LOG))) as $line) {
        [$mail, $code] = array_pad(explode('|', $line, 2), 2, '');
        if (trim($mail) === $email) $otp = trim($code);
    }
    return $otp;
}

/** register + OTP-login; returns [jar, csrf] or fails hard. */
function loginFlow(string $email, string $name): array
{
    $jar = makeJar();
    $r = req(BASE . '/register.php', null, $jar);
    $csrf = csrfFrom($r['body']);
    $r = req(BASE . '/register.php', [
        'name' => $name, 'email' => $email, 'mobile_number' => '',
        'password' => 'Passw0rdWs1', 'register' => '1', '_csrf' => $csrf,
    ], $jar);
    if (strpos($r['body'], 'Registration Successful') === false) {
        fwrite(STDERR, "register failed for $email: " . substr(strip_tags($r['body']), 0, 150) . "\n");
        exit(2);
    }
    $r = req(BASE . '/login.php', null, $jar);
    $csrf = csrfFrom($r['body']);
    $r = req(BASE . '/login.php', ['email' => $email, 'send_otp' => '1', '_csrf' => $csrf], $jar, false);
    if ($r['status'] !== 302) { fwrite(STDERR, "send_otp failed for $email\n"); exit(2); }
    $otp = lastOtpFor($email);
    if ($otp === null) { fwrite(STDERR, "OTP not captured for $email\n"); exit(2); }
    $r = req(BASE . '/verify_otp.php', null, $jar);
    $csrf = csrfFrom($r['body']);
    $r = req(BASE . '/verify_otp.php', ['otp' => $otp, 'verify' => '1', '_csrf' => $csrf], $jar, false);
    if (!($r['status'] === 302 && str_contains($r['location'], 'dashboard.php'))) {
        fwrite(STDERR, "verify failed for $email\n");
        exit(2);
    }
    // grab a CSRF token for API calls from the shared-budgets page
    $r = req(BASE . '/shared_budgets.php', null, $jar);
    if ($r['status'] !== 200) { fwrite(STDERR, "shared_budgets.php failed for $email: {$r['status']}\n"); exit(2); }
    $csrf = csrfFrom($r['body']);
    if ($csrf === null) { fwrite(STDERR, "no csrf for $email\n"); exit(2); }
    return [$jar, $csrf];
}

// ── SSE raw socket helpers ─────────────────────────────────────────
function jarCookieHeader(string $jar): string
{
    $pairs = [];
    foreach (file($jar) as $line) {
        $line = trim($line);
        if (strpos($line, '#HttpOnly_') === 0) {
            $line = substr($line, strlen('#HttpOnly_'));
        } elseif ($line !== '' && $line[0] === '#') {
            continue;
        }
        if ($line === '') continue;
        $p = explode("\t", $line);
        if (count($p) >= 7 && ($p[0] === 'localhost' || $p[0] === '.localhost')) {
            $pairs[] = $p[5] . '=' . $p[6];
        }
    }
    return implode('; ', $pairs);
}

function sseOpen(string $jar, int $wsId)
{
    $fp = @fsockopen('localhost', 8080, $errno, $errstr, 5);
    if (!$fp) return null;
    // HTTP/1.0 => no chunked transfer encoding; frames arrive raw
    $req = "GET /ExpenseTracker/api/workspace_stream.php?id={$wsId} HTTP/1.0\r\n" .
           "Host: localhost:8080\r\n" .
           "Cookie: " . jarCookieHeader($jar) . "\r\n" .
           "Accept: text/event-stream\r\n" .
           "Connection: close\r\n\r\n";
    fwrite($fp, $req);
    stream_set_timeout($fp, 5);
    return $fp;
}

/** Read from the stream until a frame boundary (\n\n) appears or timeout. Returns [buffer, found]. */
function sseReadUntil($fp, string $needle, float $timeout): array
{
    $buf = '';
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $chunk = @fread($fp, 8192);
        if ($chunk === false || $chunk === '') {
            if (feof($fp)) break;
            usleep(50000);
            continue;
        }
        $buf .= $chunk;
        if (strpos($buf, $needle) !== false) return [$buf, true];
    }
    return [$buf, false];
}

// ════════════════════════════════════════════════════════════════
// Setup
// ════════════════════════════════════════════════════════════════
$DB_HOST = getenv('ET_DB_HOST') ?: 'localhost';
$DB_USER = getenv('ET_DB_USER') ?: 'root';
$DB_PASS = getenv('ET_DB_PASS') ?: '';
$DB_NAME = getenv('ET_DB_NAME') ?: 'expense_tracker';
$conn = @new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
if ($conn->connect_error) { fwrite(STDERR, "DB: " . $conn->connect_error . "\n"); exit(2); }
$conn->set_charset('utf8mb4');

// purge leftovers from prior runs
$conn->query("DELETE e FROM expenses e JOIN users u ON e.user_id = u.id WHERE u.email LIKE 'ws\\_e2e\\_%'");
$conn->query("DELETE s FROM settlements s JOIN users u ON s.created_by = u.id WHERE u.email LIKE 'ws\\_e2e\\_%'");
$conn->query("DELETE FROM workspaces WHERE created_by IN (SELECT id FROM users WHERE email LIKE 'ws\\_e2e\\_%')");
$conn->query("DELETE FROM users WHERE email LIKE 'ws\\_e2e\\_%'");
$conn->query("DELETE FROM otp_verification WHERE email LIKE 'ws\\_e2e\\_%'");
$conn->query("DELETE FROM rate_limits WHERE identifier LIKE '%ws\\_e2e\\_%' OR identifier LIKE 'localhost:workspace%'");

@unlink(OTP_LOG);
file_put_contents(FLAG, '');
register_shutdown_function(function () { @unlink(FLAG); @unlink(OTP_LOG); });

$SUF = substr((string) microtime(true), -6) . rand(100, 999);
$ALICE = "ws_e2e_alice_$SUF@example.com";
$BOB   = "ws_e2e_bob_$SUF@example.com";

echo "== Setup: register & login ==" . PHP_EOL;
[$jarA, $csrfA] = loginFlow($ALICE, 'WS Alice');
check('alice login', $csrfA !== null);
[$jarB, $csrfB] = loginFlow($BOB, 'WS Bob');
check('bob login', $csrfB !== null);
@unlink(FLAG);   // OTP seam done

// ════════════════════════════════════════════════════════════════
section('1. Guards');
// ════════════════════════════════════════════════════════════════
[$s, $j] = api('/api/workspace_state.php?id=1', null, null, makeJar());
check('state unauthenticated -> 401', $s === 401, "status=$s");

[$s, $j] = api('/api/workspace_state.php', ['id' => 1], $csrfA, $jarA);
check('state via POST -> 405', $s === 405, "status=$s");

// CSRF checks must run as a LOGGED-IN user (auth fires before CSRF)
[$s, $j] = api('/api/workspace_create.php', ['name' => 'X'], null, $jarA);
check('create without CSRF header -> 403', $s === 403, "status=$s " . json_encode($j));

[$s, $j] = api('/api/workspace_create.php', ['name' => 'X'], 'x', $jarA);
check('create with forged CSRF -> 403', $s === 403, "status=$s");

// ════════════════════════════════════════════════════════════════
section('2. Workspace creation');
// ════════════════════════════════════════════════════════════════
[$s, $j] = api('/api/workspace_create.php', ['name' => 'A'], $csrfA, $jarA);
check('1-char name rejected', $s === 400, "status=$s " . json_encode($j));

[$s, $j] = api('/api/workspace_create.php', ['name' => 'Flat 203 Bros'], $csrfA, $jarA);
check('create workspace', $s === 200 && !empty($j['success']) && !empty($j['workspace']['id']), json_encode($j));
$WS = (int) ($j['workspace']['id'] ?? 0);
check('creator is owner', (int) dbValX($conn, "SELECT COUNT(*) FROM workspace_members WHERE workspace_id=$WS AND user_id=(SELECT id FROM users WHERE email='$ALICE') AND role='owner' AND status='active'") === 1);

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarA);
check('owner sees state', $s === 200 && $j['success'] === true, json_encode($j));
check('state role=owner', ($j['workspace']['role'] ?? '') === 'owner');
check('state has 1 member', count($j['members'] ?? []) === 1);
check('new ws: no transfers', empty($j['transfers']));

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarB);
check('non-member blocked -> 404', $s === 404, "status=$s " . json_encode($j));

// ════════════════════════════════════════════════════════════════
section('3. Invitations');
// ════════════════════════════════════════════════════════════════
[$s, $j] = api('/api/workspace_invite.php', ['workspace_id' => $WS, 'email' => $ALICE], $csrfA, $jarA);
check('invite self rejected', $s === 400, json_encode($j));

[$s, $j] = api('/api/workspace_invite.php', ['workspace_id' => $WS, 'email' => 'nobody_' . $ALICE], $csrfA, $jarA);
check('invite unknown email -> 404', $s === 404, json_encode($j));

[$s, $j] = api('/api/workspace_invite.php', ['workspace_id' => $WS, 'email' => 'bad-email'], $csrfA, $jarA);
check('invite invalid email -> 400', $s === 400, json_encode($j));

[$s, $j] = api('/api/workspace_invite.php', ['workspace_id' => $WS, 'email' => $BOB], $csrfA, $jarA);
check('invite bob', $s === 200 && !empty($j['invite']['token']), json_encode($j));
$TOKEN = $j['invite']['token'] ?? '';
$INVITE_ID = (int) ($j['invite']['id'] ?? 0);

[$s, $j] = api('/api/workspace_invite.php', ['workspace_id' => $WS, 'email' => $BOB], $csrfA, $jarA);
check('duplicate invite -> 409', $s === 409, json_encode($j));

[$s, $j] = api('/api/invites.php', null, null, $jarB);
check('bob sees 1 pending invite', $s === 200 && count($j['invites'] ?? []) === 1, json_encode($j));
check('invite carries workspace name', (($j['invites'][0]['workspace_name'] ?? '') === 'Flat 203 Bros'));

[$s, $j] = api('/api/invites.php', null, null, $jarA);
check('alice sees no invites (sent, not received)', $s === 200 && empty($j['invites']));

// wrong-user accept attempt: alice tries to use bob's invite
[$s, $j] = api('/api/invite_respond.php', ['invite_id' => $INVITE_ID, 'action' => 'accept'], $csrfA, $jarA);
check('wrong email cannot accept -> 403', $s === 403, "status=$s " . json_encode($j));

[$s, $j] = api('/api/invite_respond.php', ['invite_id' => $INVITE_ID, 'action' => 'accept'], $csrfB, $jarB);
check('bob accepts invite', $s === 200 && ($j['action'] ?? '') === 'accepted', json_encode($j));

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarB);
check('bob now member', $s === 200 && count($j['members'] ?? []) === 2, json_encode($j));
$bobRole = null;
foreach ($j['members'] ?? [] as $m) if ($m['user_id'] === (int) dbValX($conn, "SELECT id FROM users WHERE email='$BOB'")) $bobRole = $m['role'];
check('bob role=member', $bobRole === 'member', "got " . var_export($bobRole, true));

// ════════════════════════════════════════════════════════════════
section('4. Real-time sync (SSE)');
// ════════════════════════════════════════════════════════════════
$fp = sseOpen($jarA, $WS);
check('sse stream opens', $fp !== null);
$v1 = null;
$v2 = null;
if ($fp) {
    // consume HTTP headers + the first SSE frame (ends with "\n\n";
    // HTTP headers use \r\n so they never match "\n\n")
    [$buf, $ok] = sseReadUntil($fp, "\n\n", 15);
    if (preg_match('/event: version\s*\r?\ndata: (\d+)/', $buf, $m)) $v1 = (int) $m[1];
    check('sse initial version event', $ok && $v1 !== null, substr($buf, 0, 200));

    // Bob adds an expense while Alice's stream is open
    [$s, $j] = api('/api/shared_expense_add.php', [
        'workspace_id' => $WS, 'title' => 'Groceries', 'amount' => '600.00',
        'category' => 'Food', 'expense_date' => date('Y-m-d'),
        'split_type' => 'equal',
    ], $csrfB, $jarB);
    check('bob adds shared expense (during stream)', $s === 200, json_encode($j));
    $EXP1 = (int) ($j['expense_id'] ?? 0);

    // Alice's stream must push a NEW version event (within ~2 s)
    $deadline = microtime(true) + 25;
    while (microtime(true) < $deadline && $v2 === null) {
        [$b, $fok] = sseReadUntil($fp, "\n\n", 10);
        if (!$fok) break;
        if (preg_match('/event: version\s*\r?\ndata: (\d+)/', $b, $m2) && (int) $m2[1] > (int) $v1) {
            $v2 = (int) $m2[1];
        }
    }
    check('sse push after remote add', $v2 !== null && $v2 > $v1, 'v1=' . var_export($v1, true) . ' v2=' . var_export($v2, true));
    fclose($fp);
} else {
    check('sse initial version event', false, 'stream not open');
    check('sse push after remote add', false, 'stream not open');
}

// ════════════════════════════════════════════════════════════════
section('5. Equal split + balances + transfers');
// ════════════════════════════════════════════════════════════════
[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarA);
check('expense visible to alice', $s === 200 && count($j['expenses'] ?? []) === 1, json_encode($j));
$e1 = $j['expenses'][0] ?? [];
check('expense amount 600', (float) ($e1['amount'] ?? 0) === 600.0);
check('expense payer = bob', ($e1['payer_id'] ?? 0) === (int) dbValX($conn, "SELECT id FROM users WHERE email='$BOB'"));
check('2 split lines', count($e1['splits'] ?? []) === 2);
$splitSum = 0;
foreach ($e1['splits'] ?? [] as $sp) $splitSum += (int) $sp['amount_paisa'];
check('splits sum == 600.00 exactly', $splitSum === 60000, "sum=$splitSum");
$paisaVals = array_map(fn($x) => (int) $x['amount_paisa'], $e1['splits'] ?? []);
sort($paisaVals);
check('equal shares 300/300', $paisaVals === [30000, 30000], json_encode($paisaVals));

$aliceId = (int) dbValX($conn, "SELECT id FROM users WHERE email='$ALICE'");
$bobId = (int) dbValX($conn, "SELECT id FROM users WHERE email='$BOB'");
$netA = null; $netB = null;
foreach ($j['members'] ?? [] as $m) {
    if ($m['user_id'] === $aliceId) $netA = (int) $m['net_paisa'];
    if ($m['user_id'] === $bobId) $netB = (int) $m['net_paisa'];
}
check('alice net -300.00', $netA === -30000, "got " . var_export($netA, true));
check('bob net +300.00', $netB === 30000, "got " . var_export($netB, true));
check('nets sum zero', $netA + $netB === 0);
check('1 transfer', count($j['transfers'] ?? []) === 1, json_encode($j['transfers']));
$t1 = $j['transfers'][0] ?? [];
check('transfer alice -> bob 300', ($t1['from'] ?? 0) === $aliceId && ($t1['to'] ?? 0) === $bobId && (int) ($t1['paisa'] ?? 0) === 30000, json_encode($t1));
check('transfer flagged mine for alice', ($t1['mine'] ?? false) === true);

// balances endpoint agrees
[$s, $jB] = api('/api/workspace_balances.php?id=' . $WS, null, null, $jarB);
check('balances endpoint ok', $s === 200 && !empty($jB['success']), json_encode($jB));
check('balances: bob sees his +300', (int) ($jB['my_paisa'] ?? 999) === 30000, json_encode($jB['my_paisa'] ?? null));
check('balances transfers match state', count($jB['transfers'] ?? []) === 1 && (int) ($jB['transfers'][0]['paisa'] ?? 0) === 30000);

// ════════════════════════════════════════════════════════════════
section('6. Split validation (exact / percent)');
// ════════════════════════════════════════════════════════════════
$base = [
    'workspace_id' => $WS, 'category' => 'Food', 'expense_date' => date('Y-m-d'),
];

[$s, $j] = api('/api/shared_expense_add.php', $base + [
    'title' => 'Exact bad', 'amount' => '600.00', 'split_type' => 'exact',
    'splits' => json_encode([['user_id' => $aliceId, 'value' => 300], ['user_id' => $bobId, 'value' => 200]]),
], $csrfA, $jarA);
check('exact sum mismatch -> 422', $s === 422, "status=$s " . json_encode($j));
check('mismatch message explains difference', strpos($j['error'] ?? '', '100.00 short') !== false, $j['error'] ?? '');

[$s, $j] = api('/api/shared_expense_add.php', $base + [
    'title' => 'Pct bad', 'amount' => '100.00', 'split_type' => 'percent',
    'splits' => json_encode([['user_id' => $aliceId, 'value' => 60], ['user_id' => $bobId, 'value' => 30]]),
], $csrfA, $jarA);
check('percent != 100 -> 422', $s === 422 && strpos($j['error'] ?? '', '100%') !== false, json_encode($j));

[$s, $j] = api('/api/shared_expense_add.php', $base + [
    'title' => 'Bad payer', 'amount' => '50.00', 'split_type' => 'equal',
    'payer_id' => 9999999,
], $csrfA, $jarA);
check('non-member payer -> 400', $s === 400, json_encode($j));

// exact OK
[$s, $j] = api('/api/shared_expense_add.php', $base + [
    'title' => 'Taxi', 'amount' => '100.00', 'split_type' => 'exact', 'payer_id' => $aliceId,
    'splits' => json_encode([['user_id' => $aliceId, 'value' => 70], ['user_id' => $bobId, 'value' => 30]]),
], $csrfA, $jarA);
check('exact split accepted', $s === 200, json_encode($j));
$EXP2 = (int) ($j['expense_id'] ?? 0);

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarA);
$e2 = null;
foreach ($j['expenses'] ?? [] as $e) if ($e['id'] === $EXP2) $e2 = $e;
$e2Paisa = $e2 !== null ? array_map(fn($x) => (int) $x['amount_paisa'], $e2['splits']) : [];
sort($e2Paisa);
check('exact expense has 70/30 shares', $e2 !== null && count($e2['splits']) === 2 && $e2Paisa === [3000, 7000], json_encode($e2Paisa));

// nets after E1 (bob paid 600) + E2 (alice paid 100, owes 70): alice -300 +100 -70 = -270
$netA = $netB = null;
foreach ($j['members'] as $m) {
    if ($m['user_id'] === $aliceId) $netA = (int) $m['net_paisa'];
    if ($m['user_id'] === $bobId) $netB = (int) $m['net_paisa'];
}
check('alice net -270.00 after exact exp', $netA === -27000, "got $netA");
check('bob net +270.00', $netB === 27000, "got $netB");
check('transfer now 270', count($j['transfers']) === 1 && (int) $j['transfers'][0]['paisa'] === 27000, json_encode($j['transfers']));

// ════════════════════════════════════════════════════════════════
section('7. Settlement');
// ════════════════════════════════════════════════════════════════
[$s, $j] = api('/api/settlement_add.php', ['workspace_id' => $WS, 'to_user_id' => $aliceId, 'amount' => '10'], $csrfA, $jarA);
check('settle to self rejected', $s === 400, json_encode($j));

[$s, $j] = api('/api/settlement_add.php', ['workspace_id' => $WS, 'to_user_id' => 424242, 'amount' => '10'], $csrfA, $jarA);
check('settle to non-member rejected', $s === 400, json_encode($j));

[$s, $j] = api('/api/settlement_add.php', [
    'workspace_id' => $WS, 'to_user_id' => $bobId, 'amount' => '270.00', 'note' => 'settled up',
], $csrfA, $jarA);
check('alice records settlement 270', $s === 200 && !empty($j['settlement_id']), json_encode($j));

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarA);
check('all settled -> no transfers', $s === 200 && empty($j['transfers']), json_encode($j['transfers'] ?? []));
foreach ($j['members'] as $m) {
    if ($m['user_id'] === $aliceId) check('alice net 0 after settle', (int) $m['net_paisa'] === 0, json_encode($m));
    if ($m['user_id'] === $bobId) check('bob net 0 after settle', (int) $m['net_paisa'] === 0, json_encode($m));
}
check('settlement listed', count($j['settlements'] ?? []) === 1 && (float) $j['settlements'][0]['amount'] === 270.0, json_encode($j['settlements']));

// ════════════════════════════════════════════════════════════════
section('8. Permissions & delete');
// ════════════════════════════════════════════════════════════════
[$s, $j] = api('/api/shared_expense_delete.php', ['expense_id' => $EXP2], $csrfB, $jarB);
check('member cannot delete others expense -> 403', $s === 403, "status=$s " . json_encode($j));

[$s, $j] = api('/api/shared_expense_delete.php', ['expense_id' => $EXP2], $csrfA, $jarA);
check('payer deletes own expense', $s === 200, json_encode($j));

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarA);
check('1 expense remains', count($j['expenses'] ?? []) === 1);
// after deleting E2 (alice's 100 exp with 270 settled): alice -300+270 = -30, bob +30
$netA = $netB = null;
foreach ($j['members'] as $m) {
    if ($m['user_id'] === $aliceId) $netA = (int) $m['net_paisa'];
    if ($m['user_id'] === $bobId) $netB = (int) $m['net_paisa'];
}
check('alice net -30 after delete', $netA === -3000, "got $netA");
check('bob net +30 after delete', $netB === 3000, "got $netB");
check('transfer 30 remains', count($j['transfers']) === 1 && (int) $j['transfers'][0]['paisa'] === 3000, json_encode($j['transfers']));

// non-owner member CAN invite (reaches the "unknown email" check => permission passed)
[$s, $j] = api('/api/workspace_invite.php', ['workspace_id' => $WS, 'email' => 'ghost_' . $BOB], $csrfB, $jarB);
check('member allowed to invite (404 = past authz)', $s === 404, "status=$s " . json_encode($j));

// ════════════════════════════════════════════════════════════════
section('9. Leave & re-invite');
// ════════════════════════════════════════════════════════════════
[$s, $j] = api('/api/workspace_leave.php', ['workspace_id' => $WS], $csrfB, $jarB);
check('bob leaves', $s === 200, json_encode($j));

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarB);
check('left member blocked -> 404', $s === 404, "status=$s");

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarA);
check('alice still sees workspace', $s === 200);
$bobStatus = null;
foreach ($j['members'] as $m) if ($m['user_id'] === $bobId) $bobStatus = $m['status'];
check('bob marked left', $bobStatus === 'left', "got $bobStatus");
check('active count excludes leaver', count(array_filter($j['members'], fn($m) => $m['status'] === 'active')) === 1);

// re-invite a former member, accept via TOKEN link
[$s, $j] = api('/api/workspace_invite.php', ['workspace_id' => $WS, 'email' => $BOB], $csrfA, $jarA);
check('re-invite former member', $s === 200 && !empty($j['invite']['token']), json_encode($j));
$TOKEN2 = $j['invite']['token'] ?? '';
[$s, $j] = api('/api/invite_respond.php', ['token' => $TOKEN2, 'action' => 'accept'], $csrfB, $jarB);
check('accept via token link', $s === 200 && ($j['action'] ?? '') === 'accepted', json_encode($j));

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarB);
check('bob rejoined', $s === 200 && count(array_filter($j['members'], fn($m) => $m['status'] === 'active')) === 2);

// ════════════════════════════════════════════════════════════════
section('10. Owner leaves -> promotion');
// ════════════════════════════════════════════════════════════════
[$s, $j] = api('/api/workspace_leave.php', ['workspace_id' => $WS], $csrfA, $jarA);
check('owner alice leaves', $s === 200, json_encode($j));

[$s, $j] = api('/api/workspace_state.php?id=' . $WS, null, null, $jarB);
check('bob sees workspace after alice left', $s === 200);
$bobRole = null;
foreach ($j['members'] ?? [] as $m) if ($m['user_id'] === $bobId) $bobRole = $m['role'];
check('bob promoted to owner', $bobRole === 'owner', "got $bobRole");

[$s, $j] = api('/api/workspace_list.php', null, null, $jarB);
check('bob workspace list has the ws', $s === 200 && count($j['workspaces'] ?? []) >= 1, json_encode($j));

// ── summary ────────────────────────────────────────────────────────
echo PHP_EOL . str_repeat('=', 50) . PHP_EOL;
echo "RESULT: $pass passed, $fail failed, " . ($pass + $fail) . " total" . PHP_EOL;
if ($fail > 0) {
    echo "Failures:" . PHP_EOL;
    foreach ($failures as $f) echo "  - $f" . PHP_EOL;
}
exit($fail > 0 ? 1 : 0);

// small DB helper (dbVal equivalent used above)
function dbValX(mysqli $c, string $sql)
{
    $r = $c->query($sql);
    if (!$r) return null;
    $row = $r->fetch_row();
    return $row ? $row[0] : null;
}
