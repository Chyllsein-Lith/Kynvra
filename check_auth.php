<?php

require_once __DIR__ . "/auth.php";
require_once __DIR__ . "/db.php";

header("Content-Type: application/json; charset=UTF-8");

$user = requireLogin();

$stmt = $conn->prepare(
    "SELECT
        u.id,
        u.email,
        u.role,
        p.full_name,
        p.height,
        p.weight,
        p.goal,
        p.experience,
        p.gender,
        p.age
     FROM users u
     LEFT JOIN profiles p ON p.user_id = u.id
     WHERE u.id = ?
     LIMIT 1"
);

$stmt->bind_param("i", $user["id"]);
$stmt->execute();

$row = $stmt->get_result()->fetch_assoc();

if (!$row) {
    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Account not found."
    ]);

    exit;
}

$_SESSION["email"] = $row["email"];
$_SESSION["role"] = $row["role"];

echo json_encode([
    "success" => true,
    "user" => [
        "id" => (int)$row["id"],
        "email" => $row["email"],
        "role" => $row["role"],
        "name" => $row["full_name"] ?? "",
        "height" => $row["height"],
        "weight" => $row["weight"],
        "goal" => $row["goal"],
        "experience" => $row["experience"],
        "gender" => $row["gender"],
        "age" => $row["age"]
    ]
], JSON_UNESCAPED_UNICODE);

?>