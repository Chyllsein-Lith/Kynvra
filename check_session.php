
<?php
session_start();

header("Content-Type: application/json; charset=UTF-8");

echo json_encode([
    "success" => isset($_SESSION["user_id"]),
    "message" => isset($_SESSION["user_id"])
        ? "Session is working!"
        : "No active login session.",
    "session_id" => session_id(),
    "cookie_received" => isset($_COOKIE[session_name()]),
    "session_data" => $_SESSION
], JSON_PRETTY_PRINT);
?>
