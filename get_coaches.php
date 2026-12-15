<?php

require_once __DIR__ . "/auth.php";
require_once __DIR__ . "/db.php";

header("Content-Type: application/json; charset=UTF-8");

requireRole(["member"]);

$sql = "
    SELECT
        u.id,
        u.email,
        COALESCE(NULLIF(p.full_name, ''), 'Kynvra Coach') AS name,
        p.goal,
        p.coach_focus,
        p.coach_experience,
        p.coach_availability,
        p.coach_bio,
        p.coach_style
    FROM users u
    LEFT JOIN profiles p ON p.user_id = u.id
    WHERE u.role = 'coach'
    ORDER BY name
";

$result = $conn->query($sql);

if (!$result) {
    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Could not load coaches."
    ]);

    exit;
}

echo json_encode([
    "success" => true,
    "coaches" => $result->fetch_all(MYSQLI_ASSOC)
], JSON_UNESCAPED_UNICODE);

?>