<?php
// Unified Daily Tasks API Endpoint - Synapse AI Backend
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, X-User-Email, X-User-Id, ngrok-skip-browser-warning");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$dbPath = file_exists(__DIR__ . '/config/db.php') ? __DIR__ . '/config/db.php' : __DIR__ . '/../config/db.php';
require_once $dbPath;

$input = json_decode(file_get_contents("php://input"), true) ?? [];
$action = $_GET['action'] ?? $input['action'] ?? $_POST['action'] ?? '';
$userId = $_GET['user_id'] ?? $_GET['id'] ?? $input['user_id'] ?? $input['id'] ?? $_POST['user_id'] ?? $_SERVER['HTTP_X_USER_ID'] ?? null;
$email = trim($_GET['email'] ?? $input['email'] ?? $_POST['email'] ?? $_SERVER['HTTP_X_USER_EMAIL'] ?? '');

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `daily_tasks` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `title` VARCHAR(255) NOT NULL,
            `is_completed` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_daily_tasks_uid` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $user = null;
    if (!empty($email)) {
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();
    }
    if (!$user && !empty($userId)) {
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch();
    }
    if (!$user) {
        $stmt = $pdo->query("SELECT id, name, email FROM users ORDER BY id DESC LIMIT 1");
        $user = $stmt->fetch();
    }

    if (!$user) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'User not found.']);
        exit();
    }

    $uid = (int)$user['id'];
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'POST') {
        if ($action === 'create' || $action === 'add' || (!empty($input['title']) && empty($action))) {
            $title = trim((string)($input['title'] ?? $_POST['title'] ?? ''));
            if ($title === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Task title cannot be empty.']);
                exit();
            }
            $ins = $pdo->prepare("INSERT INTO daily_tasks (user_id, title, is_completed) VALUES (:uid, :title, 0)");
            $ins->execute(['uid' => $uid, 'title' => $title]);
            $newId = (int)$pdo->lastInsertId();

            echo json_encode([
                'status' => 'success',
                'success' => true,
                'task' => ['id' => $newId, 'user_id' => $uid, 'title' => $title, 'is_completed' => false],
            ]);
            exit();
        }

        if ($action === 'toggle') {
            $taskId = (int)($input['task_id'] ?? $input['id'] ?? $_POST['task_id'] ?? $_POST['id'] ?? 0);
            $isCompleted = filter_var($input['is_completed'] ?? $_POST['is_completed'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            $upd = $pdo->prepare("UPDATE daily_tasks SET is_completed = :done WHERE id = :id AND user_id = :uid");
            $upd->execute(['done' => $isCompleted, 'id' => $taskId, 'uid' => $uid]);

            echo json_encode([
                'status' => 'success',
                'success' => true,
                'task_id' => $taskId,
                'is_completed' => (bool)$isCompleted,
            ]);
            exit();
        }

        if ($action === 'delete') {
            $taskId = (int)($input['task_id'] ?? $input['id'] ?? $_POST['task_id'] ?? $_POST['id'] ?? 0);
            $del = $pdo->prepare("DELETE FROM daily_tasks WHERE id = :id AND user_id = :uid");
            $del->execute(['id' => $taskId, 'uid' => $uid]);

            echo json_encode(['status' => 'success', 'success' => true, 'task_id' => $taskId]);
            exit();
        }
    }

    $listStmt = $pdo->prepare("SELECT id, user_id, title, is_completed, created_at FROM daily_tasks WHERE user_id = :uid ORDER BY id DESC");
    $listStmt->execute(['uid' => $uid]);
    $rows = $listStmt->fetchAll() ?: [];
    $tasks = array_map(function ($r) {
        return [
            'id' => (int)$r['id'],
            'user_id' => (int)$r['user_id'],
            'title' => (string)$r['title'],
            'is_completed' => (bool)$r['is_completed'],
            'created_at' => $r['created_at'],
        ];
    }, $rows);

    echo json_encode([
        'status' => 'success',
        'success' => true,
        'tasks' => $tasks,
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Tasks error: ' . $e->getMessage()]);
}
