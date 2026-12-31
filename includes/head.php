<?php
/**
 * Shared <head> partial.
 * Usage: $page_title = 'Dashboard'; include 'includes/head.php';
 */
if (!defined('SECURITY_INCLUDED')) { die('Direct access not allowed.'); }
$page_title = isset($page_title) && $page_title !== '' ? $page_title : 'Dashboard';
$page_desc   = isset($page_desc) ? $page_desc : 'Expense Tracker & Budget Management';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#141A0E">
<meta name="description" content="<?php echo htmlspecialchars($page_desc); ?>">
<title><?php echo htmlspecialchars($page_title); ?> · Expense Tracker</title>
<link rel="icon" href="favicon.svg" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>
