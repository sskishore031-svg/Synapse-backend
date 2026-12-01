<?php
// Profile & Photo Upload Endpoint - Synapse AI Backend (5 Core Tables)
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-User-Email, X-User-Id, ngrok-skip-browser-warning");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit();
}

$dbPath = file_exists(__DIR__ . '/config/db.php') ? __DIR__ . '/config/db.php' : __DIR__ . '/../config/db.php';
require_once $dbPath;
require_once __DIR__ . '/profile_stats_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "message" => "POST method required"
    ]);
    exit;
}

// Helper to determine protocol & photo URL
function buildPhotoUrl($photoPath) {
    if (empty($photoPath)) return null;
    if (preg_match('/^https?:\/\//i', $photoPath)) return $photoPath;
    if (str_starts_with($photoPath, 'data:image')) return $photoPath;
    $forwardedProto = strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
    $isHttps = ($forwardedProto === 'https') || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $protocol = $isHttps ? "https://" : "http://";
    $host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $protocol . $host . "/Synapse_backend/" . ltrim($photoPath, '/');
}

function formatUserResponse($user, $pdo) {
    $interests = ['Computer Science', 'Artificial Intelligence', 'Mathematics'];
    if (!empty($user['selected_interests'])) {
        $decoded = json_decode($user['selected_interests'], true);
        $interests = is_array($decoded) ? $decoded : array_map('trim', explode(',', $user['selected_interests']));
    }

    $avatarUrl = buildPhotoUrl($user['avatar_url'] ?? null);
    $rawPath = $user['avatar_url'] ?? null;
    $stats = synapse_compute_user_profile_stats($pdo, (int)$user['id']);

    return [
        'id' => (int)$user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'phone' => '+1 202-555-0147',
        'bio' => 'Passionate student exploring AI, Computer Science & Mathematics.',
        'course' => 'B.Tech Computer Science · Year 3',
        'preferred_language' => 'English',
        'interests' => $interests,
        'selected_interests' => $interests,
        'study_goal' => '25 min / day',
        'notifications_enabled' => true,
        'avatar_url' => $avatarUrl,
        'profile_photo' => $rawPath ?: $avatarUrl,
        'photo_url' => $avatarUrl,
        'achievements_count' => $stats['achievements_count'],
        'user_streak' => $stats['user_streak'],
        'quiz_count' => $stats['quiz_count'],
        'notes_count' => $stats['notes_count'],
        'created_at' => $user['created_at'] ?? null
    ];
}

// Ensure profile_image column exists on users table and user_profiles table exists
try { $pdo->exec("ALTER TABLE users ADD COLUMN profile_image VARCHAR(255) NULL"); } catch (Exception $e) {}
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_profiles (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL UNIQUE,
            selected_interests TEXT NULL,
            avatar_url VARCHAR(255) NULL,
            course VARCHAR(255) NULL,
            study_goal VARCHAR(100) NULL,
            bio TEXT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e) {}

try {
    // 1. Identify User
    $userId = $_POST['user_id'] ?? $_POST['id'] ?? null;
    $email = trim($_POST['email'] ?? '');

    if (empty($email) && !empty($_SERVER['HTTP_X_USER_EMAIL'])) {
        $email = trim($_SERVER['HTTP_X_USER_EMAIL']);
    }
    if (empty($userId) && !empty($_SERVER['HTTP_X_USER_ID'])) {
        $userId = trim($_SERVER['HTTP_X_USER_ID']);
    }

    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['Authorization'] ?? '';
    if (empty($email) && !empty($authHeader)) {
        if (preg_match('/(?:Bearer\s+)?(\S+@\S+)/i', $authHeader, $matches)) {
            $email = $matches[1];
        }
    }

    $sql = "
        SELECT u.id, u.name, u.email, u.created_at, p.selected_interests, p.avatar_url
        FROM users u
        LEFT JOIN user_profiles p ON u.id = p.user_id
    ";

    $user = null;
    if (!empty($userId)) {
        $stmt = $pdo->prepare($sql . " WHERE u.id = :id LIMIT 1");
        $stmt->execute(["id" => $userId]);
        $user = $stmt->fetch();
    } elseif (!empty($email)) {
        $stmt = $pdo->prepare($sql . " WHERE u.email = :email LIMIT 1");
        $stmt->execute(["email" => $email]);
        $user = $stmt->fetch();
    } else {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "User ID or Email is required."]);
        exit;
    }

    if (!$user) {
        http_response_code(404);
        echo json_encode(["status" => "error", "message" => "User not found."]);
        exit;
    }

    $uid = (int)$user["id"];

    // 2. Extract input fields
    $name = trim($_POST["name"] ?? "");
    $interestsInput = $_POST["selected_interests"] ?? $_POST["interests"] ?? null;

    // 3. Handle File Upload or Removal if provided
    $avatarUrl = $user["avatar_url"];
    $removePhoto = filter_var($_POST['remove_photo'] ?? $_POST['removePhoto'] ?? false, FILTER_VALIDATE_BOOLEAN);

    if ($removePhoto) {
        $avatarUrl = null;
    } else {
        $uploadedFile = $_FILES["profile_photo"] ?? $_FILES["photo"] ?? $_FILES["avatar"] ?? $_FILES["image"] ?? $_FILES["file"] ?? null;
        if ($uploadedFile && isset($uploadedFile["error"]) && $uploadedFile["error"] === UPLOAD_ERR_OK) {
            $file = $uploadedFile;
            $uploadDir = __DIR__ . "/../uploads/avatars/";
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }

            $ext = strtolower(pathinfo($file["name"], PATHINFO_EXTENSION));
            if (!in_array($ext, ["jpg", "jpeg", "png", "webp"])) {
                $ext = "jpg";
            }
            $filename = "user_" . $uid . "_" . time() . "." . $ext;
            $destination = $uploadDir . $filename;
            if (move_uploaded_file($file["tmp_name"], $destination)) {
                $avatarUrl = "uploads/avatars/" . $filename;
            }
        } elseif (!empty($_POST["profile_image_base64"]) || !empty($_POST["avatar_base64"]) || (isset($_POST["profile_photo"]) && str_starts_with($_POST["profile_photo"], "data:image"))) {
            $base64Image = $_POST["profile_image_base64"] ?? $_POST["avatar_base64"] ?? $_POST["profile_photo"];
            $uploadDir = __DIR__ . "/../uploads/avatars/";
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            if (strpos($base64Image, 'base64,') !== false) {
                $base64Image = explode('base64,', $base64Image)[1];
            }
            $decodedData = base64_decode($base64Image);
            if ($decodedData !== false) {
                $filename = "user_" . $uid . "_" . time() . ".jpg";
                file_put_contents($uploadDir . $filename, $decodedData);
                $avatarUrl = "uploads/avatars/" . $filename;
            }
        }
    }

    // 4. Update users table (Core Table 1)
    if (!empty($name)) {
        $updUser = $pdo->prepare("UPDATE users SET name = :name WHERE id = :id");
        $updUser->execute(["name" => $name, "id" => $uid]);
    }

    // 5. Update user_profiles table (Core Table 2)
    $interestsJson = $user['selected_interests'];
    if ($interestsInput !== null) {
        $interestsArr = is_array($interestsInput) ? $interestsInput : (json_decode($interestsInput, true) ?: array_map('trim', explode(',', $interestsInput)));
        $interestsJson = json_encode(array_values(array_filter($interestsArr)));
    }

    $updProfile = $pdo->prepare("
        INSERT INTO user_profiles (user_id, selected_interests, avatar_url)
        VALUES (:uid, :interests, :avatar)
        ON DUPLICATE KEY UPDATE 
            selected_interests = COALESCE(:interests_update, selected_interests),
            avatar_url = :avatar_update
    ");
    $updProfile->execute([
        "uid" => $uid,
        "interests" => $interestsJson,
        "avatar" => $avatarUrl,
        "interests_update" => $interestsJson,
        "avatar_update" => $avatarUrl
    ]);

    try {
        $pdo->prepare("UPDATE users SET profile_image = :avatar WHERE id = :id")->execute(['avatar' => $avatarUrl, 'id' => $uid]);
    } catch (Exception $e) {}

    // 6. Fetch updated record
    $fetch = $pdo->prepare($sql . " WHERE u.id = :id");
    $fetch->execute(["id" => $uid]);
    $savedUser = $fetch->fetch();

    http_response_code(200);
    echo json_encode([
        "status" => "success",
        "message" => "Profile updated successfully.",
        "user" => formatUserResponse($savedUser, $pdo)
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Upload failed: " . $e->getMessage()]);
}
