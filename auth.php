
<?php

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/*
   Require a logged-in user.
   Use this file in PHP endpoints that need authentication.
*/
function requireLogin(): array
{
    if (empty($_SESSION["user_id"])) {
        http_response_code(401);
        header("Content-Type: application/json; charset=UTF-8");

        echo json_encode([
            "success" => false,
            "message" => "Please log in first."
        ]);

        exit;
    }

    return [
        "id" => (int) $_SESSION["user_id"],
        "email" => $_SESSION["email"] ?? "",
        "role" => $_SESSION["role"] ?? ""
    ];
}

/*
   Require a particular role, such as member or coach.
*/
function requireRole(array $allowedRoles): array
{
    $user = requireLogin();

    if (!in_array($user["role"], $allowedRoles, true)) {
        http_response_code(403);
        header("Content-Type: application/json; charset=UTF-8");

        echo json_encode([
            "success" => false,
            "message" => "You do not have permission to access this feature."
        ]);

        exit;
    }

    return $user;
}
?>
