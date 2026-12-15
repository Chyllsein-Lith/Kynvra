
<?php
header("Content-Type: application/json");

require_once "db.php";

$start = microtime(true);

// Allowed record limits
$allowed_limits = [5000, 10000, 50000, 100000];

// Get requested limit from URL
$limit = isset($_GET["limit"]) ? (int) $_GET["limit"] : 5000;

if (!in_array($limit, $allowed_limits, true)) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "error" => "Invalid limit. Use 5000, 10000, 50000, or 100000."
    ]);

    exit;
}

try {
    // Safely retrieve the requested number of records
    $stmt = $conn->prepare("
        SELECT id, email, role
        FROM load_test_users
        ORDER BY id DESC
        LIMIT ?
    ");

    if (!$stmt) {
        throw new Exception("Database prepare failed");
    }

    $stmt->bind_param("i", $limit);

    if (!$stmt->execute()) {
        throw new Exception("Database query failed");
    }

    $result = $stmt->get_result();

    $users = $result->fetch_all(MYSQLI_ASSOC);

    $elapsed = round((microtime(true) - $start) * 1000, 2);

    echo json_encode([
        "success" => true,
        "requested_records" => $limit,
        "records_returned" => count($users),
        "database_response_ms" => $elapsed
    ]);

    $stmt->close();

} catch (Throwable $e) {
    http_response_code(500);

    echo json_encode([
        "success" => false,
        "error" => "Database query failed"
    ]);
}
