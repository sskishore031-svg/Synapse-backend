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

$apiKey = defined('SYNAPSE_AI_API_KEY') ? SYNAPSE_AI_API_KEY : '';
if ($apiKey === '' || $apiKey === '<PASTE_YOUR_API_KEY_HERE>') {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'AI API key not configured.']);
    exit();
}

$prompt = "Analyze the provided lecture notes or image and return ONLY valid JSON (no markdown fences, no extra text) with this exact structure:\n" .
    "{\n" .
    "  \"title\": \"Crisp 3-6 word topic title\",\n" .
    "  \"summary_notes\": \"Clean structured study notes in plain text with bullet points (use • for bullets, no ** or # markdown symbols)\",\n" .
    "  \"flashcards\": [\n" .
    "    {\"front\": \"Question or term 1\", \"back\": \"Concise answer 1\"},\n" .
    "    {\"front\": \"Question or term 2\", \"back\": \"Concise answer 2\"},\n" .
    "    {\"front\": \"Question or term 3\", \"back\": \"Concise answer 3\"},\n" .
    "    {\"front\": \"Question or term 4\", \"back\": \"Concise answer 4\"},\n" .
    "    {\"front\": \"Question or term 5\", \"back\": \"Concise answer 5\"}\n" .
    "  ],\n" .
    "  \"mcqs\": [\n" .
    "    {\"question\": \"MCQ 1\", \"options\": [\"Option A\", \"Option B\", \"Option C\", \"Option D\"], \"correct_index\": 0, \"explanation\": \"Why A is correct\"},\n" .
    "    {\"question\": \"MCQ 2\", \"options\": [\"Option A\", \"Option B\", \"Option C\", \"Option D\"], \"correct_index\": 1, \"explanation\": \"Why B is correct\"},\n" .
    "    {\"question\": \"MCQ 3\", \"options\": [\"Option A\", \"Option B\", \"Option C\", \"Option D\"], \"correct_index\": 2, \"explanation\": \"Why C is correct\"}\n" .
    "  ]\n" .
    "}\n";

if ($customTitle !== '') {
    $prompt .= "\nPreferred Topic Title: {$customTitle}\n";
}
if ($notesText !== '') {
    $notesText = substr($notesText, 0, 12000);
    $prompt .= "\nLecture Notes:\n{$notesText}\n";
}

$models = ($imageBase64 !== '')
    ? ['meta-llama/llama-4-scout-17b-16e-instruct', 'llama-3.2-11b-vision-preview', 'llama-3.2-90b-vision-preview']
    : ['llama-3.3-70b-versatile', 'openai/gpt-oss-120b'];

$pack = null;
$lastErr = '';

// If scanned PDF remains in $imageBase64, send directly to Gemini Vision/PDF OCR
if ($imageBase64 !== '' && stripos($imageMime, 'pdf') !== false) {
    $geminiKey = defined('SYNAPSE_GEMINI_API_KEY') ? SYNAPSE_GEMINI_API_KEY : $apiKey;
    foreach (['gemini-2.0-flash', 'gemini-1.5-flash'] as $gModel) {
        $gUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$gModel}:generateContent?key=" . urlencode($geminiKey);
        $ch = curl_init($gUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'contents' => [[
                'parts' => [
                    ['text' => $prompt],
                    ['inlineData' => ['mimeType' => 'application/pdf', 'data' => $imageBase64]]
                ]
            ]],
            'generationConfig' => ['temperature' => 0.3, 'maxOutputTokens' => 1600]
        ]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code >= 200 && $code < 300 && !empty($res)) {
            $gData = json_decode($res, true);
            $rawText = trim((string)($gData['candidates'][0]['content']['parts'][0]['text'] ?? ''));
            $rawText = preg_replace('/^```json\s*/i', '', $rawText);
            $rawText = preg_replace('/\s*```$/', '', $rawText);
            $decoded = json_decode($rawText, true);
            if (is_array($decoded) && !empty($decoded['summary_notes'])) {
                $pack = $decoded;
                break;
            }
            $lastErr = "Invalid JSON from Gemini {$gModel}";
        } else {
            $lastErr = "Gemini {$gModel} HTTP {$code}: " . substr((string)$res, 0, 250);
        }
    }
} else {
foreach ($models as $model) {
    $userContent = ($imageBase64 !== '')
        ? [
            ['type' => 'text', 'text' => $prompt],
            ['type' => 'image_url', 'image_url' => ['url' => "data:{$imageMime};base64,{$imageBase64}"]]
          ]
        : $prompt;

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => 'You are SYNAPSE AI Study Pack Generator. Always output strictly valid JSON only.'],
            ['role' => 'user', 'content' => $userContent],
        ],
        'temperature' => 0.3,
        'max_tokens' => 1600,
    ]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey,
    ]);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code >= 200 && $code < 300 && !empty($res)) {
        $data = json_decode($res, true);
        $rawText = trim((string)($data['choices'][0]['message']['content'] ?? ''));
        $rawText = preg_replace('/^```json\s*/i', '', $rawText);
        $rawText = preg_replace('/\s*```$/', '', $rawText);
        if (preg_match('/\{.*\}/s', $rawText, $jm)) {
            $rawText = $jm[0];
        }
        $decoded = json_decode($rawText, true);
        if (is_array($decoded) && !empty($decoded['summary_notes'])) {
            $pack = $decoded;
            break;
        }
        $lastErr = "Invalid JSON from {$model}";
    } else {
        $lastErr = "HTTP {$code} from {$model}: " . substr((string)$res, 0, 200);
    }
}
}

if (!$pack) {
    http_response_code(502);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Failed to generate study pack from AI.', 'error' => $lastErr]);
    exit();
}

$finalTitle = $customTitle !== '' ? $customTitle : (string)($pack['title'] ?? 'AI Study Pack');
$summaryNotes = (string)($pack['summary_notes'] ?? '');
$flashcards = array_slice((array)($pack['flashcards'] ?? []), 0, 5);
$mcqs = array_slice((array)($pack['mcqs'] ?? []), 0, 3);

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
