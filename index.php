<?php
require_once __DIR__ . '/config/database.php';

if (isset($_SESSION['user_id'])) {
    header("Location: " . Security::postLoginUrl());
    exit();
} else {
    header("Location: login.php");
    exit();
}
?>
