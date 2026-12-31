<?php
/**
 * OCR.space API configuration
 *
 * Setup:
 *   1. Get a FREE API key: https://ocr.space/ocrapi/freekey
 *      (25,000 requests/month, 500/day per IP, 1 MB max file size)
 *   2. Paste the key below.
 *   3. The built-in "helloworld" demo key works for light testing only.
 */
define('OCRSPACE_API_KEY', 'YOUR_OCRSPACE_API_KEY');
define('OCRSPACE_ENDPOINT', 'https://api.ocr.space/parse/image');

// OCR.space FREE plan rejects files larger than 1 MB.
define('OCR_MAX_FILE_BYTES', 1048576); // 1 MB
define('OCR_TIMEOUT_SECONDS', 40);

// Engine 2 = best all-round (default). Engine 3 = highest accuracy, own quota.
define('OCR_ENGINE', 2);

// Allowed receipt image types
define('OCR_ALLOWED_MIME', ['image/jpeg', 'image/png', 'image/gif', 'image/bmp', 'image/tiff']);
?>
