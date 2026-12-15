
<?php
require_once "auth.php";
require_once "db.php";

header("Content-Type: application/json; charset=UTF-8");

$user = requireRole(["member"]);

$coachId = (int) ($_POST["coach_id"] ?? 0);

if ($coachId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Please select a valid coach."
    ]);
    exit;
}

// Check whether the selected account is a coach.
$stmt = $conn->prepare(
    "SELECT id FROM users WHERE id = ? AND role = 'coach' LIMIT 1"
);
$stmt->bind_param("i", $coachId);
$stmt->execute();
$coach = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$coach) {
    echo json_encode([
        "success" => false,
        "message" => "The selected account is not a valid coach."
    ]);
    exit;
}

// Assign this logged-in member to the selected coach.
$stmt = $conn->prepare(
    "INSERT INTO coach_clients (client_id, coach_id)
     VALUES (?, ?)
     ON DUPLICATE KEY UPDATE coach_id = VALUES(coach_id)"
);

$stmt->bind_param("ii", $user["id"], $coachId);

if ($stmt->execute()) {
    echo json_encode([
        "success" => true,
        "message" => "Coach assigned successfully."
    ]);
} else {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Could not assign the coach."
    ]);
}

$stmt->close();
$conn->close();
?>
