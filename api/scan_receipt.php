<?php
/**
 * POST api/scan_receipt.php
 * Multipart field: receipt (image file)
 * Headers: X-CSRF-TOKEN: <csrf token>
 * Response: JSON { success, raw_text, fields, warnings } | { success:false, error }
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/ocr_config.php';

header('Content-Type: application/json; charset=utf-8');

function jout(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data);
    exit();
}

// ── Guards ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jout(['success' => false, 'error' => 'POST required.'], 405);
}
if (empty($_SESSION['user_id'])) {
    jout(['success' => false, 'error' => 'Login required.'], 401);
}
Security::verifyCsrf();

$rate = Security::checkRateLimit('scan_receipt', 30, 60);
if (!$rate['allowed']) {
    jout(['success' => false, 'error' => $rate['message']], 429);
}

// ── File validation ────────────────────────────────────────────────
if (empty($_FILES['receipt'])) {
    jout(['success' => false, 'error' => 'No image received. Choose a receipt photo first.'], 400);
}
$file = $_FILES['receipt'];

if ($file['error'] !== UPLOAD_ERR_OK) {
    $map = [
        UPLOAD_ERR_INI_SIZE   => 'Image exceeds the server upload limit.',
        UPLOAD_ERR_FORM_SIZE  => 'Image exceeds the form upload limit.',
        UPLOAD_ERR_PARTIAL    => 'Image upload was interrupted. Please try again.',
        UPLOAD_ERR_NO_FILE    => 'No image selected. Choose a receipt photo first.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server configuration error (missing temp dir).',
        UPLOAD_ERR_CANT_WRITE => 'Server could not write the uploaded image.',
    ];
    jout(['success' => false, 'error' => $map[$file['error']] ?? 'Upload failed. Please try again.'], 400);
}
if ($file['size'] > OCR_MAX_FILE_BYTES) {
    jout(['success' => false, 'error' => 'Image too large (max 1 MB). Take a smaller photo or lower the quality.'], 413);
}

$meta = @getimagesize($file['tmp_name']);
if ($meta === false || empty($meta['mime'])) {
    jout(['success' => false, 'error' => 'Not a valid image file. Use a JPG or PNG photo.'], 400);
}
$mime = $meta['mime'];
if (!in_array($mime, OCR_ALLOWED_MIME, true)) {
    jout(['success' => false, 'error' => 'Unsupported image type "' . $mime . '". Use JPG, PNG, GIF, BMP or TIFF.'], 400);
}

// ── Call OCR.space ─────────────────────────────────────────────────
$ch = curl_init(OCRSPACE_ENDPOINT);
curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER     => ['apikey: ' . OCRSPACE_API_KEY],
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => [
        'file'              => new CURLFile($file['tmp_name'], $mime, 'receipt.png'),
        'language'          => 'eng',
        'OCREngine'         => OCR_ENGINE,
        'isTable'           => 'true',   // line-by-line output, recommended for receipts
        'scale'             => 'true',   // internal upscaling, helps phone photos
        'detectOrientation' => 'true',
        'isOverlayRequired' => 'false',
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => OCR_TIMEOUT_SECONDS,
    CURLOPT_CONNECTTIMEOUT => 10,
]);
$raw = curl_exec($ch);
$curlErr = curl_error($ch);
$http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($raw === false) {
    error_log('[OCR ERROR] cURL: ' . $curlErr);
    jout(['success' => false, 'error' => 'Could not reach the OCR service. Check your internet connection and try again.'], 502);
}
if ($http === 429) {
    jout(['success' => false, 'error' => 'OCR rate limit reached (500 requests/day on the free key). Try again later or add your own API key in config/ocr_config.php.'], 429);
}
if ($http < 200 || $http >= 300) {
    error_log("[OCR ERROR] HTTP $http: " . substr((string) $raw, 0, 300));
    jout(['success' => false, 'error' => "OCR service returned HTTP $http. Please try again."], 502);
}

$data = json_decode((string) $raw, true);
if (!is_array($data)) {
    error_log('[OCR ERROR] Non-JSON response: ' . substr((string) $raw, 0, 300));
    jout(['success' => false, 'error' => 'Invalid response from the OCR service. Please try again.'], 502);
}

// ── Handle OCR-level errors ────────────────────────────────────────
function ocrErrorMessage($msg): string
{
    if (is_array($msg)) {
        $msg = implode(' | ', array_map('strval', $msg));
    }
    return trim((string) $msg);
}

if (!empty($data['IsErroredOnProcessing'])) {
    $errMsg = ocrErrorMessage($data['ErrorMessage'] ?? '');
    $details = ocrErrorMessage($data['ErrorDetails'] ?? '');
    error_log('[OCR ERROR] ' . $errMsg . ($details !== '' ? ' / ' . $details : '') . ' | raw: ' . substr((string) $raw, 0, 500));

    // One retry: OCR.space free tier occasionally returns transient errors
    $retryCh = curl_init(OCRSPACE_ENDPOINT);
    curl_setopt_array($retryCh, [
        CURLOPT_HTTPHEADER     => ['apikey: ' . OCRSPACE_API_KEY],
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => [
            'file'              => new CURLFile($file['tmp_name'], $mime, 'receipt.png'),
            'language'          => 'eng',
            'OCREngine'         => OCR_ENGINE,
            'isTable'           => 'true',
            'scale'             => 'true',
            'detectOrientation' => 'true',
            'isOverlayRequired' => 'false',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => OCR_TIMEOUT_SECONDS,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $retryRaw = curl_exec($retryCh);
    curl_close($retryCh);
    $retryData = json_decode((string) $retryRaw, true);
    if (is_array($retryData) && empty($retryData['IsErroredOnProcessing']) && (int) ($retryData['OCRExitCode'] ?? 4) <= 2) {
        $data = $retryData;
        error_log('[OCR RETRY] succeeded');
    } else {
        $retryMsg = is_array($retryData) ? ocrErrorMessage($retryData['ErrorMessage'] ?? '') : '';
        jout(['success' => false, 'error' => 'OCR failed: ' . ($retryMsg !== '' ? $retryMsg : ($errMsg !== '' ? $errMsg : 'unknown error'))], 422);
    }
}
$exitCode = (int) ($data['OCRExitCode'] ?? 4);
if ($exitCode >= 3) {
    error_log("[OCR ERROR] OCRExitCode $exitCode: " . substr((string) $raw, 0, 500));
    jout(['success' => false, 'error' => 'The OCR engine could not read this image. Try a sharper, well-lit photo that fills the frame.'], 422);
}

$pages = $data['ParsedResults'] ?? [];
if (!is_array($pages) || count($pages) === 0) {
    jout(['success' => false, 'error' => 'No results returned from the OCR service. Please try again.'], 422);
}

$pageErrors = [
    0   => 'The uploaded image was not found by the OCR service.',
    -10 => 'The OCR engine could not parse this image. Try a clearer photo.',
    -20 => 'OCR timed out. The image may be too complex — try a simpler photo.',
    -30 => 'Validation error — the OCR service rejected the image format.',
    -99 => 'Unknown OCR error. Please try again.',
];

$texts = [];
$firstError = null;
foreach ($pages as $page) {
    $code = (int) ($page['FileParseExitCode'] ?? -99);
    if ($code === 1 && !empty($page['ParsedText'])) {
        $texts[] = trim($page['ParsedText']);
    } elseif ($firstError === null) {
        $em = ocrErrorMessage($page['ErrorMessage'] ?? '');
        $firstError = ($em !== '') ? $em : ($pageErrors[$code] ?? null);
    }
}
$text = trim(implode("\n", array_filter($texts)));

if ($text === '') {
    jout(['success' => false, 'error' => $firstError ?? 'No readable text found. Make sure the receipt is in focus and fills the photo.'], 422);
}
if (mb_strlen($text) < 10) {
    jout(['success' => false, 'error' => 'Almost no text was detected — the photo is probably blurry. Retake it closer and in better light.'], 422);
}

// ── Parse receipt fields ───────────────────────────────────────────
$parsed = parseReceiptText($text);

$warnings = [];
if ($parsed['amount'] === null) $warnings[] = 'Total amount not found — enter it manually.';
if ($parsed['date'] === null)    $warnings[] = 'Transaction date not found — enter it manually.';
if ($parsed['merchant'] === null) $warnings[] = 'Merchant name not found — enter it manually.';
if ($parsed['category'] === null) $warnings[] = 'Category could not be guessed — pick one manually.';
if (count($warnings) === 4) $warnings[] = 'Nothing useful could be extracted. Fill the form manually or rescan with a clearer photo.';

jout([
    'success'  => true,
    'raw_text' => $text,
    'fields'   => [
        'amount'   => $parsed['amount'],
        'date'     => $parsed['date'],
        'merchant' => $parsed['merchant'],
        'category' => $parsed['category'],
    ],
    'warnings' => $warnings,
]);

// ══════════════════════════════════════════════════════════════════
// Receipt text parsing helpers
// ══════════════════════════════════════════════════════════════════

function parseAmountToken(string $token)
{
    if (preg_match('/[0-9][0-9.,]*/', $token, $m)) {
        $token = $m[0];
    } else {
        return false;
    }
    $token = rtrim($token, '.,');
    if ($token === '') return false;

    if (strpos($token, ',') !== false && strpos($token, '.') !== false) {
        // Both separators: the last one is the decimal mark
        if (strrpos($token, ',') > strrpos($token, '.')) {
            $token = str_replace('.', '', $token);
            $token = str_replace(',', '.', $token);
        } else {
            $token = str_replace(',', '', $token);
        }
    } elseif (strpos($token, ',') !== false) {
        if (preg_match('/^\d{1,3}(,\d{3})+$/', $token)) {
            $token = str_replace(',', '', $token);      // 1,234 thousands
        } elseif (preg_match('/,\d{1,2}$/', $token)) {
            $token = str_replace(',', '.', $token);     // 45,99 decimal
        } else {
            $token = str_replace(',', '', $token);
        }
    }

    $value = (float) $token;
    if ($value <= 0 || $value > 99999999.99) return false;
    return round($value, 2);
}

function extractAmount(array $lines)
{
    $priority = [
        '/\b(grand\s*total|total\s*due|amount\s*due|balance\s*due|total\s*payable|total\s*amount|net\s*amount|order\s*total|invoice\s*total|total\s*to\s*pay|you\s*pay)\b/i' => 1,
        '/\btotal\b/i' => 2,
    ];

    $best = null;
    $bestPriority = 99;
    foreach ($lines as $line) {
        foreach ($priority as $re => $prio) {
            if (preg_match($re, $line, $m)) {
                if ($prio > $bestPriority) continue;
                // Look for a number after the keyword first, then before it
                $after = substr($line, strpos($line, $m[0]) + strlen($m[0]));
                $value = false;
                if (preg_match('/[^0-9]{0,20}([0-9][0-9.,]*)/', $after, $n)) {
                    $value = parseAmountToken($n[1]);
                }
                if ($value === false && preg_match('/([0-9][0-9.,]*)[^0-9]{0,10}$/', substr($line, 0, strpos($line, $m[0])), $n)) {
                    $value = parseAmountToken($n[1]);
                }
                if ($value !== false && $prio <= $bestPriority) {
                    $best = $value;      // later lines win within same priority
                    $bestPriority = $prio;
                }
                break;
            }
        }
    }
    return $best;
}

function extractDate(array $lines)
{
    $monthMap = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
                 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    $candidates = [];
    foreach ($lines as $i => $line) {
        $hasKeyword = (bool) preg_match('/\b(date|txn\s*date|transaction\s*date|sale\s*date|invoice\s*date|order\s*date|purchased?\s*on|dt)\b/i', $line);
        $candidates[] = ['line' => $line, 'keyword' => $hasKeyword, 'index' => $i];
    }
    // Try keyword lines first, then the rest
    usort($candidates, function ($a, $b) {
        return ((int) $b['keyword']) - ((int) $a['keyword']) ?: $a['index'] - $b['index'];
    });

    $min = strtotime('-10 years');
    $max = strtotime('+1 year');

    foreach ($candidates as $c) {
        $line = $c['line'];
        $y = $m = $d = null;

        if (preg_match('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/', $line, $n)) {
            $y = (int) $n[1]; $m = (int) $n[2]; $d = (int) $n[3];
        } elseif (preg_match('/\b(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4})\b/', $line, $n)) {
            $a = (int) $n[1]; $b = (int) $n[2];
            $y = (int) $n[3];
            if ($y < 100) $y += 2000;
            if ($a > 12) {          // DD/MM
                $d = $a; $m = $b;
            } elseif ($b > 12) {    // MM/DD
                $m = $a; $d = $b;
            } else {                // ambiguous: prefer DD/MM (app locale)
                $d = $a; $m = $b;
            }
        } elseif (preg_match('/\b(\d{1,2})\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\.?,?\s+(\d{4})\b/i', $line, $n)) {
            $d = (int) $n[1]; $m = $monthMap[strtolower($n[2])]; $y = (int) $n[3];
        } elseif (preg_match('/\b(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\.?\s+(\d{1,2}),?\s+(\d{4})\b/i', $line, $n)) {
            $m = $monthMap[strtolower($n[1])]; $d = (int) $n[2]; $y = (int) $n[3];
        }

        if ($y !== null && checkdate($m, $d, $y)) {
            $ts = mktime(0, 0, 0, $m, $d, $y);
            if ($ts >= $min && $ts <= $max) {
                return sprintf('%04d-%02d-%02d', $y, $m, $d);
            }
        }
    }
    return null;
}

function extractMerchant(array $lines)
{
    $noise = '/^(receipt|invoice|tax\s*invoice|original\s*(for|copy)|duplicate|thank|thanks|welcome|www\.|https?:|tel(?:ephone)?|phone|mobile|fax|gst|gstin|cin|fssai|cashier|server|waiter|table|counter|bill|invoice|subtotal|total|tax|vat|gst\s*rate|amount|qty|quantity|item|description|change|cash|card|visa|mastercard|rupay|debit|credit|balance|due|date|time|no\.?|invoice\s*no|bill\s*no|order|scan|app\s*no|shift|operator)/i';
    $addressish = '/\b(street|st\.|road|rd\.|avenue|ave\.|lane|nagar|colony|floor|suite|block|sector|near|behind|opposite)\b/i';

    $first8 = array_slice(array_values(array_filter($lines, function ($l) { return $l !== ''; })), 0, 8);
    foreach ($first8 as $i => $line) {
        if (mb_strlen($line) < 2 || mb_strlen($line) > 60) continue;
        if (!preg_match('/[A-Za-z]/', $line)) continue;
        if (preg_match($noise, $line)) continue;
        if (preg_match($addressish, $line)) continue;
        if (strpos($line, '@') !== false || strpos($line, 'www') !== false) continue;
        if (preg_match('/^\d+$/', $line)) continue;

        $clean = preg_replace('/[^\w\s&.\'-]/u', '', $line);   // strip symbols like * # etc.
        $clean = trim(preg_replace('/\s+/', ' ', $clean));
        if (mb_strlen($clean) >= 2) {
            // First line wins unless it is an obvious non-name (very short / generic)
            if ($i === 0 || !preg_match('/^(the|shop|store|mart|supermarket)$/i', $clean)) {
                return $clean;
            }
        }
    }
    return null;
}

function extractCategory(?string $merchant, string $text): ?string
{
    $keywords = [
        'Food' => ['restaurant', 'cafe', 'coffee', 'starbucks', 'pizza', 'burger', 'biryani', 'food',
                   'dining', 'grocer', 'supermarket', 'super mart', 'dmart', 'bigbasket', 'blinkit',
                   'grofers', 'bakery', 'eatery', 'mcdonald', 'kfc', 'subway', 'dominos', 'swiggy',
                   'zomato', 'tea', 'juice', 'kitchen', 'bistro', 'dhaba', 'sweets', 'ice cream',
                   'icecream', 'milk', 'bread', 'vegetables', 'fruits', 'chicken', 'meat',
                   'restaurant', 'pizzeria', 'chai', 'canteen', 'mess'],
        'Travel' => ['fuel', 'petrol', 'diesel', 'gasoline', 'shell', 'bpcl', 'hpcl', 'indianoil',
                     'oilpump', 'uber', 'ola', 'rapido', 'taxi', 'cab', 'airline', 'flight', 'irctc',
                     'train', 'metro', 'bus', 'parking', 'toll', 'hotel', 'airbnb', 'makemytrip',
                     'goibibo', 'oyo', 'tripadvisor', 'railway', 'airport', 'air asia', 'indigo',
                     'makemytrip'],
        'Shopping' => ['amazon', 'flipkart', 'mall', 'clothing', 'apparel', 'shoes', 'footwear',
                       'electronics', 'walmart', 'ikea', 'zara', 'nike', 'adidas', 'myntra',
                       'stationery', 'furniture', 'hardware', 'clothes', 'garments', 'retail',
                       'general store', 'variety store', 'shopping'],
        'Bills' => ['electric', 'electricity', 'water bill', 'sewer', 'internet', 'broadband',
                    'wifi', 'airtel', 'jio', 'vodafone', 'bsnl', 'recharge', 'postpaid', 'prepaid',
                    'insurance', 'bank', 'credit card', 'atm', 'loan', 'emi', 'landline',
                    'dth', 'cable', 'gas bill', 'piped gas', 'cylinder', 'bescom', 'msedcl',
                    'tneb', 'torrent power', 'adani', 'property tax', 'municipal'],
    ];
    // 'gas' alone is ambiguous (fuel vs utility) — handled via Travel first for gas station contexts
    $keywords['Travel'][] = 'gas station';
    $keywords['Travel'][] = 'petro';

    $hay = strtolower(($merchant !== '' && $merchant !== null ? $merchant . ' ' : '') . ' ' . $text);
    $scores = [];
    foreach ($keywords as $cat => $words) {
        $score = 0;
        foreach ($words as $w) {
            if (strpos($hay, $w) !== false) $score++;
        }
        $scores[$cat] = $score;
    }
    arsort($scores);
    $top = array_key_first($scores);
    return ($scores[$top] > 0) ? $top : null;
}

function parseReceiptText(string $text): array
{
    $lines = preg_split('/\r\n|\r|\n/', $text);
    $lines = array_map('trim', $lines);

    $amount = extractAmount($lines);
    $date = extractDate($lines);
    $merchant = extractMerchant($lines);
    $category = extractCategory($merchant, $text);
    if ($category === null && $amount !== null && count(array_filter($lines)) > 0) {
        $category = 'Others';   // fallback keeps the form usable
    }

    return [
        'amount'   => $amount,
        'date'     => $date,
        'merchant' => $merchant,
        'category' => $category,
    ];
}
?>
