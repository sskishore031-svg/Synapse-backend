<?php
set_time_limit(60);
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-User-Email, X-User-Id, ngrok-skip-browser-warning");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/db.php';
if (file_exists(__DIR__ . '/../.env.secret.php')) {
    @include_once __DIR__ . '/../.env.secret.php';
}

$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true);
if (!is_array($jsonInput)) $jsonInput = [];

$userId = (int)($jsonInput['user_id'] ?? $_POST['user_id'] ?? $_SERVER['HTTP_X_USER_ID'] ?? 0);
$email = trim((string)($jsonInput['email'] ?? $_POST['email'] ?? $_SERVER['HTTP_X_USER_EMAIL'] ?? ''));
$customTitle = trim((string)($jsonInput['title'] ?? $_POST['title'] ?? ''));
$notesText = trim((string)($jsonInput['notes_text'] ?? $_POST['notes_text'] ?? ''));
$imageBase64 = trim((string)($jsonInput['image_base64'] ?? $_POST['image_base64'] ?? ''));
$imageMime = trim((string)($jsonInput['image_mime'] ?? $_POST['image_mime'] ?? 'image/jpeg'));

// Handle multipart file upload
if (!empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
    $bytes = file_get_contents($_FILES['image']['tmp_name']);
    if ($bytes !== false) {
        $imageBase64 = base64_encode($bytes);
        $imageMime = $_FILES['image']['type'] ?: 'image/jpeg';
    }
}

// Resolve user by email first, then user_id
$uid = 0;
try {
    if ($email !== '') {
        $st = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(:e) LIMIT 1");
        $st->execute(['e' => $email]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) $uid = (int)$row['id'];
    }
    if ($uid <= 0 && $userId > 0) {
        $st = $pdo->prepare("SELECT id FROM users WHERE id = :id LIMIT 1");
        $st->execute(['id' => $userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) $uid = (int)$row['id'];
    }
} catch (Exception $e) {}

if ($notesText === '' && $imageBase64 === '') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Please provide lecture text, an image, or a PDF.']);
    exit();
}

// If a PDF was uploaded, extract its text so Groq text models can process it
if ($imageBase64 !== '' && stripos($imageMime, 'pdf') !== false) {
    $pdfBytes = base64_decode($imageBase64);
    $extracted = '';
    if ($pdfBytes !== false) {
        if (preg_match_all('/stream\s*(.*?)\s*endstream/s', $pdfBytes, $streams)) {
            foreach ($streams[1] as $st) {
                $raw = @gzuncompress($st);
                if ($raw === false) $raw = $st;
                if (preg_match_all('/\(([^()]*)\)\s*Tj|\[\s*(.*?)\s*\]\s*TJ/s', $raw, $matches)) {
                    foreach ($matches[1] as $m) { if ($m !== '') $extracted .= $m . ' '; }
                    foreach ($matches[2] as $m) {
                        if ($m !== '' && preg_match_all('/\(([^()]*)\)/', $m, $sub)) {
                            $extracted .= implode('', $sub[1]) . ' ';
                        }
                    }
                }
            }
        }
    }
    $extracted = trim(preg_replace('/\s+/', ' ', $extracted));
    if ($extracted !== '') {
        $notesText = trim($notesText . "\n\n" . substr($extracted, 0, 12000));
        $imageBase64 = '';
    }
    // If scanned PDF (no selectable text), keep $imageBase64 + $imageMime for Gemini inlineData PDF OCR
}

$sentences = preg_split('/(?<=[.!?])\s+|\n+/', trim($notesText));
$sentences = array_values(array_filter(array_map('trim', $sentences), fn($s) => strlen($s) > 10));
if (empty($sentences)) {
    $sentences = [trim($notesText)];
}
$bullets = array_map(fn($s) => '• ' . $s, array_slice($sentences, 0, 6));
$summaryNotes = implode("\n", $bullets);
$finalTitle = $customTitle !== '' ? $customTitle : 'Study Pack';

$flashcards = [];
for ($i = 0; $i < 5; $i++) {
    $s = $sentences[$i % count($sentences)];
    $flashcards[] = [
        'front' => "Key Concept " . ($i + 1) . " ({$finalTitle})",
        'back' => $s,
    ];
}
$mcqs = [];
for ($i = 0; $i < 3; $i++) {
    $s = $sentences[$i % count($sentences)];
    $mcqs[] = [
        'question' => "Which statement accurately reflects {$finalTitle}?",
        'options' => [$s, 'None of the above', 'Only applies in reverse order', 'Not related to this topic'],
        'correct_index' => 0,
        'explanation' => $s,
    ];
}

// Save to MySQL study_notes & flashcards
$savedToDb = false;
if ($uid > 0) {
    try {
        $nStmt = $pdo->prepare("INSERT INTO study_notes (user_id, subject_id, chapter_id, chapter_title, note_content) VALUES (?, 'ai-study-pack', 1, ?, ?)");
        $nStmt->execute([$uid, $finalTitle, $summaryNotes]);

        $pdo->exec("CREATE TABLE IF NOT EXISTS flashcards (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            topic VARCHAR(255) NOT NULL,
            front_text TEXT NOT NULL,
            back_text TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
        $fStmt = $pdo->prepare("INSERT INTO flashcards (user_id, topic, front_text, back_text) VALUES (?, ?, ?, ?)");
        foreach ($flashcards as $fc) {
            $fStmt->execute([$uid, $finalTitle, (string)($fc['front'] ?? ''), (string)($fc['back'] ?? '')]);
        }
        $savedToDb = true;
    } catch (Exception $e) {}
}

echo json_encode([
    'status' => 'success',
    'success' => true,
    'user_id' => $uid,
    'saved_to_db' => $savedToDb,
    'title' => $finalTitle,
    'summary_notes' => $summaryNotes,
    'flashcards' => $flashcards,
    'mcqs' => $mcqs,
]);
