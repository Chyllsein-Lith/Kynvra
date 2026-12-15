<?php

require_once "db.php";

header("Content-Type: application/json");

$email = trim($_GET["email"] ?? "");

if ($email === "") {
    echo json_encode([
        "success" => false,
        "message" => "Email is required."
    ]);
    exit;
}

$stmt = $conn->prepare(
    "SELECT 
        users.id,
        users.email,
        users.role,
        profiles.full_name,
        profiles.height,
        profiles.weight,
        profiles.goal,
        profiles.experience,
        profiles.gender,
        profiles.age
     FROM users
     LEFT JOIN profiles ON users.id = profiles.user_id
     WHERE users.email = ?"
);

$stmt->bind_param("s", $email);
$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo json_encode([
        "success" => false,
        "message" => "User not found."
    ]);
    exit;
}

$user = $result->fetch_assoc();

echo json_encode([
    "success" => true,
    "user" => $user
]);

$stmt->close();
$conn->close();

?>