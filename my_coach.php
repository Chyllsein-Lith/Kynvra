
<?php
require_once "auth.php";
require_once "db.php";

header("Content-Type: application/json; charset=UTF-8");

$user = requireRole(["member"]);

$sql = "SELECT u.id, u.email, p.full_name, cc.created_at
        FROM coach_clients cc
        JOIN users u ON u.id = cc.coach_id
        LEFT JOIN profiles p ON p.user_id = u.id
        WHERE cc.client_id = ?
        LIMIT 1";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user["id"]);
$stmt->execute();

$result = $stmt->get_result();
$coach = $result->fetch_assoc();

echo json_encode([
    "success" => true,
    "has_coach" => (bool) $coach,
    "coach" => $coach ? [
        "id" => (int) $coach["id"],
        "email" => $coach["email"],
        "name" => $coach["full_name"] ?: "Kynvra Coach"
    ] : null
]);

$stmt->close();
$conn->close();
?>
