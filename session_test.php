
<?php
session_start();

header("Content-Type: text/plain; charset=UTF-8");

if (isset($_GET["save"])) {
    $_SESSION["kynvra_test"] = "session_saved_successfully";
    session_write_close();

    echo "Test value saved.\n";
    echo "Now open this page WITHOUT ?save=1:\n";
    echo "http://localhost/kynvra/session_test.php";
    exit;
}

echo "Session ID: " . session_id() . "\n";
echo "Cookie received: "
    . (isset($_COOKIE[session_name()]) ? "YES" : "NO")
    . "\n";

echo "Saved test value: "
    . ($_SESSION["kynvra_test"] ?? "NOT FOUND")
    . "\n";
?>
