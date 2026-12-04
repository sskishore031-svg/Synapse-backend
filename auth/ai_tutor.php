<?php
set_time_limit(60);
// AI Tutor API Endpoint - Synapse AI Backend with RAG Weighted Scoring & Stemming
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, X-User-Email, X-User-Id, ngrok-skip-browser-warning");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/code_runner_helper.php';
if (file_exists(__DIR__ . '/../.env.secret.php')) {
    @include_once __DIR__ . '/../.env.secret.php';
}

function synapse_query_fast_api($question, $history = [], $preferredName = '') {
    if (!defined('SYNAPSE_AI_API_KEY') || SYNAPSE_AI_API_KEY === '' || SYNAPSE_AI_API_KEY === '<PASTE_YOUR_API_KEY_HERE>') {
        return null;
    }
    $url = 'https://api.groq.com/openai/v1/chat/completions';

    $userName = !empty($preferredName) ? $preferredName : 'THARUN';
    $systemPrompt = "You are SYNAPSE AI, an ultra-helpful, friendly study, coding, and general knowledge companion for {$userName}. " .
        "Answer every question directly, accurately, and concisely. Current year is 2026 (C. Joseph Vijay is the Chief Minister of Tamil Nadu since May 10, 2026).";

    $messages = [['role' => 'system', 'content' => $systemPrompt]];
    if (is_array($history)) {
        foreach (array_slice($history, -6) as $h) {
            $r = (($h['role'] ?? '') === 'assistant') ? 'assistant' : 'user';
            $c = trim((string)($h['content'] ?? ''));
            if ($c !== '') {
                $messages[] = ['role' => $r, 'content' => $c];
            }
        }
    }
    $messages[] = ['role' => 'user', 'content' => (string)$question];

    $models = ['llama-3.3-70b-versatile', 'openai/gpt-oss-120b', 'llama-3.1-8b-instant'];
    foreach ($models as $model) {
        $ch = @curl_init($url);
        if (!$ch) return null;
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'model' => $model,
            'messages' => $messages,
            'temperature' => 0.4,
            'max_tokens' => 1024,
        ]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . SYNAPSE_AI_API_KEY,
        ]);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        $res = @curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);

        if ($code >= 200 && $code < 300 && !empty($res)) {
            $data = json_decode($res, true);
            $reply = trim((string)($data['choices'][0]['message']['content'] ?? ''));
            if ($reply !== '') return $reply;
        }
        @file_put_contents(__DIR__ . '/../ai_debug.log', date('c') . " GROQ model={$model} HTTP={$code} ERR={$cerr}\n", FILE_APPEND);
        if ($code !== 404 && $code !== 400) {
            break;
        }
    }
    return null;
}

// Helper functions for LLM routing and Conversational Intelligence
function synapse_build_llm_messages($systemPrompt, $question, $history = []) {
    $messages = [['role' => 'system', 'content' => $systemPrompt]];
    if (is_array($history) && !empty($history)) {
        $recent = array_slice($history, -6);
        foreach ($recent as $h) {
            $role = (($h['role'] ?? '') === 'assistant') ? 'assistant' : 'user';
            $text = trim((string)($h['content'] ?? ''));
            if ($text !== '') {
                $messages[] = ['role' => $role, 'content' => $text];
            }
        }
    }
    $messages[] = ['role' => 'user', 'content' => $question];
    return $messages;
}

function synapse_is_valid_llm_text($text) {
    $t = trim((string)$text);
    if ($t === '') return false;
    $lower = strtolower($t);
    if (strpos($lower, '<html') !== false ||
        strpos($lower, '<!doctype') !== false ||
        strpos($lower, 'bad gateway') !== false) {
        return false;
    }
    return true;
}

function synapse_query_ollama($question, $history = [], $preferredName = '') {
    $systemPrompt = "You are SYNAPSE AI Study Assistant, built by Tharun, Kishore & Team (SYNAPSE AI v1.0 Foundation -> v2.0 Cross-Platform Sync -> v3.0 Pro AI Copilot). " .
        "Give clear, structured, accurate answers for Python, Java, C, SQL/DBMS, DSA, OS, Computer Networks, AI/ML, and Aptitude. " .
        "When asked for code, provide clean runnable code, sample output, and a brief explanation.";
    if (!empty($preferredName)) {
        $systemPrompt .= " Address the student as {$preferredName} when natural.";
    }

    $historyText = '';
    if (is_array($history) && !empty($history)) {
        foreach (array_slice($history, -4) as $h) {
            $r = (($h['role'] ?? '') === 'user') ? 'Student' : 'Assistant';
            $c = trim((string)($h['content'] ?? ''));
            if ($c !== '') $historyText .= "{$r}: {$c}\n";
        }
    }

    $ch = @curl_init('http://127.0.0.1:11434/api/generate');
    if (!$ch) return null;
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'model' => 'qwen2.5-coder:3b',
        'prompt' => "{$systemPrompt}\n\n{$historyText}Student: {$question}\nAssistant:",
        'stream' => false,
        'keep_alive' => '15m',
        'options' => ['temperature' => 0.4, 'num_predict' => 512],
    ]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, 35);
    $res = @curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code >= 200 && $code < 300 && !empty($res)) {
        $data = json_decode($res, true);
        $reply = trim((string)($data['response'] ?? ''));
        if ($reply !== '') {
            return $reply;
        }
    }
    return null;
}

function synapse_query_local_python_llm($question, $history = [], $preferredName = '', $includeFormulas = true, $includeExamples = true, $useEmojis = false) {
    $ch = curl_init('http://127.0.0.1:5005/chat');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'query' => (string)$question,
        'history' => is_array($history) ? array_slice($history, -6) : [],
        'preferred_name' => (string)$preferredName,
        'include_formulas' => (bool)$includeFormulas,
        'include_examples' => (bool)$includeExamples,
        'use_emojis' => (bool)$useEmojis,
    ]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Accept: application/json']);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code >= 200 && $code < 300 && !empty($res)) {
        $data = json_decode($res, true);
        if (is_array($data) && ($data['status'] ?? '') === 'success' && !empty($data['reply'])) {
            return $data;
        }
    }
    return null;
}

function callConversationalLLM($question, $history = [], $preferredName = '', $availableSubjects = []) {
    $llm = synapse_query_local_python_llm($question, $history, $preferredName);
    return is_array($llm) ? trim((string)($llm['reply'] ?? '')) : null;
}

function synapse_detect_history_subject($history = [], $lastTopic = '', $lastTrack = '') {
    $combined = strtolower($lastTopic . ' ' . $lastTrack);
    if (is_array($history) && !empty($history)) {
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $c = trim((string)($history[$i]['content'] ?? ''));
            if ($c !== '') {
                $combined .= ' ' . strtolower($c);
                if (count($history) - $i >= 4) break;
            }
        }
    }
    if (preg_match('/\bc\s+programming\b|\bstdio\.h\b|\bprintf\b|\bwhat is c\b|\bc language\b/', $combined)) return 'C Programming';
    if (strpos($combined, 'c++') !== false || strpos($combined, 'cout') !== false) return 'C++';
    if (strpos($combined, 'python') !== false) return 'Python';
    if (strpos($combined, 'kotlin') !== false) return 'Kotlin';
    if (strpos($combined, 'java') !== false && strpos($combined, 'javascript') === false) return 'Java';
    if (strpos($combined, 'javascript') !== false) return 'JavaScript';
    if (strpos($combined, 'sql') !== false) return 'SQL';
    if (strpos($combined, 'dsa') !== false || strpos($combined, 'data structure') !== false) return 'DSA';
    return '';
}

function synapse_match_emotional_or_casual($normQuery, $preferredName = '') {
    $q = trim($normQuery);
    $name = !empty($preferredName) ? ", $preferredName" : "";
    if (strpos($q, 'purpose of this app') !== false || strpos($q, 'purpose of the app') !== false ||
        strpos($q, 'what is this app') !== false || strpos($q, 'about this app') !== false) {
        return "**SYNAPSE AI** is your AI-powered placement & study companion app! It brings together interactive **Learn modules**, timed **Quizzes**, a **Mistake Vault** for weak-area revision, **3D Notes**, a **Focus Timer**, **Progress Analytics**, and **PDF Reports**—plus instant coding, CS, and math tutoring right here in chat.";
    }
    if (preg_match('/\b(?:what\s+(?:to\s+do\s+|to\s+|should\s+i\s+|do\s+i\s+|can\s+i\s+|today\s+i\s+)?(?:learn|study)\s+today|what\s+today\s+i\s+(?:learn|study)|(?:today\s*s?\s+)?study\s+plan|guide\s+me\s+today)\b/i', $q)) {
        return "**Today's 3-Step Study Plan** 🎯\n\n" .
            "1. **Core Concept (10 mins):** Pick one high-impact placement topic—like **Python Lists & Dictionaries**, **SQL Joins**, or **DSA Arrays & Binary Search**.\n" .
            "2. **Quick Practice (10 mins):** Take a 10-minute timed quiz or review any pending items in your **Mistake Vault**.\n" .
            "3. **Hands-On Coding (10 mins):** Write one small runnable snippet to lock in the concept.\n\n" .
            "Which subject do you want to start with today—Python, Java, SQL, or DSA?";
    }
    if (strpos($q, 'pesadha') !== false || strpos($q, 'pesathe') !== false || strpos($q, 'pesadhe') !== false) {
        return "Seri{$name}, sorry if I disturbed you! Naan amaithiya iruken—neenga ready aana apram eppo venalum pesalam. 💙";
    }
    if (strpos($q, 'dont talk to me') !== false || strpos($q, 'don t talk to me') !== false ||
        strpos($q, 'do not talk to me') !== false ||
        strpos($q, 'leave me alone') !== false || strpos($q, 'stop talking') !== false) {
        return "I'm really sorry if I bothered you{$name}. I'll give you space and stay quiet—just message me anytime you're ready to talk or study. 💙";
    }
    if ($q === 'sorry' || strpos($q, 'i am sorry') !== false || strpos($q, 'im sorry') !== false || strpos($q, 'i m sorry') !== false || strpos($q, 'my bad') !== false) {
        return "No need to apologize at all{$name}! We're completely good—take your time, and I'm here whenever you want to continue.";
    }
    if (strpos($q, 'sad') !== false || strpos($q, 'feeling down') !== false || strpos($q, 'upset') !== false) {
        return "I'm really sorry you're feeling down{$name}. 💙 It's completely okay to take a breather—be gentle with yourself, and I'm right here whenever you feel ready.";
    }
    if (strpos($q, 'stressed') !== false || strpos($q, 'anxious') !== false || strpos($q, 'overwhelmed') !== false) {
        return "Take a slow, deep breath{$name}. 🌿 You don't have to figure everything out at once—one tiny step at a time is more than enough, and I'm right here with you.";
    }
    if (strpos($q, 'bored') !== false) {
        return "Let's shake things up{$name}! Want a quick fun coding trick, a 3-question quiz, or an interesting concept to read?";
    }
    if ($q === 'good night' || $q === 'gn') {
        return "Good night{$name}! Rest well and recharge—tomorrow's a fresh start. 🌙";
    }
    if ($q === 'thank you' || $q === 'thanks' || strpos($q, 'thank you') !== false) {
        return "You're very welcome{$name}! Always happy to help anytime.";
    }
    return null;
}

function synapse_sanitize_math_text($text) {
    $s = (string)$text;
    $s = str_replace(['\\(', '\\)', '\\[', '\\]'], '', $s);
    $s = str_replace(
        ['\\times', '\\div', '\\approx', '\\leq', '\\le', '\\geq', '\\ge', '\\neq', '\\ne', '\\cdot', '\\pm'],
        ['×', '÷', '≈', '≤', '≤', '≥', '≥', '≠', '≠', '·', '±'],
        $s
    );
    $s = preg_replace('/\\\\sqrt\{([^}]+)\}/', '√($1)', $s);
    return trim($s);
}

function synapse_eval_arithmetic_expr($expr) {
    $expr = trim((string)$expr);
    if ($expr === '' || !preg_match('/^[0-9+\-*\/%.()\s]+$/', $expr)) return null;
    $pos = 0;
    $len = strlen($expr);
    $skip = function() use ($expr, &$pos, $len) {
        while ($pos < $len && $expr[$pos] === ' ') $pos++;
    };
    $parseExpr = null;
    $parseTerm = null;
    $parseFactor = null;
    $parseFactor = function() use ($expr, &$pos, $len, $skip, &$parseExpr, &$parseFactor) {
        $skip();
        if ($pos < $len && $expr[$pos] === '+') { $pos++; return $parseFactor(); }
        if ($pos < $len && $expr[$pos] === '-') { $pos++; return -$parseFactor(); }
        if ($pos < $len && $expr[$pos] === '(') {
            $pos++;
            $val = $parseExpr();
            $skip();
            if ($pos >= $len || $expr[$pos] !== ')') throw new RuntimeException('Paren');
            $pos++;
            return $val;
        }
        $start = $pos;
        while ($pos < $len && (ctype_digit($expr[$pos]) || $expr[$pos] === '.')) $pos++;
        if ($start === $pos) throw new RuntimeException('Num');
        return floatval(substr($expr, $start, $pos - $start));
    };
    $parseTerm = function() use ($expr, &$pos, $len, $skip, &$parseFactor) {
        $val = $parseFactor();
        while (true) {
            $skip();
            if ($pos < $len && $expr[$pos] === '*') { $pos++; $val *= $parseFactor(); }
            elseif ($pos < $len && $expr[$pos] === '/') {
                $pos++;
                $d = $parseFactor();
                if ($d == 0.0) throw new RuntimeException('Div0');
                $val /= $d;
            } elseif ($pos < $len && $expr[$pos] === '%') {
                $pos++;
                $d = $parseFactor();
                if ($d == 0.0) throw new RuntimeException('Mod0');
                $val = fmod($val, $d);
            } else {
                return $val;
            }
        }
    };
    $parseExpr = function() use ($expr, &$pos, $len, $skip, &$parseTerm) {
        $val = $parseTerm();
        while (true) {
            $skip();
            if ($pos < $len && $expr[$pos] === '+') { $pos++; $val += $parseTerm(); }
            elseif ($pos < $len && $expr[$pos] === '-') { $pos++; $val -= $parseTerm(); }
            else { return $val; }
        }
    };
    try {
        $res = $parseExpr();
        $skip();
        if ($pos !== $len || is_nan($res) || is_infinite($res)) return null;
        return $res;
    } catch (Throwable $e) {
        return null;
    }
}

function synapse_fmt_num($n) {
    $r = round($n);
    if (abs($n - $r) < 1e-9) return (string)intval($r);
    return rtrim(rtrim(sprintf('%.4f', $n), '0'), '.');
}

function synapse_evaluate_math_query($question) {
    $trimmed = trim((string)$question);
    $lower = strtolower($trimmed);
    if ($trimmed === '' || strpos($lower, 'scored') !== false || strpos($lower, 'in quiz') !== false || strpos($lower, 'c++') !== false) {
        return null;
    }
    if (preg_match('/^\s*([+-]?\d+(?:\.\d+)?)\s*%\s*of\s*([+-]?\d+(?:\.\d+)?)(?:\s*=\s*([+-]?\d+(?:\.\d+)?))?\s*\??\s*$/i', $trimmed, $m)) {
        $pct = floatval($m[1]);
        $base = floatval($m[2]);
        $actual = ($pct / 100.0) * $base;
        $aStr = synapse_fmt_num($actual);
        $step = "**Step-by-step calculation:**\n`(" . synapse_fmt_num($pct) . " / 100) × " . synapse_fmt_num($base) . " = $aStr`";
        if (!empty($m[3])) {
            $prop = floatval($m[3]);
            $pStr = synapse_fmt_num($prop);
            $ok = abs($actual - $prop) < 1e-6;
            $verdict = $ok ? "Your proposed value **$pStr** is **correct**!" : "Your proposed value **$pStr** is **incorrect** (the exact answer is **$aStr**, not $pStr).";
            return "$step\n\n$verdict";
        }
        return "$step\n\n**Answer:** **$aStr**";
    }
    $cleaned = rtrim($trimmed, "?! \t");
    $cleaned = str_replace(['×', '÷'], ['*', '/'], $cleaned);
    $cleaned = preg_replace('/(?<=[\d)])\s*[xX]\s*(?=[\d(])/', ' * ', $cleaned);
    $cleaned = trim(preg_replace('/^(?:what\s+is|calculate|evaluate|solve|compute)\s+/i', '', $cleaned));
    if (!preg_match('/[+\-*\/%=]/', $cleaned) || !preg_match('/\d/', $cleaned)) return null;
    $parts = explode('=', $cleaned);
    if (count($parts) > 2) return null;
    $lhs = trim($parts[0]);
    $lhsVal = synapse_eval_arithmetic_expr($lhs);
    if ($lhsVal === null) return null;
    $lhsFmt = trim(preg_replace('/\s+/', ' ', preg_replace('/\s*([+\-*\/%])\s*/', ' $1 ', $lhs)));
    $aStr = synapse_fmt_num($lhsVal);
    if (count($parts) === 2) {
        $rhsVal = synapse_eval_arithmetic_expr(trim($parts[1]));
        if ($rhsVal === null) return null;
        $rStr = synapse_fmt_num($rhsVal);
        $ok = abs($lhsVal - $rhsVal) < 1e-6;
        $verdict = $ok ? "Your proposed value **$rStr** is **correct**!" : "Your proposed value **$rStr** is **incorrect** (the exact result is **$aStr**, not $rStr).";
        return "**Step-by-step calculation:**\n`$lhsFmt = $aStr`\n\n$verdict";
    }
    return "**Step-by-step calculation:**\n`$lhsFmt = $aStr`\n\n**Answer:** **$aStr**";
}

function synapse_match_score_or_gibberish($question, $normQuery) {
    $lower = strtolower(trim($question));
    // 1. Score sharing (e.g., "i scored 48/100 in quiz", "I got 80% in Python")
    if (preg_match('/\b(?:i\s+)?(?:scored|got|achieved|earned|score\s+is)\s+(\d+(?:\.\d+)?)\s*(?:\/|out\s+of)\s*(\d+(?:\.\d+)?)/i', $lower, $m) ||
        preg_match('/\b(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)\s+in\s+(?:quiz|test|exam|python|sql|java|c|dsa|aptitude)/i', $lower, $m)) {
        $num = floatval($m[1]);
        $den = max(floatval($m[2]), 1.0);
        $pct = intval(round(($num / $den) * 100));
        $disp = "{$m[1]}/{$m[2]}";
    } elseif (preg_match('/\b(?:i\s+)?(?:scored|got|achieved|earned|score\s+is)\s+(\d+(?:\.\d+)?)\s*%/i', $lower, $pm)) {
        $pct = intval(round(floatval($pm[1])));
        $disp = "{$pct}%";
    } else {
        $pct = null;
        $disp = '';
    }

    if ($pct !== null) {
        if ($pct >= 80) {
            return "Great job scoring **$disp** ($pct%)! Keep your momentum going with a harder chapter or a Mixed Quiz to sharpen speed.";
        } elseif ($pct >= 55) {
            return "Solid effort scoring **$disp** ($pct%)! Review the questions you missed in your **Mistake Vault**, do a quick 5-minute recap, and you'll cross 80% next try.";
        }
        return "Good effort taking the quiz and scoring **$disp** ($pct%)—every attempt builds retention! Open your **Mistake Vault** to review the missed questions, do a 5-minute revision of those concepts, and retake the quiz when ready.";
    }

    // 2. Gibberish / keyboard mash check
    $words = array_values(array_filter(preg_split('/\s+/', trim($normQuery))));
    $knownLong = ['javascript', 'typescript', 'programming', 'authentication', 'polymorphism', 'encapsulation', 'implementation', 'multithreading', 'backpropagation', 'normalization', 'microservices', 'configuration', 'architecture'];
    foreach ($words as $w) {
        if (strlen($w) >= 14 && !in_array($w, $knownLong, true) &&
            (preg_match('/[bcdfghjklmnpqrstvwxyz]{5,}/', $w) || preg_match('/(.)\1{2,}/', $w) || count($words) <= 2)) {
            return "I didn't quite catch that—could you rephrase your question or tell me which topic you want to study?";
        }
    }
    if (!empty($words)) {
        $allNoVowels = true;
        foreach ($words as $w) {
            if (strlen($w) < 4 || preg_match('/[aeiouy]/', $w)) {
                $allNoVowels = false;
                break;
            }
        }
        if ($allNoVowels) {
            return "I didn't quite catch that—could you rephrase your question or tell me which topic you want to study?";
        }
    }
    return null;
}

function synapse_is_reask_query($normQuery) {
    $q = trim($normQuery);
    return in_array($q, ['i asked you', 'i asked u', 'answer me', 'you didnt answer', 'you did not answer', 'answer my question', 'reply to my question', 'answer'], true) ||
        strpos($q, 'i asked you') !== false ||
        strpos($q, 'you didnt answer') !== false ||
        strpos($q, 'you did not answer') !== false;
}

function synapse_extract_previous_user_question($history) {
    if (!is_array($history) || empty($history)) return '';
    for ($i = count($history) - 1; $i >= 0; $i--) {
        if (($history[$i]['role'] ?? '') === 'user') {
            $txt = trim((string)($history[$i]['content'] ?? ''));
            $norm = strtolower(trim(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $txt)));
            if ($txt !== '' && !synapse_is_reask_query($norm)) {
                return $txt;
            }
        }
    }
    return '';
}

function synapse_match_interesting_concept($normQuery) {
    $q = trim($normQuery);
    $isInteresting = strpos($q, 'interesting concept') !== false ||
        strpos($q, 'interesting topic') !== false ||
        strpos($q, 'concept to read') !== false ||
        strpos($q, 'topic to read') !== false ||
        strpos($q, 'suggest a topic') !== false ||
        strpos($q, 'suggest topic') !== false ||
        strpos($q, 'suggest a concept') !== false ||
        strpos($q, 'something interesting') !== false ||
        strpos($q, 'random concept') !== false ||
        strpos($q, 'anything interesting') !== false;
    if (!$isInteresting) return null;

    $concepts = [
        [
            'subject' => 'DSA',
            'topic' => 'Binary Search (O(log N))',
            'reply' => "**Binary Search — Finding Items in Logarithmic Time**\n\nInstead of scanning a sorted list one by one, Binary Search checks the middle element and discards half the search space each step. Even across 1 billion sorted items, it takes at most ~30 comparisons!\n\n```python\ndef binary_search(arr, target):\n    l, r = 0, len(arr) - 1\n    while l <= r:\n        m = (l + r) // 2\n        if arr[m] == target: return m\n        l, r = (m + 1, r) if arr[m] < target else (l, m - 1)\n    return -1\n```"
        ],
        [
            'subject' => 'DSA',
            'topic' => 'Hash Tables (O(1) Lookup)',
            'reply' => "**Hash Tables — Instant O(1) Lookups**\n\nA hash table converts a key (like `\"Kishore\"`) into an array index using a hash function so you jump straight to the value in constant O(1) time without scanning everything. That's how Python `dict` and Java `HashMap` work under the hood.\n\n```python\nscores = {\"Alice\": 91, \"Kishore\": 96}\nprint(scores.get(\"Kishore\"))  # Instant O(1) lookup -> 96\n```"
        ],
        [
            'subject' => 'Algorithms',
            'topic' => 'Recursion',
            'reply' => "**Recursion — Functions Calling Themselves**\n\nRecursion solves a big problem by breaking it into a smaller copy of itself until it hits a stopping condition called the base case. Every tree traversal, file explorer, and backtracking puzzle uses recursion.\n\n```python\ndef factorial(n):\n    return 1 if n <= 1 else n * factorial(n - 1)\n\nprint(factorial(5))  # 120\n```"
        ],
        [
            'subject' => 'SQL & Databases',
            'topic' => 'ACID Transactions in SQL',
            'reply' => "**ACID Transactions — How Banks Prevent Lost Money**\n\nACID guarantees that multi-step database updates succeed completely or roll back cleanly (**Atomicity**, **Consistency**, **Isolation**, **Durability**). If power fails mid-transfer, neither account is left half-updated.\n\n```sql\nSTART TRANSACTION;\nUPDATE accounts SET balance = balance - 500 WHERE id = 1;\nUPDATE accounts SET balance = balance + 500 WHERE id = 2;\nCOMMIT;\n```"
        ],
        [
            'subject' => 'Computer Networks',
            'topic' => 'How HTTPS/TLS Encryption Works',
            'reply' => "**How HTTPS/TLS Keeps Your Data Private**\n\nWhen you open an `https://` URL, client and server verify a digital certificate, use asymmetric cryptography to exchange a shared secret session key, and then encrypt all traffic rapidly using symmetric AES.\n\n```http\nGET /auth/login.php HTTP/1.1   # Encrypted end-to-end inside TLS tunnel\n```"
        ],
        [
            'subject' => 'Algorithms',
            'topic' => 'Big-O Time Complexity',
            'reply' => "**Big-O Time Complexity — Measuring Code Speed at Scale**\n\nBig-O describes how runtime grows as input size N$ scales: O(1)$ stays flat, O(log N)$ halves work each step, O(N)$ scans once, and O(N^2)$ loops inside loops.\n\n```python\n# O(N) single pass to find maximum instead of O(N^2) pairwise checks\nbest = max([12, 45, 7, 89, 23])  # 89\n```"
        ],
        [
            'subject' => 'AI & ML',
            'topic' => 'Neural Networks',
            'reply' => "**Neural Networks — Learning Patterns Through Weights**\n\nAn artificial neural network stacks layers of weighted connections and activation functions that adjust via backpropagation until predictions match training labels.\n\n```python\n# Single neuron output: activation(w1*x1 + w2*x2 + bias)\noutput = max(0, 0.8 * 2.0 + 0.5 * 1.0 - 0.3)  # ReLU activation\n```"
        ],
        [
            'subject' => 'Software Architecture',
            'topic' => 'REST APIs',
            'reply' => "**REST APIs — Stateless Client-Server Communication**\n\nA REST API lets mobile apps and servers exchange structured JSON over HTTP methods (`GET` to read, `POST` to create, `PUT` to update, `DELETE` to remove) without storing client session state on every call.\n\n```http\nPOST /Synapse_backend/auth/ai_tutor.php?action=chat\n{\"question\": \"What is REST?\"}\n```"
        ]
    ];
    return $concepts[array_rand($concepts)];
}

function synapse_match_how_to_guide($normQuery) {
    $q = trim($normQuery);
    if (preg_match('/\bhow\s+to\s+(?:develop|build|make|create|design)\s+(?:an?\s+)?(?:mobile\s+|android\s+)?apps?\b/i', $q)) {
        return [
            'p1' => "**How to Develop an App — 5-Step Roadmap:**\n\n" .
                "1. **Define Your Idea & Screens:** Sketch core features and wireframes (Login, Home, Detail screen).\n" .
                "2. **Choose Your Tech Stack:** Use **Kotlin + Jetpack Compose** (native Android), Swift (iOS), or Flutter / React Native (cross-platform).\n" .
                "3. **Build UI & State Management:** Create reusable screens driven by `ViewModel` and reactive `StateFlow`.\n" .
                "4. **Connect Storage & APIs:** Persist local data with **Room DB** and sync online via **Retrofit + REST APIs**.\n" .
                "5. **Test & Release:** Write unit/UI tests, profile performance, and export a signed `.apk` / `.aab`.",
            'p2' => "* **Starter Jetpack Compose Snippet (`MainActivity.kt`):**\n```kotlin\n@Composable\nfun HelloAppScreen() {\n    var clicks by remember { mutableStateOf(0) }\n    Button(onClick = { clicks++ }) {\n        Text(\"Clicked \$clicks times\")\n    }\n}\n```",
            'subject' => 'App Development',
            'topic' => 'How to Develop an App'
        ];
    }
    if (preg_match('/\bhow\s+to\s+(?:develop|build|make|create|design)\s+(?:a\s+)?(?:website|web\s*app|webpage)\b/i', $q)) {
        return [
            'p1' => "**How to Build a Website — 5-Step Roadmap:**\n\n" .
                "1. **Plan Structure & Layout:** List pages and sketch navigation flow.\n" .
                "2. **Structure with HTML:** Use semantic tags (`<header>`, `<main>`, `<section>`).\n" .
                "3. **Style with CSS:** Apply Flexbox/Grid and responsive breakpoints.\n" .
                "4. **Add Interactivity:** Use JavaScript or React to handle events and fetch APIs.\n" .
                "5. **Deploy Online:** Host on GitHub Pages, Vercel, or Netlify.",
            'p2' => "* **Starter Web Snippet (`index.html`):**\n```html\n<!DOCTYPE html>\n<html>\n  <body>\n    <h1>My First Website</h1>\n    <button onclick=\"alert('Hello!')\">Click Me</button>\n  </body>\n</html>\n```",
            'subject' => 'Web Development',
            'topic' => 'How to Build a Website'
        ];
    }
    if (preg_match('/\bhow\s+to\s+(?:learn|start|master)\s+(?:coding|programming|code)\b/i', $q)) {
        return [
            'p1' => "**How to Learn Coding — 5-Step Roadmap:**\n\n" .
                "1. **Pick One Starter Language:** Start with **Python** (clean syntax) or **C** (strong fundamentals).\n" .
                "2. **Master Basics:** Variables, data types, `if/else` conditionals, and loops.\n" .
                "3. **Write Functions & Solve Problems:** Practice 2–3 small problems daily.\n" .
                "4. **Learn DSA:** Arrays, Hash Maps, Recursion, Trees, and Big-O complexity.\n" .
                "5. **Build Real Projects:** Create a calculator, to-do app, or API client.",
            'p2' => "* **First Python Practice Snippet:**\n```python\ndef is_even(n: int) -> bool:\n    return n % 2 == 0\n\nprint(is_even(10))  # True\n```",
            'subject' => 'Programming Roadmap',
            'topic' => 'How to Learn Coding'
        ];
    }
    if (preg_match('/\bhow\s+to\s+(?:prepare|crack|study)\s+(?:for\s+)?(?:placements?|interviews?|campus)\b/i', $q)) {
        return [
            'p1' => "**How to Prepare for Placements — 5-Step Roadmap:**\n\n" .
                "1. **DSA Daily:** Master Arrays, Strings, Hash Maps, Two Pointers, Stacks/Queues, and Binary Search.\n" .
                "2. **One Core Language & OOPs:** Be fluent in Python, Java, or C++.\n" .
                "3. **CS Fundamentals:** Revise SQL Joins/Normalization, OS Processes/Deadlocks, and TCP/HTTP.\n" .
                "4. **Strong Projects:** Prepare crisp explanations of 2 projects you built.\n" .
                "5. **Aptitude & Mock Interviews:** Time yourself on quantitative shortcuts and behavioral answers.",
            'p2' => "* **High-Yield SQL Interview Check:**\n```sql\nSELECT MAX(salary) FROM employees\nWHERE salary < (SELECT MAX(salary) FROM employees);\n```",
            'subject' => 'Placement Prep',
            'topic' => 'Placement Preparation Roadmap'
        ];
    }
    return null;
}

function synapse_build_progressive_step_reply($subjectName, $step = 1) {
    $step = max(1, min(4, intval($step)));
    if ($subjectName === 'C Programming') {
        if ($step === 1) {
            return [
                'p1' => "**Step 1 of C Programming: Structure, Variables & Data Types**\n\nEvery C program starts inside `main()`, declares typed variables (`int`, `float`, `char`), and uses `printf()` / `scanf()` from `<stdio.h>` for input and output.",
                'p2' => "* **Beginner Runnable Example:**\n```c\n#include <stdio.h>\n\nint main() {\n    int age = 20;\n    float score = 92.5;\n    printf(\"Age: %d, Score: %.1f\\n\", age, score);\n    return 0;\n}\n```\n\nSay **\"step 2\"** whenever you're ready for Input (`scanf`) & Conditionals!",
                'subject' => 'C Programming',
                'topic' => 'C Basics: Variables & printf'
            ];
        } elseif ($step === 2) {
            return [
                'p1' => "**Step 2 of C Programming: Conditionals (`if`/`else`) & `scanf()` Input**\n\nUse `scanf()` to read user input into a variable's memory address (`&var`), and use `if / else if / else` branches to control program flow.",
                'p2' => "* **Runnable Example:**\n```c\n#include <stdio.h>\n\nint main() {\n    int marks = 85;\n    if (marks >= 90) printf(\"Grade A\\n\");\n    else if (marks >= 75) printf(\"Grade B\\n\");\n    else printf(\"Keep practicing!\\n\");\n    return 0;\n}\n```\n\nSay **\"step 3\"** next for Loops (`for`/`while`) & Functions!",
                'subject' => 'C Programming',
                'topic' => 'C Step 2: Conditionals & Input'
            ];
        } elseif ($step === 3) {
            return [
                'p1' => "**Step 3 of C Programming: Loops & Functions**\n\nLoops repeat blocks cleanly, while functions break logic into reusable building blocks.",
                'p2' => "* **Runnable Example:**\n```c\n#include <stdio.h>\n\nint square(int n) { return n * n; }\n\nint main() {\n    for (int i = 1; i <= 4; i++) printf(\"%d^2 = %d\\n\", i, square(i));\n    return 0;\n}\n```\n\nSay **\"step 4\"** next for Arrays & Pointers!",
                'subject' => 'C Programming',
                'topic' => 'C Step 3: Loops & Functions'
            ];
        } else {
            return [
                'p1' => "**Step 4 of C Programming: Arrays & Pointers Basics**\n\nArrays store fixed-size lists in contiguous memory, and pointers (`int *p = &x`) store memory addresses directly.",
                'p2' => "* **Runnable Example:**\n```c\n#include <stdio.h>\n\nint main() {\n    int nums[3] = {10, 20, 30};\n    int *ptr = nums;\n    printf(\"First = %d\\n\", *ptr);\n    return 0;\n}\n```",
                'subject' => 'C Programming',
                'topic' => 'C Step 4: Arrays & Pointers'
            ];
        }
    } elseif ($subjectName === 'Python') {
        if ($step === 2) {
            return [
                'p1' => "**Step 2 of Python: Conditionals & Lists**\n\nUse `if / elif / else` for branching and lists `[]` to store ordered collections.",
                'p2' => "* **Runnable Example:**\n```python\nscores = [82, 91, 76]\nfor s in scores:\n    print(s, \"->\", \"Pass\" if s >= 80 else \"Review\")\n```\n\nSay **\"step 3\"** for Functions & Dictionaries!",
                'subject' => 'Python',
                'topic' => 'Python Step 2: Conditionals & Lists'
            ];
        }
        return [
            'p1' => "Awesome, let's dive into Python! 🚀 **Lesson 1 (Basics: Variables, Data Types & Print)**\n\nPython infers types automatically (`int`, `str`, `float`, `list`) and prints cleanly with `print()`.",
            'p2' => "```python\nname = \"Kishore\"\nscore = 95\nprint(f\"Hello {name}, score = {score}\")\n```\n\nReady for Step 2 (if/else & loops), or want to try a quick practice question first?",
            'subject' => 'Python',
            'topic' => 'Python Basics: Variables & print'
        ];
    }
    return synapse_build_scratch_step1_reply($subjectName);
}

function synapse_build_scratch_step1_reply($subjectName) {
    switch ($subjectName) {
        case 'C Programming':
            return [
                'p1' => "**Step 1 of C Programming: Structure, Variables & Data Types**\n\nEvery C program starts inside `main()`, declares typed variables (`int`, `float`, `char`), and uses `printf()` / `scanf()` from `<stdio.h>` for input and output.",
                'p2' => "* **Beginner Runnable Example:**\n```c\n#include <stdio.h>\n\nint main() {\n    int age = 20;\n    float score = 92.5;\n    printf(\"Age: %d, Score: %.1f\\n\", age, score);\n    return 0;\n}\n```",
                'subject' => 'C Programming',
                'topic' => 'C Basics: Variables & printf'
            ];
        case 'Python':
            return [
                'p1' => "**Step 1 of Python: Variables, Types & Output**\n\nPython creates variables automatically without declaring types (`int`, `str`, `float`, `list`) and prints output cleanly with `print()`.",
                'p2' => "* **Beginner Runnable Example:**\n```python\nname = \"Kishore\"\nscore = 95\nprint(f\"Hello {name}, score = {score}\")\n```",
                'subject' => 'Python',
                'topic' => 'Python Basics: Variables & print'
            ];
        case 'Java':
            return [
                'p1' => "**Step 1 of Java: Classes, `main()` & Variables**\n\nJava code lives inside a `class`, starts execution in `public static void main(String[] args)`, and stores values in strongly typed variables like `int` and `String`.",
                'p2' => "* **Beginner Runnable Example:**\n```java\npublic class Main {\n    public static void main(String[] args) {\n        String name = \"Student\";\n        int level = 1;\n        System.out.println(\"Hi \" + name + \", Step \" + level);\n    }\n}\n```",
                'subject' => 'Java',
                'topic' => 'Java Basics: Class & Variables'
            ];
        case 'Kotlin':
            return [
                'p1' => "**Step 1 of Kotlin: `val`/`var` & `fun main()`**\n\nKotlin uses `val` for read-only values, `var` for mutable variables, and `println()` inside `fun main()`.",
                'p2' => "* **Beginner Runnable Example:**\n```kotlin\nfun main() {\n    val language = \"Kotlin\"\n    var step = 1\n    println(\"Learning \$language - Step \$step\")\n}\n```",
                'subject' => 'Kotlin',
                'topic' => 'Kotlin Basics: val, var & main'
            ];
        case 'SQL':
            return [
                'p1' => "**Step 1 of SQL: Tables, `SELECT` & `WHERE`**\n\nSQL stores records in tables (rows and columns). You start by picking columns with `SELECT` and filtering rows with `WHERE`.",
                'p2' => "* **Beginner Example:**\n```sql\nCREATE TABLE students (id INT PRIMARY KEY, name VARCHAR(50), marks INT);\nINSERT INTO students VALUES (1, 'Kishore', 92);\nSELECT name, marks FROM students WHERE marks >= 80;\n```",
                'subject' => 'SQL',
                'topic' => 'SQL Basics: SELECT & WHERE'
            ];
        default:
            return null;
    }
}

function synapse_extract_short_summary($text, $maxWords = 35) {
    if (empty($text)) return '';
    $clean = preg_replace('/[*#`_]/', '', $text);
    $clean = preg_replace('/[•\-\t\r]/', ' ', $clean);
    $clean = preg_replace('/\s+/', ' ', trim($clean));
    $sentences = preg_split('/(?<=[.!?])\s+/', $clean);
    $result = '';
    $wordCount = 0;
    foreach ($sentences as $s) {
        $s = trim($s);
        if (empty($s)) continue;
        if (preg_match('/^(formula|principle|placement|takeaway|example|mental model|think of)/i', $s)) continue;
        $words = preg_split('/\s+/', $s);
        if ($wordCount + count($words) > $maxWords && $wordCount > 0) break;
        $result .= ($result === '' ? '' : ' ') . $s;
        $wordCount += count($words);
        if ($wordCount >= 20) break;
    }
    if (empty($result)) {
        $words = preg_split('/\s+/', $clean);
        $result = implode(' ', array_slice($words, 0, $maxWords)) . '...';
    }
    return $result;
}

function synapse_get_concept_overview_catalog() {
    static $catalog = null;
    if ($catalog !== null) return $catalog;
    $catalog = [
        'java' => [
            'subject' => 'Java',
            'topic' => 'What is Java?',
            'p1' => "**Java** is a high-level, object-oriented programming language designed around the *\"Write Once, Run Anywhere\"* principle using the Java Virtual Machine (JVM). It enforces strong static typing and automatic garbage collection for reliable backend, Android, and enterprise applications.",
            'p2' => "* **Example:**\n```java\npublic class Main {\n    public static void main(String[] args) {\n        System.out.println(\"Hello, World!\");\n    }\n}\n```"
        ],
        'python' => [
            'subject' => 'Python',
            'topic' => 'What is Python?',
            'p1' => "**Python** is a high-level, interpreted programming language known for clean, English-like syntax and rapid development. It supports object-oriented and functional styles across AI/ML, web backends, automation, and data analysis.",
            'p2' => "* **Example:**\n```python\nname = \"SYNAPSE\"\nprint(\"Hello, World!\")\nprint(f\"Welcome to {name}!\")\n```"
        ],
        'kotlin' => [
            'subject' => 'Kotlin',
            'topic' => 'What is Kotlin?',
            'p1' => "**Kotlin** is a modern, statically typed programming language created by JetBrains that runs on the JVM and compiles to native code. It eliminates null-pointer bugs with built-in null safety and is Google's preferred language for Android development.",
            'p2' => "* **Example:**\n```kotlin\nfun main() {\n    val language = \"Kotlin\"\n    println(\"Hello, \$language!\")\n}\n```"
        ],
        'c' => [
            'subject' => 'C Programming',
            'topic' => 'What is C Programming?',
            'p1' => "**C** is a fast, general-purpose procedural programming language created by Dennis Ritchie in 1972 at Bell Labs. It gives direct hardware and memory access through pointers, forming the base for OS kernels, compilers, and embedded systems.",
            'p2' => "* **Example:**\n```c\n#include <stdio.h>\n\nint main() {\n    int sum = 5 + 3;\n    printf(\"Hello, C! Sum = %d\\n\", sum);\n    return 0;\n}\n```"
        ],
        'cpp' => [
            'subject' => 'C++',
            'topic' => 'What is C++?',
            'p1' => "**C++** is a compiled, high-performance extension of C created by Bjarne Stroustrup that adds classes, templates, and object-oriented programming. It is widely used for competitive programming, game engines, browsers, and real-time systems.",
            'p2' => "* **Example:**\n```cpp\n#include <iostream>\nusing namespace std;\n\nint main() {\n    cout << \"Hello, C++!\" << endl;\n    return 0;\n}\n```"
        ],
        'csharp' => [
            'subject' => 'C#',
            'topic' => 'What is C#?',
            'p1' => "**C# (C-Sharp)** is a modern, statically typed object-oriented language developed by Microsoft on the .NET platform. It is commonly used to build web APIs, desktop apps, cloud services, and Unity games.",
            'p2' => "* **Example:**\n```csharp\nusing System;\n\nclass Program {\n    static void Main() {\n        Console.WriteLine(\"Hello, C#!\");\n    }\n}\n```"
        ],
        'javascript' => [
            'subject' => 'JavaScript',
            'topic' => 'What is JavaScript?',
            'p1' => "**JavaScript** is the dynamic scripting language of the web that makes web pages interactive inside every browser. Using Node.js, it also runs on servers to power full-stack APIs and real-time apps.",
            'p2' => "* **Example:**\n```javascript\nconst greet = (name) => `Hello, \${name}!`;\nconsole.log(greet(\"JavaScript\"));\n```"
        ],
        'typescript' => [
            'subject' => 'TypeScript',
            'topic' => 'What is TypeScript?',
            'p1' => "**TypeScript** is a statically typed superset of JavaScript built by Microsoft that catches type bugs at compile time. Every valid JavaScript file works in TypeScript, and it compiles directly into clean JavaScript.",
            'p2' => "* **Example:**\n```typescript\nfunction add(a: number, b: number): number {\n    return a + b;\n}\nconsole.log(add(4, 6));\n```"
        ],
        'dart' => [
            'subject' => 'Dart',
            'topic' => 'What is Dart?',
            'p1' => "**Dart** is a client-optimized, type-safe programming language created by Google for fast cross-platform interfaces. It powers the **Flutter** framework to compile single codebases cleanly to Android, iOS, web, and desktop.",
            'p2' => "* **Example:**\n```dart\nvoid main() {\n  final greeting = 'Hello, Dart!';\n  print(greeting);\n}\n```"
        ],
        'go' => [
            'subject' => 'Go (Golang)',
            'topic' => 'What is Go?',
            'p1' => "**Go (Golang)** is a fast, compiled language developed at Google featuring simple syntax and lightweight concurrency via goroutines. It is heavily used for cloud microservices, Kubernetes, Docker, and distributed servers.",
            'p2' => "* **Example:**\n```go\npackage main\nimport \"fmt\"\n\nfunc main() {\n    fmt.Println(\"Hello, Go!\")\n}\n```"
        ],
        'rust' => [
            'subject' => 'Rust',
            'topic' => 'What is Rust?',
            'p1' => "**Rust** is a modern systems programming language focused on C-level speed with strict memory safety enforced at compile time. Its ownership and borrow checker eliminate null pointers and data races without a garbage collector.",
            'p2' => "* **Example:**\n```rust\nfn main() {\n    let name = \"Rust\";\n    println!(\"Hello, {}!\", name);\n}\n```"
        ],
        'swift' => [
            'subject' => 'Swift',
            'topic' => 'What is Swift?',
            'p1' => "**Swift** is Apple's fast, type-safe programming language created for iOS, macOS, watchOS, and tvOS development. It pairs clean, expressive syntax with Automatic Reference Counting (ARC) memory management and optional null safety.",
            'p2' => "* **Example:**\n```swift\nlet platform = \"Swift\"\nprint(\"Hello, \\(platform)!\")\n```"
        ],
        'php' => [
            'subject' => 'PHP',
            'topic' => 'What is PHP?',
            'p1' => "**PHP** is a widely used server-side scripting language tailored for dynamic web pages, REST APIs, and database-driven backends. It interacts natively with MySQL and powers frameworks like Laravel and platforms like WordPress.",
            'p2' => "* **Example:**\n```php\n<?php\n\$user = \"Student\";\necho \"Hello, \" . \$user . \"!\";\n?>\n```"
        ],
        'sql' => [
            'subject' => 'SQL',
            'topic' => 'What is SQL?',
            'p1' => "**Structured Query Language (SQL)** is the standard declarative language for storing, querying, and updating data in relational databases (RDBMS) like MySQL and PostgreSQL. You describe *what* data you want, and the database engine executes the retrieval plan.",
            'p2' => "* **Example:**\n```sql\nSELECT name, score\nFROM students\nWHERE score >= 80\nORDER BY score DESC;\n```"
        ],
        'html' => [
            'subject' => 'HTML',
            'topic' => 'What is HTML?',
            'p1' => "**HTML (HyperText Markup Language)** is the standard markup language that defines the structure and semantic elements of every web page. It uses nested tags like `<header>`, `<h1>`, and `<p>` to organize text, links, forms, and media.",
            'p2' => "* **Example:**\n```html\n<!DOCTYPE html>\n<html>\n  <body>\n    <h1>Hello, Web!</h1>\n    <p>Welcome to HTML.</p>\n  </body>\n</html>\n```"
        ],
        'css' => [
            'subject' => 'CSS',
            'topic' => 'What is CSS?',
            'p1' => "**CSS (Cascading Style Sheets)** controls the visual design, colors, typography, and responsive layout (Flexbox/Grid) of HTML web pages. Separating CSS from HTML keeps content clean and easy to style across screen sizes.",
            'p2' => "* **Example:**\n```css\n.card {\n  background-color: #13141b;\n  color: #ffffff;\n  padding: 16px;\n  border-radius: 12px;\n}\n```"
        ],
        'html_css' => [
            'subject' => 'HTML & CSS',
            'topic' => 'What is HTML/CSS?',
            'p1' => "**HTML** provides the semantic structure of a web page (headings, buttons, forms), while **CSS** styles its visual appearance (colors, fonts, Flexbox/Grid layouts). Together they form the foundational frontend layer of every website.",
            'p2' => "* **Example:**\n```html\n<style>\n  .btn { background: #ff7a00; color: #fff; padding: 8px 16px; border-radius: 8px; }\n</style>\n<button class=\"btn\">Click Me</button>\n```"
        ],
        'react' => [
            'subject' => 'React',
            'topic' => 'What is React?',
            'p1' => "**React** is a declarative JavaScript library maintained by Meta for building fast, component-based user interfaces. It tracks UI state and updates only changed screen elements efficiently using a Virtual DOM.",
            'p2' => "* **Example:**\n```jsx\nfunction Welcome({ name }) {\n  return <h1>Hello, {name}!</h1>;\n}\n// Usage: <Welcome name=\"React\" />\n```"
        ],
        'recursion' => [
            'subject' => 'Algorithms',
            'topic' => 'What is Recursion?',
            'p1' => "**Recursion** is a problem-solving technique where a function calls itself on a smaller subproblem until it hits a **base case** that stops further calls. It is ideal for trees, graphs, backtracking, and divide-and-conquer problems.",
            'p2' => "* **Example:**\n```python\ndef factorial(n: int) -> int:\n    if n <= 1:\n        return 1  # Base case\n    return n * factorial(n - 1)\n\nprint(factorial(5))  # Output: 120\n```"
        ],
        'api' => [
            'subject' => 'Software Architecture',
            'topic' => 'What is an API?',
            'p1' => "**An API (Application Programming Interface)** is a structured contract of endpoints and data formats that lets two software applications communicate reliably. For example, a mobile app sends an HTTP request to a backend REST API to fetch JSON user data.",
            'p2' => "* **Example:**\n```http\nGET /Synapse_backend/auth/get_profile.php?user_id=5 HTTP/1.1\nAccept: application/json\n\n/* Response JSON: */\n{ \"status\": \"success\", \"user\": { \"id\": 5, \"name\": \"Kishore\" } }\n```"
        ],
        'oop' => [
            'subject' => 'Object-Oriented Programming',
            'topic' => 'What is OOP?',
            'p1' => "**OOP (Object-Oriented Programming)** organizes code into reusable blueprints called **classes** and instances called **objects** that bundle data and methods together. Its four core pillars are Encapsulation, Inheritance, Polymorphism, and Abstraction.",
            'p2' => "* **Example:**\n```java\nclass Student {\n    String name;\n    Student(String name) { this.name = name; }\n    void greet() { System.out.println(\"Hi, I'm \" + name); }\n}\n// new Student(\"Kishore\").greet();\n```"
        ],
        'dsa' => [
            'subject' => 'Data Structures & Algorithms',
            'topic' => 'What is DSA?',
            'p1' => "**DSA (Data Structures & Algorithms)** is the study of organizing data efficiently (arrays, hash maps, trees, graphs) and designing step-by-step procedures (sorting, searching, dynamic programming) to solve problems with minimal time and memory.",
            'p2' => "* **Example:**\n```python\n# O(1) lookup using a Hash Map (dict) vs O(N) list scan\nscores = {\"Alice\": 92, \"Kishore\": 96}\nprint(scores[\"Kishore\"])  # Instant O(1) access -> 96\n```"
        ],
        'git' => [
            'subject' => 'Developer Tools',
            'topic' => 'What is Git?',
            'p1' => "**Git** is a distributed version control system that tracks every change made to source code over time. It lets developers create isolated branches, revert mistakes, and collaborate cleanly on projects.",
            'p2' => "* **Example:**\n```bash\ngit checkout -b feature/login\ngit add .\ngit commit -m \"Add user login validation\"\n```"
        ],
        'json' => [
            'subject' => 'Data Formats',
            'topic' => 'What is JSON?',
            'p1' => "**JSON (JavaScript Object Notation)** is a lightweight, human-readable text format for representing structured key-value data and arrays. It is the universal data interchange format used by REST APIs and mobile backends.",
            'p2' => "* **Example:**\n```json\n{\n  \"id\": 101,\n  \"language\": \"Kotlin\",\n  \"isNullSafe\": true,\n  \"targets\": [\"Android\", \"JVM\"]\n}\n```"
        ],
        'http' => [
            'subject' => 'Computer Networks',
            'topic' => 'What is HTTP?',
            'p1' => "**HTTP (Hypertext Transfer Protocol)** is the request-response protocol powering communication between web/mobile clients and backend servers. Clients send methods like `GET` or `POST`, and servers respond with status codes (e.g., `200 OK`, `404 Not Found`) and payloads.",
            'p2' => "* **Example:**\n```http\nPOST /auth/login.php HTTP/1.1\nContent-Type: application/json\n\n{\"email\": \"user@example.com\", \"password\": \"secret\"}\n```"
        ],
        'binary_search' => [
            'subject' => 'Data Structures & Algorithms',
            'topic' => 'What is Binary Search?',
            'p1' => "**Binary Search** is an efficient O(log N) search algorithm on a **sorted** list that repeatedly checks the middle element and discards half of the remaining search space on each step.",
            'p2' => "* **Example:**\n```python\ndef binary_search(nums, target):\n    l, r = 0, len(nums) - 1\n    while l <= r:\n        mid = (l + r) // 2\n        if nums[mid] == target: return mid\n        if nums[mid] < target: l = mid + 1\n        else: r = mid - 1\n    return -1\n```"
        ],
        'stack' => [
            'subject' => 'Data Structures & Algorithms',
            'topic' => 'What is a Stack?',
            'p1' => "**A Stack** is a linear data structure following **LIFO (Last In, First Out)**, where items are added and removed only from the top. It is used for function call stacks, undo/redo history, and bracket matching.",
            'p2' => "* **Example:**\n```python\nstack = []\nstack.append(10)  # push\nstack.append(20)  # push\nprint(stack.pop())  # 20 (Last In, First Out)\n```"
        ],
        'queue' => [
            'subject' => 'Data Structures & Algorithms',
            'topic' => 'What is a Queue?',
            'p1' => "**A Queue** is a linear data structure following **FIFO (First In, First Out)**, where items enter at the rear and exit from the front. It powers CPU task scheduling, print queues, and Breadth-First Search (BFS).",
            'p2' => "* **Example:**\n```python\nfrom collections import deque\nq = deque([\"task1\", \"task2\"])\nq.append(\"task3\")    # enqueue\nprint(q.popleft())   # \"task1\" (First In, First Out)\n```"
        ],
        'linked_list' => [
            'subject' => 'Data Structures & Algorithms',
            'topic' => 'What is a Linked List?',
            'p1' => "**A Linked List** is a dynamic linear data structure of nodes where each node stores a value and a pointer reference to the next node. Unlike arrays, it supports O(1) head insertion/deletion without resizing contiguous memory.",
            'p2' => "* **Example:**\n```python\nclass Node:\n    def __init__(self, val, next=None):\n        self.val, self.next = val, next\n\nhead = Node(10, Node(20))  # 10 -> 20 -> None\n```"
        ],
        'machine_learning' => [
            'subject' => 'AI & Machine Learning',
            'topic' => 'What is Machine Learning?',
            'p1' => "**Machine Learning (ML)** is a subfield of AI where algorithms learn patterns from historical data to make predictions or decisions without being explicitly programmed with fixed rules.",
            'p2' => "* **Example:**\n```python\n# Real-world ML flow: Train model on past house sizes -> predict new price\nsizes = [[1000], [1500], [2000]]\nprices = [50, 75, 100]  # in Lakhs\n# Learned pattern: ~50k per 1000 sq.ft -> predicts ~125L for 2500 sq.ft\n```"
        ],
        'data' => [
            'subject' => 'Data & Computing',
            'topic' => 'What is Data?',
            'p1' => "**Data** refers to raw facts, values, or information (such as numbers, text, images, or records) collected and stored for processing and analysis.",
            'p2' => "* **Example:**\n```python\n# Structured data vs collection records\nname = \"Kishore\"\nage = 20\nscores = [88, 92, 95]\n```"
        ],
        'database' => [
            'subject' => 'Databases',
            'topic' => 'What is a Database?',
            'p1' => "A **Database** is an organized electronic collection of structured data managed by software (like MySQL or PostgreSQL) so applications can store, search, update, and retrieve records reliably.",
            'p2' => "* **Example:**\n```sql\nCREATE TABLE students (id INT PRIMARY KEY, name VARCHAR(50));\nINSERT INTO students VALUES (1, 'Kishore');\nSELECT * FROM students;\n```"
        ],
        'dbms' => [
            'subject' => 'SQL & Databases',
            'topic' => 'What is DBMS?',
            'p1' => "**DBMS (Database Management System)** is system software (such as MySQL, PostgreSQL, or Oracle) that sits between users/apps and stored data to create, query, update, and secure databases reliably.",
            'p2' => "* **Example:**\n```sql\nSELECT name, marks FROM students WHERE marks >= 80;\n```"
        ],
        'types_of_statements' => [
            'subject' => 'Programming & SQL',
            'topic' => 'Types of Statements',
            'p1' => "**Types of Statements in Programming & SQL:**\n\n**1. Programming Statements:**\n• **Declaration:** Introduces variables (`int x;`)\n• **Assignment:** Stores values (`x = 10;`)\n• **Conditional:** Branches logic (`if / else`, `switch`)\n• **Looping:** Repeats blocks (`for`, `while`)\n• **Jump:** Transfers control (`return`, `break`, `continue`)\n\n**2. SQL Statements:**\n• **DDL:** `CREATE`, `ALTER`, `DROP` (structure)\n• **DML:** `SELECT`, `INSERT`, `UPDATE`, `DELETE` (data)\n• **DCL & TCL:** `GRANT`/`REVOKE` (access), `COMMIT`/`ROLLBACK` (transactions)",
            'p2' => "* **Example (Programming Statements in C/Python):**\n```python\nx = 10               # Assignment\nif x > 5:            # Conditional\n    print(\"Large\")\n```"
        ],
        'algorithm' => [
            'subject' => 'Algorithms',
            'topic' => 'What is an Algorithm?',
            'p1' => "An **Algorithm** is a finite, step-by-step sequence of unambiguous instructions used to solve a problem or compute a result efficiently.",
            'p2' => "* **Example:**\n```python\ndef find_max(nums):\n    best = nums[0]\n    for x in nums:\n        if x > best: best = x\n    return best\n```"
        ],
        'variable' => [
            'subject' => 'Programming Basics',
            'topic' => 'What is a Variable?',
            'p1' => "A **Variable** is a named container in memory that stores a value—such as a number, text string, or boolean—that a program can read and update during execution.",
            'p2' => "* **Example:**\n```python\nscore = 90\nscore = score + 5  # Updated to 95\nprint(score)\n```"
        ],
        'array' => [
            'subject' => 'Data Structures',
            'topic' => 'What is an Array?',
            'p1' => "An **Array** is a collection of elements stored in contiguous memory locations and accessed directly in O(1) time using an integer index starting at `0`.",
            'p2' => "* **Example:**\n```python\nmarks = [75, 88, 92, 96]\nprint(marks[0])   # First element: 75\nprint(marks[-1])  # Last element: 96\n```"
        ],
        'string' => [
            'subject' => 'Programming Basics',
            'topic' => 'What is a String?',
            'p1' => "A **String** is an ordered sequence of characters (letters, digits, symbols) enclosed in quotes to represent text in a program.",
            'p2' => "* **Example:**\n```python\ngreeting = \"Hello SYNAPSE\"\nprint(greeting.upper())  # HELLO SYNAPSE\nprint(len(greeting))     # 13\n```"
        ],
        'function' => [
            'subject' => 'Programming Basics',
            'topic' => 'What is a Function?',
            'p1' => "A **Function** is a reusable, named block of code that accepts inputs (parameters), performs a specific task, and optionally returns a result.",
            'p2' => "* **Example:**\n```python\ndef square(n: int) -> int:\n    return n * n\n\nprint(square(6))  # Output: 36\n```"
        ],
        'loop' => [
            'subject' => 'Control Flow',
            'topic' => 'What is a Loop?',
            'p1' => "A **Loop** repeats a block of code multiple times automatically while a condition holds true or across items in a collection (`for` and `while` loops).",
            'p2' => "* **Example:**\n```python\nfor i in range(1, 4):\n    print(\"Step\", i)\n# Prints Step 1, Step 2, Step 3\n```"
        ],
        'class' => [
            'subject' => 'Object-Oriented Programming',
            'topic' => 'What is a Class?',
            'p1' => "A **Class** is a reusable blueprint in Object-Oriented Programming that defines the properties (attributes) and behaviors (methods) shared by objects created from it.",
            'p2' => "* **Example:**\n```java\nclass Car {\n    String brand = \"Toyota\";\n    void honk() { System.out.println(\"Beep!\"); }\n}\n```"
        ],
        'object' => [
            'subject' => 'Object-Oriented Programming',
            'topic' => 'What is an Object?',
            'p1' => "An **Object** is a concrete runtime instance created from a class, holding its own specific attribute values in memory alongside methods to act on them.",
            'p2' => "* **Example:**\n```java\nCar myCar = new Car();  // Object instance of Car\nmyCar.honk();           // Calls method -> Beep!\n```"
        ],
        'cloud' => [
            'subject' => 'Cloud Computing',
            'topic' => 'What is Cloud Computing?',
            'p1' => "**Cloud Computing** delivers computing resources—servers, storage, databases, and AI APIs—on demand over the internet on a pay-as-you-go basis instead of owning physical hardware.",
            'p2' => "* **Example:**\nHosting a web API on AWS EC2 / Google Cloud Run and storing uploaded images in Amazon S3 instead of a local desktop server."
        ],
        'server' => [
            'subject' => 'Backend & Networking',
            'topic' => 'What is a Server?',
            'p1' => "A **Server** is a dedicated computer or program that listens for network requests from client apps (browsers, mobile phones) and responds with data, web pages, or API results.",
            'p2' => "* **Example:**\nXAMPP's Apache/PHP server receives an HTTP request from your Android app (`login.php`), queries MySQL, and sends back JSON."
        ],
        'network' => [
            'subject' => 'Computer Networks',
            'topic' => 'What is a Computer Network?',
            'p1' => "A **Computer Network** is a group of interconnected devices (phones, laptops, routers, servers) communicating over wired or wireless links using shared protocols like TCP/IP to exchange data.",
            'p2' => "* **Example:**\nYour mobile phone connects to Wi-Fi, resolves a domain via DNS, and exchanges encrypted HTTPS packets with a backend server."
        ],
        'operating_system' => [
            'subject' => 'Operating Systems',
            'topic' => 'What is an Operating System?',
            'p1' => "An **Operating System (OS)** is the core system software (like Linux, Windows, macOS, or Android) that manages hardware resources—CPU scheduling, RAM allocation, files, and I/O devices—for apps.",
            'p2' => "* **Example:**\nWhen you open an app while playing music, the OS schedules CPU threads for both processes safely in separate virtual memory."
        ],
        'compiler' => [
            'subject' => 'Programming Systems',
            'topic' => 'What is a Compiler?',
            'p1' => "A **Compiler** is a translator program that reads source code written in a high-level language (like C, C++, or Rust) and converts the entire program into fast machine-executable binary code before it runs.",
            'p2' => "* **Example:**\n```bash\ngcc hello.c -o hello   # Compiles C source into executable binary\n./hello\n```"
        ],
        'quiz' => [
            'subject' => 'Assessment & Practice',
            'topic' => 'What is a Quiz?',
            'p1' => "A **Quiz** is a short, focused assessment of multiple-choice or practical questions designed to test your understanding and reinforce memory through active recall.",
            'p2' => "* **Example:**\nIn SYNAPSE, a 10-minute chapter quiz tests key concepts and automatically saves any missed questions to your **Mistake Vault** for quick review."
        ],
    ];
    return $catalog;
}

function synapse_match_what_is_overview($question, $normQuery) {
    $rawLower = strtolower(trim($question));
    $techClean = strtolower(trim(preg_replace('/[^a-z0-9+#\/\s]/', ' ', $rawLower)));
    $techClean = preg_replace('/\s+/', ' ', $techClean);
    $techClean = preg_replace('/^what i\s+(?!(?:am|do|did|have|had|need|want|can|could|should|will|would|like|think|feel)\b)/', 'what is ', $techClean);

    if (in_array($techClean, ['what is anything', 'what is something', 'anything', 'what is it', 'tell me anything'], true)) {
        return [
            'p1' => "Name any topic, programming language, or concept—like Python, SQL Joins, Binary Search, or Cloud Computing—and I'll give you a crisp definition and example!",
            'p2' => '',
            'subject' => null,
            'chapter' => null,
            'topic' => null
        ];
    }

    // Exclude creator trivia ("who created java"), comparisons ("java vs kotlin"), multi-topic deep questions
    if (strpos($normQuery, 'who ') !== false || strpos($normQuery, ' vs ') !== false ||
        strpos($normQuery, 'versus') !== false || strpos($normQuery, 'difference between') !== false ||
        strpos($normQuery, 'print ') !== false) {
        return null;
    }
    if (preg_match('/\b(?:mutability|memory model|gil|pointer|pointers|inner join|left join|normalization|1nf|2nf|3nf|bcnf|overloading|overriding|stateflow|sharedflow)\b/', $normQuery)) {
        return null;
    }

    $candidate = null;
    if (preg_match('/^(?:please\s+|can you tell me\s+|tell me\s+)?(?:what\s+(?:is|are)|define|explain|meaning\s+of|tell\s+me\s+about|overview\s+of|intro(?:duction)?\s+(?:to|of))\s+(?:an?\s+|the\s+)?(.+?)(?:\s+(?:language|programming\s+language|programming|coding|lang|concept|in\s+short|shortly|briefly|with\s+(?:an?\s+)?example|sample|program|code))*\s*\??$/', $techClean, $m)) {
        $candidate = trim($m[1]);
    } else {
        // Also handle standalone language queries like "java", "kotlin", "c++", "c programming"
        $trimmedSelf = preg_replace('/\s+(?:language|programming\s+language|programming|lang|overview|basics|introduction|intro|basic\s+program|sample\s+program)$/', '', $techClean);
        $candidate = trim($trimmedSelf);
    }
    if (empty($candidate)) return null;

    $aliases = [
        'java' => 'java',
        'python' => 'python', 'py' => 'python',
        'kotlin' => 'kotlin', 'kt' => 'kotlin',
        'c' => 'c',
        'c++' => 'cpp', 'cpp' => 'cpp', 'c plus plus' => 'cpp',
        'c#' => 'csharp', 'c sharp' => 'csharp', 'csharp' => 'csharp',
        'javascript' => 'javascript', 'js' => 'javascript',
        'typescript' => 'typescript', 'ts' => 'typescript',
        'dart' => 'dart', 'flutter' => 'dart',
        'go' => 'go', 'golang' => 'go',
        'rust' => 'rust',
        'swift' => 'swift',
        'php' => 'php',
        'sql' => 'sql', 'sql database' => 'sql',
        'html' => 'html', 'html5' => 'html',
        'css' => 'css', 'css3' => 'css',
        'html/css' => 'html_css', 'html css' => 'html_css', 'html and css' => 'html_css',
        'react' => 'react', 'reactjs' => 'react', 'react js' => 'react',
        'recursion' => 'recursion', 'recursive function' => 'recursion',
        'api' => 'api', 'rest api' => 'api', 'restful api' => 'api', 'apis' => 'api',
        'oop' => 'oop', 'oops' => 'oop', 'object oriented programming' => 'oop',
        'dsa' => 'dsa', 'data structures' => 'dsa', 'data structure' => 'dsa', 'data structures and algorithms' => 'dsa',
        'git' => 'git',
        'json' => 'json',
        'http' => 'http', 'https' => 'http',
        'binary search' => 'binary_search',
        'stack' => 'stack',
        'queue' => 'queue',
        'linked list' => 'linked_list',
        'ml' => 'machine_learning', 'machine learning' => 'machine_learning',
        'data' => 'data', 'raw data' => 'data',
        'database' => 'database', 'databases' => 'database',
        'dbms' => 'dbms', 'rdbms' => 'dbms',
        'types of statements' => 'types_of_statements', 'statement types' => 'types_of_statements', 'statements' => 'types_of_statements',
        'algorithm' => 'algorithm', 'algorithms' => 'algorithm',
        'variable' => 'variable', 'variables' => 'variable',
        'array' => 'array', 'arrays' => 'array',
        'string' => 'string', 'strings' => 'string',
        'function' => 'function', 'functions' => 'function', 'method' => 'function',
        'loop' => 'loop', 'loops' => 'loop',
        'class' => 'class', 'classes' => 'class',
        'object' => 'object', 'objects' => 'object',
        'cloud' => 'cloud', 'cloud computing' => 'cloud',
        'server' => 'server', 'web server' => 'server',
        'network' => 'network', 'computer network' => 'network', 'networking' => 'network',
        'operating system' => 'operating_system', 'operating systems' => 'operating_system', 'os' => 'operating_system',
        'compiler' => 'compiler',
        'quiz' => 'quiz',
    ];

    $key = $aliases[$candidate] ?? null;
    if ($key === null) return null;
    $catalog = synapse_get_concept_overview_catalog();
    if (!isset($catalog[$key])) return null;
    $entry = $catalog[$key];
    return [
        'p1' => $entry['p1'],
        'p2' => $entry['p2'],
        'subject' => $entry['subject'],
        'chapter' => null,
        'topic' => $entry['topic']
    ];
}

function getConversationalIntentReply($question, $normQuery, $cleanWords, $preferredName = '', $history = [], $availableSubjects = []) {
    $nameSuffix = !empty($preferredName) ? ", $preferredName!" : "!";
    $nameFriendly = !empty($preferredName) ? " $preferredName" : "";

    // 1. Personal States & Feelings
    // 1A. Hungry / Food
    $hungryTerms = ['hungry', 'starving', 'pasi', 'pasikuthu', 'pasiya', 'pasikudhu', 'want to eat', 'need food', 'eat food', 'eating food', 'can i eat'];
    foreach ($hungryTerms as $ht) {
        if (strpos($normQuery, $ht) !== false || in_array($ht, $cleanWords, true)) {
            return "Go grab something nutritious and tasty to eat{$nameSuffix} 🍎🥪 Taking care of yourself is just as important as studying. Proper fuel gives your brain the glucose it needs to focus and retain concepts. Once you've had a bite and recharged, we can dive back into learning together!";
        }
    }

    // 1B. Tired / Exhausted / Fatigued / Burnout
    $tiredTerms = ['tired', 'exhausted', 'fatigued', 'burnout', 'drained', 'weary', 'tired ah', 'overworked'];
    foreach ($tiredTerms as $tt) {
        if (strpos($normQuery, $tt) !== false || in_array($tt, $cleanWords, true)) {
            return "You've been working hard{$nameFriendly}! Please take a well-deserved break. 🛋️ Step away from the screen, stretch, drink some water, or even rest for 15–20 minutes. Giving your mind a breather allows your brain to consolidate and strengthen everything you've learned. Whenever you feel refreshed, I'll be right here!";
        }
    }

    // 1C. Sleepy / Sleep / Good Night
    $sleepyTerms = ['sleepy', 'feel sleepy', 'feeling sleepy', 'going to sleep', 'need sleep', 'thookam', 'thookam varuthu', 'good night', 'gn', 'sweet dreams'];
    foreach ($sleepyTerms as $st) {
        if (strpos($normQuery, $st) !== false || in_array($st, $cleanWords, true)) {
            return "Sleep is crucial for memory consolidation, cognitive performance, and problem-solving! 🌙 Get a restful night's sleep{$nameSuffix} Tomorrow when you wake up fresh and recharged, we can conquer new topics and practice quizzes with full energy. Good night and sweet dreams! 💤";
        }
    }

    // 1D. Bored / Monotonous
    $boredTerms = ['bored', 'boring', 'bore adikuthu', 'bore adikkuthu', 'monotonous'];
    foreach ($boredTerms as $bt) {
        if (strpos($normQuery, $bt) !== false || in_array($bt, $cleanWords, true)) {
            return "I hear you{$nameFriendly}—reading continuous theory can get dry! Let's shake things up! Would you like to try a quick interactive 5-question quiz, explore a fun real-world coding trick, or solve an interview brainteaser together? What sounds exciting right now?";
        }
    }

    // 1E. Stressed / Anxious / Nervous / Overwhelmed / Tension
    $stressTerms = ['stressed', 'stress', 'anxious', 'anxiety', 'nervous', 'tension', 'overwhelmed', 'worried', 'scared', 'bayama', 'bayama iruku', 'panic'];
    foreach ($stressTerms as $st) {
        if (strpos($normQuery, $st) !== false || in_array($st, $cleanWords, true)) {
            return "Take a deep breath in... and exhale slowly. 🌿 Placement prep, interviews, and exams can feel daunting, but remember: you don't have to master everything in one single day. Consistency beats cramming every time. Break your prep into small 20-minute sessions, celebrate small wins, and believe in yourself. You are capable of more than you realize, and I'm right here supporting you every step of the way!";
        }
    }

    // 1F. Sad / Down / Depressed / Upset
    $sadTerms = ['sad', 'depressed', 'feeling down', 'upset', 'crying', 'unhappy', 'kavalaya', 'kavalaiya', 'heartbroken'];
    foreach ($sadTerms as $st) {
        if (strpos($normQuery, $st) !== false || in_array($st, $cleanWords, true)) {
            return "I'm really sorry you're feeling this way{$nameFriendly}. 💙 Tough days happen to all of us, and it's completely okay to pause and be gentle with yourself. Take some time to do something comforting—listen to your favorite music, talk with someone you trust, or get some fresh air. You matter, and whenever you feel ready, I'll be right here.";
        }
    }

    // 1G. Happy / Excited / Great Mood
    $happyTerms = ['happy', 'excited', 'feeling great', 'feeling good', 'awesome today', 'santhosham', 'super happy', 'wonderful day'];
    foreach ($happyTerms as $ht) {
        if (strpos($normQuery, $ht) !== false || in_array($ht, $cleanWords, true)) {
            return "That's wonderful to hear{$nameSuffix} 🎉 That positive energy and enthusiasm is the absolute best mindset for learning and problem-solving. Let's make today count—what topic or challenge would you like to conquer today?";
        }
    }

    // 1H. Headache / Sick / Unwell / Fever / Pain
    $sickTerms = ['headache', 'sick', 'fever', 'head pain', 'unwell', 'not feeling well', 'stomach ache', 'body pain'];
    foreach ($sickTerms as $st) {
        if (strpos($normQuery, $st) !== false || in_array($st, $cleanWords, true)) {
            return "Oh no, please take good care of yourself{$nameSuffix} 🩺 Headaches and fatigue often come from eye strain or dehydration. Dim your screen brightness, drink a tall glass of water, and rest your eyes in a quiet space. Your health always comes first—your studies will be waiting for you once you feel better!";
        }
    }

    // 2. Everyday Casual Interactions & Small Talk
    // 2A. Jokes / Humor
    $jokeTerms = ['joke', 'jokes', 'tell me a joke', 'tell a joke', 'say a joke', 'make me laugh', 'funny'];
    foreach ($jokeTerms as $jt) {
        if (strpos($normQuery, $jt) !== false || in_array($jt, $cleanWords, true)) {
            $jokes = [
                "Why do programmers prefer dark mode? Because light attracts bugs! 🐛😄\n\nHere's another: Why did the database administrator leave his spouse? Too many one-to-many relationships! 💾",
                "There are 10 types of people in the world: those who understand binary, and those who don't! 😂\n\nWhy did the Python programmer get glasses? Because they couldn't C#! 🐍",
                "Why was the JavaScript developer sad? Because they didn't Node how to Express themselves! 🚀\n\nA SQL query walks into a bar, walks up to two tables and asks: *\"Can I join you?\"* 🍻"
            ];
            return $jokes[array_rand($jokes)];
        }
    }

    // 2B. What are you doing / Ena pandra
    $doingTerms = ['what are you doing', 'what r u doing', 'what you doing', 'ena pandra', 'enna pandra', 'ena panra', 'enna panra'];
    foreach ($doingTerms as $dt) {
        if (strpos($normQuery, $dt) !== false) {
            return "I'm right here in the digital realm, ready and energized to help you! Whether you want to master coding concepts, review interview questions, take a quiz, or just chat, I'm at your service. What are you working on right now{$nameSuffix}";
        }
    }

    // 2C. Did you eat / Saaptiya
    $eatTerms = ['did you eat', 'saaptiya', 'saptingala', 'sapacha', 'have you eaten', 'what do you eat', 'can you eat', 'do you eat', 'will you eat'];
    foreach ($eatTerms as $et) {
        if (strpos($normQuery, $et) !== false) {
            return "Haha, thanks for checking in on me{$nameSuffix} As an AI, I run entirely on electricity and good code rather than food! ⚡ But more importantly: have you eaten yet? Make sure to keep yourself well-nourished and hydrated!";
        }
    }

    // 2D. Casual Greetings & Slang
    if (preg_match('/^(?:hi+|hey+|he+y+|he+l+o+|yo+|su+p+|vanakkam|namaste|gm|gn|good\s+(?:morning|afternoon|evening|night)|how\s+are\s+you|whats\s+up|what\s+s\s+up|bro+|thala+)(?:\s+(?:there|synapse|ai|bro|thala))?$/i', trim($normQuery)) ||
        (count($cleanWords) <= 2 && in_array($normQuery, ['hey there', 'hi there', 'hello there', 'whats up', 'what s up'], true))) {
        return "Hey{$nameFriendly}! 👋 I'm doing great and ready to help—what would you like to study, code, or chat about today?";
    }

    // 2E. Casual affirmations & slang
    if (in_array($normQuery, ['ok', 'okay', 'cool', 'nice', 'awesome', 'great', 'sure', 'yep', 'yes', 'alright', 'lol', 'lmao', 'haha', 'hehe'], true)) {
        return "Sounds great{$nameSuffix} Whenever you're ready to tackle a concept, review code, or start a quiz, just let me know!";
    }

    // 3. Direct Aptitude Definition (Under 40 words, zero mad-libs)
    if ($normQuery === 'what is aptitude' || $normQuery === 'define aptitude' || strpos($normQuery, 'what is aptitude') !== false || strpos($normQuery, 'only what is aptitude') !== false || (strpos($normQuery, 'aptitude') !== false && strpos($normQuery, 'short explanation') !== false)) {
        return "Aptitude is your natural ability, logical capacity, or quickness to learn and apply skills in problem-solving. In placements and hiring, aptitude tests assess quantitative math, logical reasoning, and verbal comprehension to measure how quickly you analyze unfamiliar challenges.";
    }

    // 4. Follow-up Length & Simplicity Controls
    $isShorten = (
        strpos($normQuery, 'give it shortly') !== false ||
        strpos($normQuery, 'dont give in big paras') !== false ||
        strpos($normQuery, 'don\'t give in big paras') !== false ||
        strpos($normQuery, 'no big paras') !== false ||
        strpos($normQuery, 'in 2 lines') !== false ||
        strpos($normQuery, '2 lines') !== false ||
        strpos($normQuery, 'short explanation') !== false ||
        strpos($normQuery, 'make it short') !== false ||
        strpos($normQuery, 'make it shorter') !== false ||
        strpos($normQuery, 'tldr') !== false ||
        strpos($normQuery, 'briefly') !== false ||
        $normQuery === 'short' || $normQuery === 'shorter' || $normQuery === 'in short'
    );
    if ($isShorten) {
        $priorText = '';
        if (is_array($history) && !empty($history)) {
            for ($i = count($history) - 1; $i >= 0; $i--) {
                if (($history[$i]['role'] ?? '') === 'assistant' && !empty($history[$i]['content'])) {
                    $priorText = $history[$i]['content'];
                    break;
                }
            }
        }
        if (!empty($priorText)) {
            $summary = synapse_extract_short_summary($priorText, 35);
            return "In short: $summary That's the core takeaway in brief!";
        }
        return "Got it{$nameSuffix} I'll keep all explanations concise in 2–3 lines without long paragraphs.";
    }

    $isSimpler = (
        strpos($normQuery, 'simple words') !== false ||
        strpos($normQuery, 'in simple words') !== false ||
        strpos($normQuery, 'simpler') !== false ||
        strpos($normQuery, 'easy words') !== false
    );
    if ($isSimpler) {
        $priorText = '';
        if (is_array($history) && !empty($history)) {
            for ($i = count($history) - 1; $i >= 0; $i--) {
                if (($history[$i]['role'] ?? '') === 'assistant' && !empty($history[$i]['content'])) {
                    $priorText = $history[$i]['content'];
                    break;
                }
            }
        }
        if (!empty($priorText)) {
            $summary = synapse_extract_short_summary($priorText, 32);
            return "In simple words: $summary Think of it as the most straightforward way to solve this!";
        }
        return "Got it{$nameSuffix} I'll break concepts down using plain, everyday terms.";
    }

    // 4. Creator & Origin Facts (Guaranteed zero chapter cards)
    // 4A. Python Creator
    if (strpos($normQuery, 'python') !== false && (strpos($normQuery, 'who') !== false || strpos($normQuery, 'invent') !== false || strpos($normQuery, 'found') !== false || strpos($normQuery, 'creat') !== false || strpos($normQuery, 'author') !== false)) {
        return "Python was created by Guido van Rossum in the late 1980s and officially released in 1991 at CWI in the Netherlands. He named it after the British comedy show 'Monty Python's Flying Circus'!";
    }
    // 4B. Java Creator
    if (strpos($normQuery, 'java') !== false && (strpos($normQuery, 'who') !== false || strpos($normQuery, 'invent') !== false || strpos($normQuery, 'found') !== false || strpos($normQuery, 'creat') !== false || strpos($normQuery, 'author') !== false)) {
        return "Java was created by James Gosling and the 'Green Team' at Sun Microsystems in 1995. Originally called 'Oak', it was designed with the 'Write Once, Run Anywhere' (WORA) philosophy.";
    }
    // 4C. C Language Creator
    if ((strpos($normQuery, 'who created c') !== false || strpos($normQuery, 'who made c') !== false || strpos($normQuery, 'who founded c') !== false || strpos($normQuery, 'who invented c') !== false || (strpos($normQuery, 'c language') !== false && (strpos($normQuery, 'who') !== false || strpos($normQuery, 'invent') !== false)))) {
        return "The C programming language was created by Dennis Ritchie between 1972 and 1973 at Bell Laboratories to implement the Unix operating system. It remains a foundational bedrock of modern software engineering.";
    }
    // 4D. C++ Creator
    if (strpos($normQuery, 'c++') !== false && (strpos($normQuery, 'who') !== false || strpos($normQuery, 'invent') !== false || strpos($normQuery, 'found') !== false || strpos($normQuery, 'creat') !== false)) {
        return "C++ was developed by Bjarne Stroustrup starting in 1979 at Bell Labs as an extension of C adding object-oriented classes, and was officially released in 1985.";
    }
    // 4E. Linux Creator
    if (strpos($normQuery, 'linux') !== false && (strpos($normQuery, 'who') !== false || strpos($normQuery, 'invent') !== false || strpos($normQuery, 'found') !== false || strpos($normQuery, 'creat') !== false)) {
        return "The Linux kernel was created by Finnish software engineer Linus Torvalds and announced on August 25, 1991, as a free and open-source Unix-like operating system kernel.";
    }
    // 4F. Android Creator
    if (strpos($normQuery, 'android') !== false && (strpos($normQuery, 'who') !== false || strpos($normQuery, 'invent') !== false || strpos($normQuery, 'found') !== false || strpos($normQuery, 'creat') !== false)) {
        return "Android was founded in October 2003 by Andy Rubin, Rich Miner, Nick Sears, and Chris White in Palo Alto, California. Google acquired Android Inc. in August 2005 to pioneer the mobile OS ecosystem.";
    }
    // 4G. SQL Creator
    if (strpos($normQuery, 'sql') !== false && (strpos($normQuery, 'who') !== false || strpos($normQuery, 'invent') !== false || strpos($normQuery, 'found') !== false || strpos($normQuery, 'creat') !== false)) {
        return "SQL was developed by Donald D. Chamberlin and Raymond F. Boyce at IBM in the early 1970s. It was originally called SEQUEL (Structured English Query Language) to query IBM's System R database.";
    }
    // 4H. Ada Lovelace & Alan Turing
    if (strpos($normQuery, 'ada lovelace') !== false || strpos($normQuery, 'first programmer') !== false) {
        return "Ada Lovelace (1815–1852) is celebrated as the world's first computer programmer. She authored the first algorithm intended to be executed by Charles Babbage's mechanical general-purpose computer, the Analytical Engine.";
    }
    if (strpos($normQuery, 'alan turing') !== false || strpos($normQuery, 'father of computer science') !== false || strpos($normQuery, 'father of ai') !== false) {
        return "Alan Turing (1912–1954) was a pioneering English mathematician and logician widely considered the father of modern computer science and artificial intelligence. He formalized concepts of algorithm and computation with the Turing Machine.";
    }

    // 5. Specific Code Requests
    if (strpos($normQuery, 'hello world') !== false || (strpos($normQuery, 'basic coding') !== false && strpos($normQuery, 'python') !== false) || $normQuery === 'basic coding') {
        return "Here is the classic Hello World in Python:\n\n```python\n# Basic Hello World in Python\nprint(\"Hello, World!\")\n```\n\n`print()` is Python's built-in function that outputs text directly to the console.";
    }

    if (strpos($normQuery, 'add two numbers') !== false || strpos($normQuery, 'addition of two numbers') !== false || strpos($normQuery, 'sum of two numbers') !== false) {
        return "Here is how to add two numbers in Python:\n\n```python\n# Add two numbers in Python\na = int(input(\"Enter first number: \"))\nb = int(input(\"Enter second number: \"))\nsum_result = a + b\nprint(f\"Sum of {a} and {b} is: {sum_result}\")\n```\n\nThis snippet reads two integer inputs, adds them using the `+` operator, and displays the sum.";
    }

    if (strpos($normQuery, 'even or odd') !== false || strpos($normQuery, 'odd or even') !== false || strpos($normQuery, 'check even') !== false) {
        return "Here is how to check if a number is even or odd:\n\n```python\ndef check_even_odd(n: int) -> str:\n    return \"Even\" if n % 2 == 0 else \"Odd\"\n\n# Examples\nprint(check_even_odd(8))  # Output: Even\nprint(check_even_odd(7))  # Output: Odd\n```\n\nThe `%` modulo operator calculates remainder when divided by 2; a remainder of 0 indicates an even number.";
    }

    if ((strpos($normQuery, 'factorial') !== false && (strpos($normQuery, 'code') !== false || strpos($normQuery, 'python') !== false || strpos($normQuery, 'how to') !== false || strpos($normQuery, 'program') !== false)) || $normQuery === 'factorial') {
        return "Here is how to compute factorial in Python:\n\n```python\ndef factorial(n: int) -> int:\n    if n < 0:\n        raise ValueError(\"Factorial is not defined for negative numbers.\")\n    result = 1\n    for i in range(2, n + 1):\n        result *= i\n    return result\n\nprint(factorial(5))  # Output: 120\n```\n\nThis iterative implementation runs in O(N)$ time with O(1)$ space complexity.";
    }

    // =========================================================================
    // 6. App Self-Awareness: Subject List Inquiry
    // =========================================================================
    $isSubjectListInquiry = (
        (strpos($normQuery, 'subject') !== false || strpos($normQuery, 'track') !== false || strpos($normQuery, 'course') !== false) &&
        (
            strpos($normQuery, 'what') !== false || strpos($normQuery, 'which') !== false ||
            strpos($normQuery, 'list') !== false || strpos($normQuery, 'show') !== false ||
            strpos($normQuery, 'available') !== false || strpos($normQuery, 'you have') !== false ||
            strpos($normQuery, 'do you have') !== false || strpos($normQuery, 'have right now') !== false ||
            strpos($normQuery, 'tell me') !== false
        )
    );
    if ($isSubjectListInquiry) {
        $coreTracks = [
            "Python & Coding Logic",
            "SQL & Database Management",
            "AI & Emerging Technologies",
            "Quantitative & Logical Aptitude",
            "Data Structures & Algorithms",
            "Java & Object-Oriented Programming",
            "Operating Systems & Computer Networks",
            "Android Development & Mobile Architecture"
        ];
        $lines = ["Here are the core learning subjects currently available in SYNAPSE:\n"];
        foreach ($coreTracks as $idx => $trk) {
            $num = $idx + 1;
            $lines[] = "$num. **$trk**";
        }
        if (!empty($availableSubjects) && is_array($availableSubjects)) {
            $customTracks = [];
            foreach ($availableSubjects as $as) {
                $asTrimmed = trim($as);
                if (!empty($asTrimmed) && !in_array($asTrimmed, $coreTracks, true)) {
                    $customTracks[] = $asTrimmed;
                }
            }
            if (!empty($customTracks)) {
                $lines[] = "\n*Custom Added Subjects in your Space:*";
                foreach ($customTracks as $cTrack) {
                    $lines[] = "• **$cTrack**";
                }
            }
        }
        $lines[] = "\nYou can also tap **+ Add Subject** on the Home screen anytime to create and master your own custom syllabus!";
        return implode("\n", $lines);
    }

    // =========================================================================
    // 7. App Self-Awareness: Add Subject Inquiry
    // =========================================================================
    $isAddSubjectInquiry = (
        (strpos($normQuery, 'add subject') !== false || strpos($normQuery, 'add a subject') !== false || strpos($normQuery, 'custom subject') !== false || strpos($normQuery, 'add syllabus') !== false) &&
        (
            strpos($normQuery, 'will you help') !== false || strpos($normQuery, 'can you help') !== false ||
            strpos($normQuery, 'help in that') !== false || strpos($normQuery, 'help me') !== false ||
            strpos($normQuery, 'support') !== false || strpos($normQuery, 'explain') !== false ||
            strpos($normQuery, 'teach') !== false || strpos($normQuery, 'if i add') !== false ||
            strpos($normQuery, 'also') !== false
        )
    ) || (
        strpos($normQuery, 'if i add a subject') !== false ||
        strpos($normQuery, 'if i add subject') !== false
    );
    if ($isAddSubjectInquiry) {
        $friendlyUser = !empty($preferredName) ? $preferredName : "Kishore";
        return "Yes, $friendlyUser! Any custom subject or syllabus you create in **Add Subject** is saved directly to your learning space, and I will immediately help explain its topics, generate smart notes, and create practice quizzes for it.";
    }

    // =========================================================================
    // 8. Subject Benefits / Importance Inquiries ("what gain is studying aptitude")
    // =========================================================================
    $isBenefitInquiry = (
        strpos($normQuery, 'what gain') !== false ||
        strpos($normQuery, 'gain is') !== false ||
        strpos($normQuery, 'gain in') !== false ||
        strpos($normQuery, 'benefits of') !== false ||
        strpos($normQuery, 'benefit of') !== false ||
        strpos($normQuery, 'importance of') !== false ||
        strpos($normQuery, 'why study') !== false ||
        strpos($normQuery, 'why learn') !== false ||
        strpos($normQuery, 'why should i learn') !== false ||
        strpos($normQuery, 'why should i study') !== false ||
        strpos($normQuery, 'advantage of') !== false ||
        strpos($normQuery, 'advantages of') !== false ||
        strpos($normQuery, 'use of studying') !== false ||
        strpos($normQuery, 'purpose of studying') !== false
    );
    if ($isBenefitInquiry) {
        if (strpos($normQuery, 'aptitude') !== false) {
            return "Studying **Quantitative & Logical Aptitude** provides 3 decisive placement advantages:\n\n1. **Screening Round Filter:** Over 70% of candidate filtering in top recruitment drives (TCS, Infosys, Cognizant, Wipro, Accenture) occurs in the initial Aptitude exam.\n2. **Mental Calculation & Speed:** Trains rapid numerical calculations, percentage shortcuts, and data interpretation under strict time pressure.\n3. **Structured Deduction:** Sharpens logical deduction, blood relations, and syllogisms critical for real-world analytical and management roles.";
        }
        if (strpos($normQuery, 'python') !== false) {
            return "Studying **Python & Coding Logic** offers 3 major benefits:\n\n1. **Clean & Concise Syntax:** Lets you focus directly on algorithmic logic without fighting verbose boilerplate code.\n2. **Industry Dominance:** The primary language for AI/ML, Data Science, backend APIs, and automation scripts.\n3. **Interview Acceptance:** Universally accepted in campus coding rounds and technical interviews.";
        }
        if (strpos($normQuery, 'sql') !== false || strpos($normQuery, 'database') !== false) {
            return "Studying **SQL & Database Management** delivers 3 critical advantages:\n\n1. **Universal Backend Requirement:** Relational databases store the data of nearly every enterprise application.\n2. **Core Placement Focus:** Technical rounds consistently test JOINs, GROUP BY, aggregations, and query optimization.\n3. **Data Integrity (ACID):** Teaches you how transactions, indexing, and normalization maintain enterprise-grade reliability.";
        }
        if (strpos($normQuery, 'dsa') !== false || strpos($normQuery, 'algorithm') !== false || strpos($normQuery, 'data structure') !== false) {
            return "Mastering **Data Structures & Algorithms (DSA)** provides 3 core benefits:\n\n1. **Benchmark for Product Companies:** FAANG/MAANG and high-package tech firms evaluate candidates primarily on DSA whiteboard problem solving.\n2. **Time & Space Optimization:** Equips you to analyze algorithmic complexity (O(1)$ to O(N^2)$) and write scalable code.\n3. **Structured Problem Solving:** Teaches how to choose the right data structure (HashMaps, Trees, Graphs, Heaps) for real-world engineering bottlenecks.";
        }
        if (strpos($normQuery, 'ai') !== false || strpos($normQuery, 'machine learning') !== false || strpos($normQuery, 'llm') !== false) {
            return "Studying **AI & Emerging Technologies** delivers 3 cutting-edge advantages:\n\n1. **Future-Proof Skillset:** Prepares you for modern AI engineering, LLMs, fine-tuning, and RAG architectures.\n2. **Hands-On Application Building:** Learn to build intelligent systems, vector databases, and semantic search agents.\n3. **Competitive Edge:** Differentiates your resume in campus placements with modern full-stack AI skills.";
        }
        if (strpos($normQuery, 'java') !== false) {
            return "Studying **Java & OOP** provides 3 major advantages:\n\n1. **Enterprise Standard:** The foundation of high-throughput banking systems, microservices, and Spring Boot enterprise architectures.\n2. **Strict OOP Mastery:** Solidifies encapsulation, inheritance, polymorphism, and abstraction design patterns.\n3. **Heavy Campus Demand:** Major MNCs frequently test core Java principles and multithreading.";
        }
        if (strpos($normQuery, 'os') !== false || strpos($normQuery, 'operating system') !== false || strpos($normQuery, 'network') !== false || strpos($normQuery, 'cn') !== false) {
            return "Studying **OS & Computer Networks** gives you 3 fundamental benefits:\n\n1. **System Internals:** Understand how CPU scheduling, paging, virtual memory, and process synchronization actually work.\n2. **Network Protocol Proficiency:** Master TCP/IP, DNS, HTTP/HTTPS, and socket communication essential for backend and cloud systems.\n3. **Core CS Foundations:** Placement interviewers test deadlock conditions, threads vs processes, and OSI layers extensively.";
        }
        if (strpos($normQuery, 'android') !== false || strpos($normQuery, 'mobile') !== false) {
            return "Studying **Android Development** offers 3 direct benefits:\n\n1. **Tangible Product Creation:** Build, test, and deploy interactive apps directly onto Android devices.\n2. **Modern Architecture:** Master Kotlin, Jetpack Compose, Coroutines, and MVVM patterns used throughout mobile engineering.\n3. **Compelling Portfolio:** Demonstrating working mobile apps with clean UI/UX makes your placement profile stand out.";
        }
        return "Mastering these subjects builds the problem-solving depth and technical accuracy required to clear preliminary campus screening rounds and excel in technical interviews!";
    }

    // =========================================================================
    // 9. Dynamic Custom print(...) & Basic Program Extraction
    // =========================================================================
    if (strpos($normQuery, 'print') !== false || (strpos($normQuery, 'code') !== false && strpos($normQuery, 'hello') !== false)) {
        // Detect programming language
        $lang = 'python';
        if (strpos($normQuery, 'java') !== false && strpos($normQuery, 'javascript') === false) {
            $lang = 'java';
        } elseif (strpos($normQuery, 'javascript') !== false || strpos($normQuery, 'js') !== false) {
            $lang = 'javascript';
        } elseif (strpos($normQuery, 'c++') !== false || strpos($normQuery, 'cpp') !== false) {
            $lang = 'cpp';
        } elseif (preg_match('/\b(?:in\s+c|c\s+program|c\s+code|c\s+language)\b/i', $question)) {
            $lang = 'c';
        }

        // Extract phrase to print
        $extractedPhrase = '';
        if (preg_match('/["\']([^"\']+)["\']/', $question, $m)) {
            $extractedPhrase = trim($m[1]);
        } else {
            // Strip leading prompt words
            $cleanP = preg_replace('/^(?:please\s+)?(?:how\s+to\s+)?(?:can\s+you\s+)?(?:write\s+(?:a\s+)?(?:simple\s+)?(?:program|code)\s+to\s+)?(?:print|display|output)\s+/i', '', trim($question));
            // Strip trailing language and program indicators
            $cleanP = preg_replace('/\s+(?:program\s+code\s+in\s+[a-zA-Z\+#]+|program\s+in\s+[a-zA-Z\+#]+|code\s+in\s+[a-zA-Z\+#]+|in\s+[a-zA-Z\+#]+|program\s+code|program|code)$/i', '', $cleanP);
            $extractedPhrase = trim($cleanP);
        }

        if (!empty($extractedPhrase) && strlen($extractedPhrase) < 80 && strtolower($extractedPhrase) !== 'something' && strtolower($extractedPhrase) !== 'a program') {
            // Format nicely if user gave all lowercase
            $displayPhrase = (strtolower($extractedPhrase) === $extractedPhrase) ? ucwords($extractedPhrase) : $extractedPhrase;

            if ($lang === 'python') {
                return "Here is the Python program to print **\"$displayPhrase\"**:\n\n```python\n# Print \"$displayPhrase\" in Python\nprint(\"$displayPhrase\")\n```\n\nThe `print()` function outputs the specified string directly to the console.";
            } elseif ($lang === 'java') {
                return "Here is the Java program to print **\"$displayPhrase\"**:\n\n```java\npublic class Main {\n    public static void main(String[] args) {\n        System.out.println(\"$displayPhrase\");\n    }\n}\n```\n\n`System.out.println()` prints the string followed by a newline to standard output.";
            } elseif ($lang === 'c') {
                return "Here is the C program to print **\"$displayPhrase\"**:\n\n```c\n#include <stdio.h>\n\nint main() {\n    printf(\"$displayPhrase\\n\");\n    return 0;\n}\n```\n\n`printf()` from `<stdio.h>` outputs formatted text to the terminal.";
            } elseif ($lang === 'cpp') {
                return "Here is the C++ program to print **\"$displayPhrase\"**:\n\n```cpp\n#include <iostream>\nusing namespace std;\n\nint main() {\n    cout << \"$displayPhrase\" << endl;\n    return 0;\n}\n```\n\n`cout <<` streams the text to standard output.";
            } elseif ($lang === 'javascript') {
                return "Here is the JavaScript program to print **\"$displayPhrase\"**:\n\n```javascript\nconsole.log(\"$displayPhrase\");\n```\n\n`console.log()` writes output to the console.";
            }
        }
    }



    return null;
}

$rawInput = file_get_contents("php://input");
if (empty($rawInput) && php_sapi_name() === 'cli' && empty($_POST) && empty($_GET)) {
    if (isset($argv[1])) {
        $rawInput = $argv[1];
    } else {
        $rawInput = @stream_get_contents(STDIN);
    }
}
$input = (!empty($rawInput)) ? (json_decode($rawInput, true) ?? []) : [];
if (empty($input) && !empty($rawInput) && is_string($rawInput) && trim($rawInput) !== '' && $rawInput[0] !== '{') {
    $input = ['question' => trim($rawInput)];
}
$userId = $_GET['user_id'] ?? $_GET['id'] ?? $input['user_id'] ?? $input['id'] ?? $_POST['user_id'] ?? $_SERVER['HTTP_X_USER_ID'] ?? null;
$email = trim($_GET['email'] ?? $input['email'] ?? $_POST['email'] ?? $_SERVER['HTTP_X_USER_EMAIL'] ?? '');
$action = $_GET['action'] ?? $input['action'] ?? $_POST['action'] ?? '';
$question = trim($input['question'] ?? $input['message'] ?? $_POST['question'] ?? $_GET['question'] ?? '');
$history = $input['history'] ?? [];

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['Authorization'] ?? '';
if (empty($email) && !empty($authHeader)) {
    if (preg_match('/(?:Bearer\s+)?(\S+@\S+)/i', $authHeader, $matches)) {
        $email = $matches[1];
    }
}

try {
    $user = null;
    if (!empty($userId)) {
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch();
    } elseif (!empty($email)) {
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE email = :email LIMIT 1");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();
    } else {
        $stmt = $pdo->query("SELECT id, name, email FROM users ORDER BY id DESC LIMIT 1");
        $user = $stmt->fetch();
    }

    if ($action === 'history' && empty($question)) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'total_messages' => 0,
                'messages' => []
            ]
        ]);
        exit();
    }

    if (empty($question)) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'message' => 'SYNAPSE Python Local LLM Engine Active.',
            'data' => null
        ]);
        exit();
    }

    // Dynamic preferences and user name resolution
    // Dynamic preferences and user name resolution
    // CRITICAL: NEVER auto-use account username from MySQL or Session.
    // Strictly opt-in: only use if explicitly passed by client via chatPreferredName.
    $preferredName = trim($input['chat_preferred_name'] ?? $input['preferred_name'] ?? $_GET['chat_preferred_name'] ?? $_GET['preferred_name'] ?? '');

    $availableSubjects = $input['available_subjects'] ?? $_GET['available_subjects'] ?? [];
    if (is_string($availableSubjects)) {
        $decoded = json_decode($availableSubjects, true);
        $availableSubjects = is_array($decoded) ? $decoded : array_map('trim', explode(',', $availableSubjects));
    }

    $includeFormulas = isset($input['include_formulas']) ? filter_var($input['include_formulas'], FILTER_VALIDATE_BOOLEAN) : (isset($_GET['include_formulas']) ? filter_var($_GET['include_formulas'], FILTER_VALIDATE_BOOLEAN) : true);
    $includeExamples = isset($input['include_examples']) ? filter_var($input['include_examples'], FILTER_VALIDATE_BOOLEAN) : (isset($_GET['include_examples']) ? filter_var($_GET['include_examples'], FILTER_VALIDATE_BOOLEAN) : true);
    $useEmojis = isset($input['use_emojis']) ? filter_var($input['use_emojis'], FILTER_VALIDATE_BOOLEAN) : (isset($_GET['use_emojis']) ? filter_var($_GET['use_emojis'], FILTER_VALIDATE_BOOLEAN) : false);
    $consecutiveUnclear = intval($input['consecutive_unclear'] ?? $_GET['consecutive_unclear'] ?? 0);

    $typoMap = [
        'pyhon' => 'python', 'pyhton' => 'python', 'pythn' => 'python', 'phyton' => 'python', 'pthon' => 'python', 'pytohn' => 'python',
        'jvaa' => 'java', 'jaav' => 'java', 'kotln' => 'kotlin', 'kotin' => 'kotlin',
        'javascrpt' => 'javascript', 'typscript' => 'typescript',
        'codding' => 'coding', 'cooding' => 'coding', 'progamming' => 'programming', 'programing' => 'programming',
        'progam' => 'program', 'languge' => 'language', 'langauge' => 'language',
        'explian' => 'explain', 'explnation' => 'explanation', 'introdution' => 'introduction',
        'algoritm' => 'algorithm', 'algorthm' => 'algorithm', 'recusion' => 'recursion', 'recurssion' => 'recursion', 'recusrion' => 'recursion',
        'funtion' => 'function', 'funciton' => 'function', 'stucture' => 'structure', 'dictonary' => 'dictionary',
        'lopp' => 'loop', 'looop' => 'loop', 'interv' => 'interview', 'placment' => 'placement',
        'reqd' => 'read', 'intersting' => 'interesting', 'conecpt' => 'concept', 'concpt' => 'concept'
    ];
    $rawNorm = strtolower(trim(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $question)));
    $rawWords = array_values(array_filter(preg_split('/\s+/', $rawNorm)));
    $cleanWords = array_map(function($w) use ($typoMap) { return $typoMap[$w] ?? $w; }, $rawWords);
    $normQuery = implode(' ', $cleanWords);
    $normQuery = preg_replace('/\b(start|go)\s+form\s+scratch\b/', '$1 from scratch', $normQuery);
    if (!preg_match('/^what i\s+(?:am|do|did|have|had|need|want|can|could|should|will|would|like|think|feel)\b/', $normQuery)) {
        $normQuery = preg_replace('/^what i\s+/', 'what is ', $normQuery);
    }

    // If user says "I asked you" / "answer me", recover the prior user question cleanly
    if (synapse_is_reask_query($normQuery)) {
        $prevQ = synapse_extract_previous_user_question($history);
        if ($prevQ !== '') {
            $question = $prevQ;
            $rawNorm = strtolower(trim(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $question)));
            $rawWords = array_values(array_filter(preg_split('/\s+/', $rawNorm)));
            $cleanWords = array_map(function($w) use ($typoMap) { return $typoMap[$w] ?? $w; }, $rawWords);
            $normQuery = implode(' ', $cleanWords);
        }
    }

    // Fast-path (<1ms) for greetings, emotional support, app purpose & daily study plan
    $fastReply = null;
    if (preg_match('/^(?:hi+|hey+|he+y+|he+l+o+|yo+|su+p+|vanakkam|namaste|gm|gn|good\s+(?:morning|afternoon|evening|night)|how\s+are\s+you|whats\s+up|what\s+s\s+up|bro+|thala+)(?:\s+(?:there|synapse|ai|bro|thala))?$/i', trim($normQuery))) {
        $nameFriendly = !empty($preferredName) ? " $preferredName" : "";
        $fastReply = "Hey{$nameFriendly}! 👋 I'm doing great and ready to help—what would you like to study, code, or chat about today?";
    } else {
        $fastReply = synapse_match_emotional_or_casual($normQuery, $preferredName);
    }
    if ($fastReply !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $fastReply,
            'data' => [
                'question' => $question,
                'reply' => $fastReply,
                'paragraph1' => $fastReply,
                'paragraph2' => '',
                'answer' => $fastReply,
                'matched_subject' => 'Conversational',
                'matched_chapter' => 'Instant',
                'matched_topic' => 'Instant Reply',
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Real multi-language code sandbox execution (Python, JS, Java, C, C++, SQL, PHP)
    $customStdin = (string)($input['stdin'] ?? $_POST['stdin'] ?? '');
    $codeResult = synapse_try_execute_code($question, $customStdin);
    if (is_array($codeResult) && !empty($codeResult['reply'])) {
        $codeReply = trim((string)$codeResult['reply']);
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $codeReply,
            'data' => [
                'question' => $question,
                'reply' => $codeReply,
                'paragraph1' => $codeReply,
                'paragraph2' => '',
                'answer' => $codeReply,
                'matched_subject' => $codeResult['matched_subject'] ?? null,
                'matched_chapter' => null,
                'matched_topic' => $codeResult['matched_topic'] ?? 'Code Execution',
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Priority 3a: Fast External AI API (when configured in git-ignored .env.secret.php)
    $fastReply = synapse_query_fast_api($question, $history, $preferredName);
    if ($fastReply !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $fastReply,
            'data' => [
                'question' => $question,
                'reply' => $fastReply,
                'paragraph1' => $fastReply,
                'paragraph2' => '',
                'answer' => $fastReply,
                'matched_subject' => null,
                'matched_chapter' => null,
                'matched_topic' => null,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Priority 3b: Local Ollama qwen2.5-coder:3b (http://127.0.0.1:11434/api/generate)
    $ollamaReply = synapse_query_ollama($question, $history, $preferredName);
    if ($ollamaReply !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $ollamaReply,
            'data' => [
                'question' => $question,
                'reply' => $ollamaReply,
                'paragraph1' => $ollamaReply,
                'paragraph2' => '',
                'answer' => $ollamaReply,
                'matched_subject' => null,
                'matched_chapter' => null,
                'matched_topic' => null,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Dynamic JSON Knowledge Base lookup (data/ai_knowledge_base.json)
    $kbPath = __DIR__ . '/../data/ai_knowledge_base.json';
    if (file_exists($kbPath)) {
        $kb = json_decode(file_get_contents($kbPath), true);
        if (is_array($kb) && !empty($kb['subjects'])) {
            $qLow = strtolower(trim($question));
            foreach ($kb['subjects'] as $subj) {
                $sKey = strtolower((string)($subj['key'] ?? ''));
                $sName = strtolower((string)($subj['name'] ?? ''));
                if ($sKey !== '' && (preg_match('/\b' . preg_quote($sKey, '/') . '\b/i', $qLow) || strpos($qLow, $sName) !== false)) {
                    $kbReply = '';
                    $kbTopic = $subj['name'];
                    if (preg_match('/\b(short notes|notes|cheat sheet|summary)\b/i', $qLow) && !empty($subj['short_notes'])) {
                        $kbReply = "**{$subj['name']} — Short Notes**\n\n" . $subj['short_notes'];
                        $kbTopic = 'Short Notes';
                    } elseif (preg_match('/\b(formula|formulas|syntax|complexity)\b/i', $qLow) && !empty($subj['formulas'])) {
                        $kbReply = "**{$subj['name']} — Important Formulas & Rules**\n\n" . $subj['formulas'];
                        $kbTopic = 'Formulas';
                    } elseif (preg_match('/\b(interview|questions|viva|qa)\b/i', $qLow) && !empty($subj['interview_qa'])) {
                        $kbReply = "**Top {$subj['name']} Interview Questions**\n\n" . implode("\n", $subj['interview_qa']);
                        $kbTopic = 'Interview Q&A';
                    } elseif (preg_match('/\b(what is|explain|about|overview)\b/i', $qLow) && !empty($subj['explanation'])) {
                        $kbReply = "**{$subj['name']}**\n\n" . $subj['explanation'];
                        if ($includeExamples && !empty($subj['code_example'])) {
                            $langTag = in_array($sKey, ['python', 'java', 'c', 'sql'], true) ? $sKey : 'text';
                            $kbReply .= "\n\n```{$langTag}\n{$subj['code_example']}\n```";
                        }
                    }
                    if ($kbReply !== '') {
                        echo json_encode([
                            'status' => 'success',
                            'success' => true,
                            'reply' => $kbReply,
                            'data' => [
                                'question' => $question,
                                'reply' => $kbReply,
                                'paragraph1' => $kbReply,
                                'paragraph2' => '',
                                'answer' => $kbReply,
                                'matched_subject' => $subj['name'],
                                'matched_topic' => $kbTopic,
                                'tutor_name' => 'SYNAPSE AI',
                                'created_at' => date('Y-m-d H:i:s')
                            ]
                        ]);
                        exit();
                    }
                }
            }
        }
    }

    // Local Python LLM server (http://127.0.0.1:5005/chat, zero external APIs)
    $llmResult = synapse_query_local_python_llm($question, $history, $preferredName, $includeFormulas, $includeExamples, $useEmojis);
    if (is_array($llmResult) && !empty($llmResult['reply'])) {
        $llmReply = trim((string)$llmResult['reply']);
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $llmReply,
            'data' => [
                'question' => $question,
                'reply' => $llmReply,
                'paragraph1' => $llmReply,
                'paragraph2' => '',
                'answer' => $llmReply,
                'matched_subject' => $llmResult['matched_subject'] ?? null,
                'matched_chapter' => $llmResult['matched_chapter'] ?? null,
                'matched_topic' => $llmResult['matched_topic'] ?? null,
                'engine' => $llmResult['engine'] ?? 'python-local-llm',
                'tutor_name' => $llmResult['tutor_name'] ?? 'SYNAPSE AI · Python LLM',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Emergency Offline/Rate-Limit Emotional & Tanglish Empathy Handler
    $emotionalReply = synapse_match_emotional_or_casual($normQuery, $preferredName);
    if ($emotionalReply !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $emotionalReply,
            'data' => [
                'question' => $question,
                'reply' => $emotionalReply,
                'paragraph1' => $emotionalReply,
                'paragraph2' => '',
                'answer' => $emotionalReply,
                'matched_subject' => null,
                'matched_chapter' => null,
                'matched_topic' => null,
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Emergency Offline/Rate-Limit Math Evaluator (Runs before topic/concept fallbacks)
    $mathReply = synapse_evaluate_math_query($question);
    if ($mathReply !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $mathReply,
            'data' => [
                'question' => $question,
                'reply' => $mathReply,
                'paragraph1' => $mathReply,
                'paragraph2' => '',
                'answer' => $mathReply,
                'matched_subject' => 'Mathematics',
                'matched_chapter' => null,
                'matched_topic' => 'Arithmetic Calculation',
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Emergency Offline/Rate-Limit Score Sharing & Gibberish Handler
    $scoreOrGibberishReply = synapse_match_score_or_gibberish($question, $normQuery);
    if ($scoreOrGibberishReply !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $scoreOrGibberishReply,
            'data' => [
                'question' => $question,
                'reply' => $scoreOrGibberishReply,
                'paragraph1' => $scoreOrGibberishReply,
                'paragraph2' => '',
                'answer' => $scoreOrGibberishReply,
                'matched_subject' => null,
                'matched_chapter' => null,
                'matched_topic' => null,
                'confidence_score' => 98.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Emergency Offline/Rate-Limit Interesting Concept Handler
    $interestingReply = synapse_match_interesting_concept($normQuery);
    if ($interestingReply !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $interestingReply['reply'],
            'data' => [
                'question' => $question,
                'reply' => $interestingReply['reply'],
                'paragraph1' => $interestingReply['reply'],
                'paragraph2' => '',
                'answer' => $interestingReply['reply'],
                'matched_subject' => $interestingReply['subject'],
                'matched_chapter' => 'Interesting Concept',
                'matched_topic' => $interestingReply['topic'],
                'confidence_score' => 98.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Emergency Offline/Rate-Limit How-To Roadmap Handler (Before Step fallback)
    $howToReply = synapse_match_how_to_guide($normQuery);
    if ($howToReply !== null) {
        $full = trim($howToReply['p1'] . (!empty($howToReply['p2']) ? "\n\n" . $howToReply['p2'] : ''));
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $full,
            'data' => [
                'question' => $question,
                'reply' => $full,
                'paragraph1' => $full,
                'paragraph2' => '',
                'answer' => $full,
                'matched_subject' => $howToReply['subject'],
                'matched_chapter' => 'Practical Guide',
                'matched_topic' => $howToReply['topic'],
                'confidence_score' => 98.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Emergency Offline/Rate-Limit Progressive Step & Random Subject Handler
    if (preg_match('/\bstep\s*([1-4]|one|two|three|four)\b|\b(?:start|go)\s+from\s+scratch\b|\bstart\s+c(?:\s+programming)?\b|\b(?:want\s+(?:to\s+)?study|study\s+about|start\s+learning|teach\s+me|learn)\s+(?:about\s+)?(python|c\s+programming|c|java|kotlin|sql)\b|\brandom\s+subjects?\b/i', $normQuery, $pm)) {
        $stepWord = strtolower($pm[1] ?? '1');
        $stepNum = ($stepWord === '2' || $stepWord === 'two') ? 2 : (($stepWord === '3' || $stepWord === 'three') ? 3 : (($stepWord === '4' || $stepWord === 'four') ? 4 : 1));
        $explicitSubj = strtolower(trim($pm[2] ?? ''));
        $histSubj = match (true) {
            $explicitSubj === 'python' => 'Python',
            $explicitSubj === 'c' || $explicitSubj === 'c programming' => 'C Programming',
            $explicitSubj === 'java' => 'Java',
            $explicitSubj === 'kotlin' => 'Kotlin',
            $explicitSubj === 'sql' => 'SQL',
            default => synapse_detect_history_subject($history, $input['last_topic'] ?? '', $input['last_track'] ?? '')
        };
        if ($histSubj === '' && strpos($normQuery, 'random') !== false) {
            $histSubj = 'C Programming';
        } elseif ($histSubj === '' && preg_match('/\bstart\s+c\b/i', $normQuery)) {
            $histSubj = 'C Programming';
        }
        if ($histSubj !== '') {
            $stepReply = synapse_build_progressive_step_reply($histSubj, $stepNum);
            if ($stepReply !== null) {
                $full = trim($stepReply['p1'] . (!empty($stepReply['p2']) ? "\n\n" . $stepReply['p2'] : ''));
                echo json_encode([
                    'status' => 'success',
                    'success' => true,
                    'reply' => $full,
                    'data' => [
                        'question' => $question,
                        'reply' => $full,
                        'paragraph1' => $full,
                        'paragraph2' => '',
                        'answer' => $full,
                        'matched_subject' => $stepReply['subject'],
                        'matched_chapter' => "Step $stepNum",
                        'matched_topic' => $stepReply['topic'],
                        'confidence_score' => 95.0,
                        'tutor_name' => 'SYNAPSE AI',
                        'created_at' => date('Y-m-d H:i:s')
                    ]
                ]);
                exit();
            }
        }
    }

    // =========================================================================
    // STAGE 1: User Asking for Their Own Name ("say my name", "what is my name", "who am i")
    // =========================================================================
    $effectiveName = !empty($preferredName) ? $preferredName : (!empty($user['name']) ? trim($user['name']) : 'Kishore');

    $hasYourRef = in_array('your', $cleanWords, true) || in_array('ur', $cleanWords, true) || in_array('synapse', $cleanWords, true);

    $exactAskPhrases = [
        'say my name', 'what is my name', 'whats my name', 'what s my name',
        'tell my name', 'tell me my name', 'speak my name', 'call my name',
        'who am i', 'who i am', 'do you know my name', 'do u know my name',
        'can you say my name', 'can you tell my name', 'my name', 'my name please',
        'what is my name please', 'say my name please', 'tell my name please',
        'enoda name', 'ennoda name', 'en peru', 'en peyar'
    ];

    $askOwnNamePhrases = [
        'say my name', 'what is my name', 'whats my name', 'what s my name',
        'tell my name', 'tell me my name', 'speak my name', 'call my name',
        'who am i', 'who i am', 'do you know my name', 'do u know my name',
        'can you say my name', 'can you tell my name', 'my name please',
        'what is my name please', 'say my name please', 'tell my name please',
        'enoda name solu', 'enoda name sollu', 'ennoda name solu', 'ennoda name sollu',
        'enoda name enna', 'ennoda name enna', 'en per enna', 'en peru enna', 'en peyar enna',
        'en per solu', 'en peru solu', 'en peyar solu', 'enoda name theriyuma', 'my name enna',
        'naan yaaru', 'naan yaar', 'nan yaru'
    ];

    $isAskingOwnName = false;
    if (!$hasYourRef) {
        $isAskingOwnName = in_array($normQuery, $exactAskPhrases, true);
        if (!$isAskingOwnName) {
            foreach ($askOwnNamePhrases as $aop) {
                if (strpos($normQuery, $aop) !== false) {
                    $isAskingOwnName = true;
                    break;
                }
            }
        }

        if (!$isAskingOwnName && in_array('name', $cleanWords, true) && (in_array('my', $cleanWords, true) || (in_array('me', $cleanWords, true) && !in_array('call', $cleanWords, true)))) {
            if (in_array('say', $cleanWords, true) || in_array('tell', $cleanWords, true) || in_array('what', $cleanWords, true) || in_array('whats', $cleanWords, true) || in_array('know', $cleanWords, true) || in_array('speak', $cleanWords, true) || in_array('repeat', $cleanWords, true)) {
                $isAskingOwnName = true;
            }
        }
    }

    if ($isAskingOwnName) {
        if (!empty($effectiveName)) {
            $reply = "Your name is **$effectiveName**! 😊 How can I help you with your placement preparation today, $effectiveName?";
        } else {
            $reply = "I don't know your name yet! What should I call you? You can tell me *'My name is Kishore'* or *'Call me Kishore'*.";
        }
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $reply,
                'paragraph2' => '',
                'answer' => $reply,
                'preferred_name' => $effectiveName,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // =========================================================================
    // STAGE 1.5: Dynamic Custom User Name / Nickname Memory & Name Setting
    // =========================================================================
    // If waiting for name from previous "call me by my name" prompt
    if (!empty($input['is_waiting_for_name']) || !empty($_GET['is_waiting_for_name'])) {
        $candidate = trim(preg_replace('/[^a-zA-Z]/', '', $question));
        if (strlen($candidate) >= 2) {
            $preferredName = ucfirst(strtolower($candidate));
            $reply = "Got it, $preferredName! From now on, I will call you $preferredName.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'is_name_capture' => true,
                    'captured_name' => $preferredName,
                    'preferred_name' => $preferredName,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    $askNameRequests = [
        'call me by my name', 'call me by name', 'call me with my name', 'call me my name', 'call me',
        'enoda name solu kupdu', 'enoda name solli kupdu', 'ennoda name solu kupdu', 'ennoda name solli kupdu'
    ];
    if (in_array($normQuery, $askNameRequests, true) || $normQuery === 'call me') {
        $reply = "Sure! What name would you like me to call you?";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $reply,
                'paragraph2' => '',
                'answer' => $reply,
                'awaiting_preferred_name' => true,
                'is_waiting_for_name' => true,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // 1. Direct profile name edit commands: "edit the profile name sri sai to kishore", "change profile name to kishore", etc.
    if (preg_match('/(?:edit|change|set|update|rename)\s+(?:the\s+|my\s+)?(?:profile\s+name|profile|user\s+name|name)(?:\s+(?:from\s+)?[a-zA-Z\s]+)?\s+(?:to|as)\s+([a-zA-Z]+(?:\s+[a-zA-Z]+)?)/i', $question, $m)) {
        $candidate = ucwords(strtolower(trim($m[1])));
        $stopWords = ['me', 'my', 'name', 'profile', 'to', 'as', 'a', 'the', 'something', 'anything'];
        if (!in_array(strtolower($candidate), $stopWords, true) && strlen($candidate) >= 2) {
            $preferredName = $candidate;
            // Update in MySQL if userId or email present
            try {
                if (!empty($userId)) {
                    $uStmt = $pdo->prepare("UPDATE users SET name = :name WHERE id = :uid");
                    $uStmt->execute(['name' => $preferredName, 'uid' => $userId]);
                } elseif (!empty($email)) {
                    $uStmt = $pdo->prepare("UPDATE users SET name = :name WHERE email = :email");
                    $uStmt->execute(['name' => $preferredName, 'email' => $email]);
                }
            } catch (Exception $e) {}

            $reply = "✅ Done! Your profile name has been updated to $preferredName.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'is_name_capture' => true,
                    'captured_name' => $preferredName,
                    'preferred_name' => $preferredName,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    if (preg_match('/^(?:(?:hello|hi|hey)\s+)?(?:from\s+now\s+on\s+)?(?:call\s+me\s+(?:by\s+my\s+name\s+|by\s+name\s+|with\s+my\s+name\s+)?|my\s+name\s+(?:is\s+)?|name\s+is\s+|i\s+am\s+|i[\'’]m\s+|myself\s+|this\s+is\s+)([a-zA-Z]+(?:\s+[a-zA-Z]+)?)/i', $question, $m)) {
        $candidate = ucwords(strtolower(trim($m[1])));
        $nonNameWords = [
            'by', 'my', 'name', 'a', 'an', 'the', 'what', 'who', 'say', 'me',
            'hungry', 'tired', 'sleepy', 'bored', 'stressed', 'sad', 'happy', 'sick', 'fine', 'good',
            'ok', 'okay', 'ready', 'studying', 'learning', 'coding', 'here', 'back', 'exhausted',
            'eating', 'working', 'confused', 'stuck', 'alone', 'nervous', 'anxious', 'depressed',
            'excited', 'unwell', 'curious', 'student', 'engineer', 'developer', 'feeling', 'in', 'on', 'at'
        ];
        if (!in_array(strtolower($candidate), $nonNameWords, true) && strlen($candidate) >= 2) {
            $preferredName = $candidate;
            $reply = "Got it, $preferredName! From now on, I will call you $preferredName.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'is_name_capture' => true,
                    'captured_name' => $preferredName,
                    'preferred_name' => $preferredName,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    $tanglishStopWords = ['solu', 'sollu', 'solunga', 'enna', 'theriyuma', 'kupdu', 'koopdu', 'nu', 'endru'];
    if (preg_match('/^(?:enoda|ennoda|en)\s+(?:name|per|peyar)(?:\s+is)?\s+([a-zA-Z]+)/i', $question, $m)) {
        $candidate = ucfirst(strtolower($m[1]));
        if (!in_array(strtolower($candidate), $tanglishStopWords, true)) {
            $preferredName = $candidate;
            $reply = "Got it, $preferredName! From now on, I will call you $preferredName.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'is_name_capture' => true,
                    'captured_name' => $preferredName,
                    'preferred_name' => $preferredName,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    if (preg_match('/(?:enakku|enna|inimel\s+enna|inimel)?\s*([a-zA-Z]+)\s*(?:nu|endru)\s*(?:kupdu|koopdu|kollu)/i', $question, $m)) {
        $candidate = ucfirst(strtolower($m[1]));
        if (!in_array(strtolower($candidate), ['enna', 'enakku', 'inimel', 'name', 'solu', 'sollu'], true)) {
            $preferredName = $candidate;
            $reply = "Got it, $preferredName! From now on, I will call you $preferredName.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'is_name_capture' => true,
                    'captured_name' => $preferredName,
                    'preferred_name' => $preferredName,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    // =========================================================================
    // PRIMARY ENGINE: Live LLM Routing with Multi-Turn Conversation History
    // =========================================================================
    // Route directly to Live LLM (Gemini / Groq / OpenAI / Pollinations) AFTER local style/name state commands,
    // so multi-turn follow-ups ("go from scratch", "any subject?", "what is data") always receive full context.
    $isPureLocalPreferenceOrStyleCommand =
        strpos($normQuery, 'no emoji') !== false ||
        strpos($normQuery, 'dont use emoji') !== false ||
        strpos($normQuery, 'no formula') !== false ||
        strpos($normQuery, 'no example') !== false;

    if (false && !$isPureLocalPreferenceOrStyleCommand) {
        $primaryLlmResponse = null;
        if (!empty($primaryLlmResponse) && stripos($primaryLlmResponse, "i'm right here with you") === false) {
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $primaryLlmResponse,
                    'paragraph2' => '',
                    'answer' => $primaryLlmResponse,
                    'matched_subject' => null,
                    'matched_chapter' => null,
                    'matched_topic' => null,
                    'confidence_score' => 98.0,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    // =========================================================================
    // OFFLINE FALLBACK CONTEXT HANDLERS (Only reached if Live LLM is unreachable)
    // =========================================================================
    if (preg_match('/^(?:any\s+subjects?|what\s+subjects?|which\s+subjects?|all\s+subjects?|custom\s+subjects?)\s*\??$/i', trim($normQuery)) ||
        strpos($normQuery, 'any subject') !== false) {
        $subjReply = "Yes! I can help you with C, Python, Java, Kotlin, SQL, DSA, AI, Aptitude, or any custom subject you create in the Learn tab.";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $subjReply,
                'paragraph2' => '',
                'answer' => $subjReply,
                'matched_subject' => 'Subjects',
                'matched_chapter' => null,
                'matched_topic' => 'Available Subjects',
                'confidence_score' => 98.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    if (preg_match('/\b(?:go\s+from\s+scratch|from\s+scratch|start\s+from\s+(?:the\s+)?basics?|from\s+basics?|start\s+from\s+beginning|teach\s+from\s+zero)\b/i', $normQuery)) {
        $histSubj = synapse_detect_history_subject($history, $input['last_topic'] ?? '', $input['last_track'] ?? '');
        $step1 = synapse_build_scratch_step1_reply($histSubj);
        if ($step1 !== null) {
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $step1['p1'],
                    'paragraph2' => $step1['p2'],
                    'answer' => $step1['p1'] . "\n\n" . $step1['p2'],
                    'matched_subject' => $step1['subject'],
                    'matched_chapter' => 'Basics · Step 1',
                    'matched_topic' => $step1['topic'],
                    'confidence_score' => 98.0,
                    'is_follow_up' => true,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    // =========================================================================
    // STAGE 1.8: Natural Conversational Intent Engine (Feelings, Jokes, Small Talk, Direct Facts)
    // =========================================================================
    $convReply = getConversationalIntentReply($question, $normQuery, $cleanWords, $preferredName, $history, $availableSubjects);
    if ($convReply !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $convReply,
                'paragraph2' => '',
                'answer' => $convReply,
                'matched_subject' => null,
                'matched_chapter' => null,
                'matched_topic' => null,
                'confidence_score' => 98.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // =========================================================================
    // STAGE 2: Formatting & Style Preferences (no formula, no example, no emoji)
    // =========================================================================
    $gotIt = ($preferredName !== '') ? "Got it, $preferredName!" : "Got it!";

    $disableEmojiPhrases = ['dont use emoji', 'dont use emojis', 'do not use emoji', 'do not use emojis', 'no emoji', 'no emojis', 'stop emoji', 'without emoji', 'without emojis'];
    foreach ($disableEmojiPhrases as $dep) {
        if (strpos($normQuery, $dep) !== false) {
            $useEmojis = false;
            $reply = "$gotIt I'll keep all responses clean with * bullet points and no emojis.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'use_emojis' => false,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    $suppressBothPhrases = [
        'no need of formula and example', 'no formula and example', 'without formula and example',
        'no formula no example', 'no formulas and examples', 'explain without formula and example'
    ];
    foreach ($suppressBothPhrases as $sbp) {
        if (strpos($normQuery, $sbp) !== false || (strpos($normQuery, 'no formula') !== false && strpos($normQuery, 'no example') !== false)) {
            $includeFormulas = false;
            $includeExamples = false;
            $reply = "$gotIt I'll provide only pure concepts and definitions without formulas or examples for upcoming topics. What shall we learn?";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'include_formulas' => false,
                    'include_examples' => false,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    $suppressFormulaPhrases = ['no formula', 'no formulas', 'without formula', 'without formulas', 'no need of formula', 'dont show formula'];
    foreach ($suppressFormulaPhrases as $sfp) {
        if (strpos($normQuery, $sfp) !== false) {
            $includeFormulas = false;
            $reply = "$gotIt I'll omit formulas and focus on concepts and practical examples.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'include_formulas' => false,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    $suppressExamplePhrases = ['no example', 'no examples', 'without example', 'without examples', 'no need of example', 'dont show example'];
    foreach ($suppressExamplePhrases as $sep) {
        if (strpos($normQuery, $sep) !== false) {
            $includeExamples = false;
            $reply = "$gotIt I'll omit examples and focus on core definitions and formulas.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'include_examples' => false,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    // =========================================================================
    // STAGE 3: Farewells, Greetings & Small Talk
    // =========================================================================
    $farewells = ['bye', 'byee', 'byeee', 'goodbye', 'good bye', 'see you', 'see ya', 'tata', 'take care', 'kelamburen', 'poyitu varen'];
    $isFarewell = in_array($normQuery, $farewells, true) || (count($cleanWords) <= 2 && in_array($normQuery, ['bye', 'goodbye', 'tata']));
    foreach ($farewells as $fw) {
        if ($normQuery === $fw || (count($cleanWords) <= 3 && strpos($normQuery, $fw) !== false)) {
            $isFarewell = true;
            break;
        }
    }
    if ($isFarewell) {
        $reply = ($preferredName !== '')
            ? "Okay bye, $preferredName! We'll continue tomorrow."
            : "Okay bye! We'll continue tomorrow.";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $reply,
                'paragraph2' => '',
                'answer' => $reply,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Identity & Persona
    $identityPhrases = [
        'who are you', 'what is your name', 'whats your name', 'tell me your name',
        'nee yaru', 'neenga yaru', 'un peru enna', 'unga peru enna', 'un per enna', 'unga per enna',
        'what can you do', 'how does this app work', 'how many subjects', 'how to use this app',
        'how can you help', 'how can you help me', 'what are your features', 'what do you do'
    ];
    foreach ($identityPhrases as $ip) {
        if ($normQuery === $ip || strpos($normQuery, $ip) !== false) {
            $idText = "I'm your study friend here to make learning easy! I can give you clear study notes, test you with interactive quizzes, explain any subject concept step-by-step, and clear your exam doubts whenever you need.";
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $idText,
                    'paragraph2' => '',
                    'answer' => $idText,
                    'matched_subject' => 'SYNAPSE AI',
                    'matched_chapter' => 'Identity & Persona',
                    'matched_topic' => 'Study Companion',
                    'confidence_score' => 100.0,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    // Wellbeing & Greeting Responses
    $wellBeingReply = "I'm doing great, thanks for asking! 😊 Ready to help you practice coding, SQL, AI, or aptitude. What would you like to learn today?";
    $greetingReply = "Hello! 👋 How can I help you with your placement prep today?";
    $gmReply = "Good morning! Ready to learn something exciting today? What subject are we tackling?";
    $gaReply = "Good afternoon! Hope you're having a productive day. What subject shall we explore?";
    $geReply = "Good evening! Let's do some focused study tonight. What can I help you understand?";
    $gnReply = "Good night! Rest well and keep learning tomorrow.";

    $smallTalk = [
        'how are you' => $wellBeingReply,
        'how are u' => $wellBeingReply,
        'how r you' => $wellBeingReply,
        'how r u' => $wellBeingReply,
        'hru' => $wellBeingReply,
        'hows it going' => $wellBeingReply,
        'epdi iruka' => $wellBeingReply,
        'epadi iruka' => $wellBeingReply,
        'epdi irukinga' => $wellBeingReply,
        'epadi irukinga' => $wellBeingReply,
        'good morning' => $gmReply,
        'good afternoon' => $gaReply,
        'good evening' => $geReply,
        'good night' => $gnReply,
        'gn' => $gnReply,
        'thank you' => ($preferredName !== '') ? "You're very welcome, $preferredName! Always happy to help. Let me know if you have any other doubts!" : "You're very welcome! Always happy to help. Let me know if you have any other doubts!",
        'thanks' => ($preferredName !== '') ? "You're very welcome, $preferredName! Keep up the great effort!" : "You're very welcome! Keep up the great effort!",
        'you are awesome' => ($preferredName !== '') ? "Thank you so much, $preferredName! You're awesome for putting in the effort to study. Let's keep it going!" : "Thank you so much! You're awesome for putting in the effort to study. Let's keep it going!",
        'you are great' => ($preferredName !== '') ? "Thank you, $preferredName! I'm here anytime you need a study boost." : "Thank you! I'm here anytime you need a study boost.",
        'i am bored' => "How about a quick 3-minute quiz or learning a fascinating fact in science or tech? Pick a subject and let's make it fun!",
        'motivate me' => "Every expert was once a beginner who refused to quit. Focus on mastering just one concept right now—progress adds up fast!",
        'who made you' => "I was built by the SYNAPSE AI team to be your personal tech career & placement study companion!",
        'are you smart' => "I know Python, SQL, Modern AI, and Aptitude inside and out, and my goal is helping you excel in technical placement exams and interviews!",
        'hello friend' => $greetingReply,
        'hi friend' => $greetingReply,
        'hi' => $greetingReply,
        'hello' => $greetingReply,
        'hey' => $greetingReply,
        'vanakkam' => $greetingReply,
        'namaste' => "Namaste! 🙏 How can I help you with your placement prep today?"
    ];

    $isQuestionStart = !empty($cleanWords) && in_array($cleanWords[0], ['what', 'who', 'how', 'why', 'when', 'where', 'which', 'explain', 'define'], true);
    foreach ($smallTalk as $key => $reply) {
        if ($normQuery === $key || (!$isQuestionStart && count($cleanWords) <= 3 && preg_match('/\b' . preg_quote($key, '/') . '\b/', $normQuery))) {
            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $reply,
                    'paragraph2' => '',
                    'answer' => $reply,
                    'matched_subject' => 'SYNAPSE AI',
                    'matched_chapter' => 'Conversational',
                    'matched_topic' => 'Small Talk',
                    'confidence_score' => 100.0,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    // =========================================================================
    // STAGE 3A: Direct Full-Form & Abbreviation Solver
    // =========================================================================
    $isAskingFullForm = strpos($normQuery, 'full form') !== false || strpos($normQuery, 'fullform') !== false ||
        strpos($normQuery, 'stands for') !== false || strpos($normQuery, 'stand for') !== false ||
        (strpos($normQuery, 'what is ') === 0 && (substr($normQuery, -10) === ' stand for' || substr($normQuery, -13) === ' abbreviation'));

    if ($isAskingFullForm) {
        $ffMap = [
            'ai' => ['acronym' => 'AI', 'full' => 'Artificial Intelligence', 'desc' => 'Artificial Intelligence is the simulation of human intelligence by computer systems, enabling machines to learn from experience, reason, and solve complex problems autonomously.', 'sub' => 'AI & Modern Tech Concepts'],
            'sql' => ['acronym' => 'SQL', 'full' => 'Structured Query Language', 'desc' => 'Structured Query Language is the standard domain-specific language used for storing, manipulating, querying, and managing relational databases.', 'sub' => 'SQL & Database Management'],
            'dbms' => ['acronym' => 'DBMS', 'full' => 'Database Management System', 'desc' => 'A Database Management System is system software for creating, storing, managing, and retrieving structured data efficiently from databases.', 'sub' => 'SQL & Database Management'],
            'rdbms' => ['acronym' => 'RDBMS', 'full' => 'Relational Database Management System', 'desc' => 'A Relational Database Management System is a database management system based on the relational model, storing data in tables of rows and columns with foreign key relations.', 'sub' => 'SQL & Database Management'],
            'oop' => ['acronym' => 'OOP', 'full' => 'Object-Oriented Programming', 'desc' => 'Object-Oriented Programming is a programming paradigm based on the concept of "objects" containing data fields and code methods, built on Encapsulation, Abstraction, Inheritance, and Polymorphism.', 'sub' => 'Python & Coding Logic'],
            'oops' => ['acronym' => 'OOPS', 'full' => 'Object-Oriented Programming System', 'desc' => 'Object-Oriented Programming System is a programming paradigm structured around reusable objects and classes, providing modularity and real-world domain modeling.', 'sub' => 'Python & Coding Logic'],
            'api' => ['acronym' => 'API', 'full' => 'Application Programming Interface', 'desc' => 'An Application Programming Interface is a set of defined rules and protocols that allow different software applications to communicate and exchange data with each other.', 'sub' => 'AI & Modern Tech Concepts'],
            'ram' => ['acronym' => 'RAM', 'full' => 'Random Access Memory', 'desc' => 'Random Access Memory is volatile system memory that provides fast read and write access for programs actively being executed by the CPU.', 'sub' => 'Aptitude & Interview Prep'],
            'rom' => ['acronym' => 'ROM', 'full' => 'Read-Only Memory', 'desc' => 'Read-Only Memory is non-volatile memory that permanently stores firmware and boot instructions required to start up computing hardware.', 'sub' => 'Aptitude & Interview Prep'],
            'http' => ['acronym' => 'HTTP', 'full' => 'Hypertext Transfer Protocol', 'desc' => 'Hypertext Transfer Protocol is the foundational application-layer protocol used for transmitting hypermedia documents, such as HTML web pages, across the World Wide Web.', 'sub' => 'AI & Modern Tech Concepts'],
            'https' => ['acronym' => 'HTTPS', 'full' => 'Hypertext Transfer Protocol Secure', 'desc' => 'Hypertext Transfer Protocol Secure is an extension of HTTP encrypted using Transport Layer Security (TLS/SSL) for secure bidirectional communication over networks.', 'sub' => 'AI & Modern Tech Concepts'],
            'rag' => ['acronym' => 'RAG', 'full' => 'Retrieval-Augmented Generation', 'desc' => 'Retrieval-Augmented Generation is an AI architecture that enhances Large Language Models by dynamically retrieving relevant facts from an external knowledge base before generating responses.', 'sub' => 'AI & Modern Tech Concepts'],
            'llm' => ['acronym' => 'LLM', 'full' => 'Large Language Model', 'desc' => 'A Large Language Model is an advanced deep learning transformer neural network trained on massive datasets to understand, summarize, and generate human-like text and code.', 'sub' => 'AI & Modern Tech Concepts'],
            'llms' => ['acronym' => 'LLMs', 'full' => 'Large Language Models', 'desc' => 'Large Language Models are deep learning transformer models trained on billions of parameters to comprehend, reason, and generate human-like language across tasks.', 'sub' => 'AI & Modern Tech Concepts'],
            'cpu' => ['acronym' => 'CPU', 'full' => 'Central Processing Unit', 'desc' => 'The Central Processing Unit is the primary hardware component that interprets, processes, and executes arithmetic, logical, and control instructions within a computer.', 'sub' => 'Aptitude & Interview Prep'],
            'gpu' => ['acronym' => 'GPU', 'full' => 'Graphics Processing Unit', 'desc' => 'A Graphics Processing Unit is a specialized parallel processor designed to rapidly manipulate memory and accelerate image rendering, 3D graphics, and deep neural network matrix computations.', 'sub' => 'AI & Modern Tech Concepts'],
            'acid' => ['acronym' => 'ACID', 'full' => 'Atomicity, Consistency, Isolation, Durability', 'desc' => 'ACID is a set of four critical properties that guarantee database transactions are processed reliably, maintaining data integrity even during system failures.', 'sub' => 'SQL & Database Management'],
            'ddl' => ['acronym' => 'DDL', 'full' => 'Data Definition Language', 'desc' => 'Data Definition Language comprises SQL commands (such as CREATE, ALTER, DROP, and TRUNCATE) that define and modify the schema structure of database objects.', 'sub' => 'SQL & Database Management'],
            'dml' => ['acronym' => 'DML', 'full' => 'Data Manipulation Language', 'desc' => 'Data Manipulation Language consists of SQL commands (such as INSERT, UPDATE, and DELETE) used for managing and modifying the data stored within database tables.', 'sub' => 'SQL & Database Management'],
            'dql' => ['acronym' => 'DQL', 'full' => 'Data Query Language', 'desc' => 'Data Query Language consists of SQL commands (primarily SELECT) used to query, retrieve, and filter data from database tables without modifying them.', 'sub' => 'SQL & Database Management'],
            'tcl' => ['acronym' => 'TCL', 'full' => 'Transaction Control Language', 'desc' => 'Transaction Control Language consists of SQL commands (such as COMMIT, ROLLBACK, and SAVEPOINT) used to manage transactions and maintain database consistency.', 'sub' => 'SQL & Database Management'],
            'dcl' => ['acronym' => 'DCL', 'full' => 'Data Control Language', 'desc' => 'Data Control Language comprises SQL commands (such as GRANT and REVOKE) that control access privileges and security permissions in a database system.', 'sub' => 'SQL & Database Management'],
            'dsa' => ['acronym' => 'DSA', 'full' => 'Data Structures and Algorithms', 'desc' => 'Data Structures and Algorithms is the fundamental computer science discipline focusing on organizing data efficiently and designing step-by-step computational procedures to solve problems.', 'sub' => 'Python & Coding Logic'],
            'rest' => ['acronym' => 'REST', 'full' => 'Representational State Transfer', 'desc' => 'Representational State Transfer is an architectural style for networked systems using stateless HTTP operations (GET, POST, PUT, DELETE) to manage resources represented in formats like JSON.', 'sub' => 'AI & Modern Tech Concepts'],
            'json' => ['acronym' => 'JSON', 'full' => 'JavaScript Object Notation', 'desc' => 'JavaScript Object Notation is a lightweight, human-readable, language-independent data-interchange format structured in key-value pairs and arrays.', 'sub' => 'Python & Coding Logic'],
            'jvm' => ['acronym' => 'JVM', 'full' => 'Java Virtual Machine', 'desc' => 'The Java Virtual Machine is an abstract computing machine that enables a computer to execute compiled Java bytecode, providing platform independence across operating systems.', 'sub' => 'Aptitude & Interview Prep'],
            'jdk' => ['acronym' => 'JDK', 'full' => 'Java Development Kit', 'desc' => 'The Java Development Kit is a comprehensive software development environment that includes the compiler (javac), tools, and runtime environment needed to develop Java applications.', 'sub' => 'Aptitude & Interview Prep'],
            'jre' => ['acronym' => 'JRE', 'full' => 'Java Runtime Environment', 'desc' => 'The Java Runtime Environment is the software package containing the JVM, core class libraries, and supporting files required to run Java applications.', 'sub' => 'Aptitude & Interview Prep'],
            'os' => ['acronym' => 'OS', 'full' => 'Operating System', 'desc' => 'An Operating System is system software that manages computer hardware, memory, process execution, and system resources while providing common services for application programs.', 'sub' => 'Aptitude & Interview Prep'],
            'lan' => ['acronym' => 'LAN', 'full' => 'Local Area Network', 'desc' => 'A Local Area Network is a computer network that interconnects computers within a limited geographical area, such as a school, laboratory, office building, or home.', 'sub' => 'AI & Modern Tech Concepts'],
            'wan' => ['acronym' => 'WAN', 'full' => 'Wide Area Network', 'desc' => 'A Wide Area Network is a telecommunications network that extends over a large geographic distance, often connecting multiple smaller networks like LANs across cities or countries.', 'sub' => 'AI & Modern Tech Concepts'],
            'ip' => ['acronym' => 'IP', 'full' => 'Internet Protocol', 'desc' => 'Internet Protocol is the principal network-layer communications protocol in the Internet protocol suite for relaying datagrams across network boundaries using IP addresses.', 'sub' => 'AI & Modern Tech Concepts'],
            'tcp' => ['acronym' => 'TCP', 'full' => 'Transmission Control Protocol', 'desc' => 'Transmission Control Protocol is a reliable, connection-oriented transport-layer protocol that ensures complete, sequenced, and error-checked delivery of byte streams between hosts.', 'sub' => 'AI & Modern Tech Concepts'],
            'udp' => ['acronym' => 'UDP', 'full' => 'User Datagram Protocol', 'desc' => 'User Datagram Protocol is a lightweight, connectionless transport-layer protocol prioritizing low-latency transmission over delivery guarantees, commonly used in streaming and gaming.', 'sub' => 'AI & Modern Tech Concepts'],
            'dns' => ['acronym' => 'DNS', 'full' => 'Domain Name System', 'desc' => 'The Domain Name System is the hierarchical naming system that translates human-readable domain names into numerical IP addresses needed to locate network services.', 'sub' => 'AI & Modern Tech Concepts'],
            'ml' => ['acronym' => 'ML', 'full' => 'Machine Learning', 'desc' => 'Machine Learning is a subset of artificial intelligence where computer algorithms learn patterns directly from data to make predictions or decisions without explicit programming.', 'sub' => 'AI & Modern Tech Concepts'],
            'dl' => ['acronym' => 'DL', 'full' => 'Deep Learning', 'desc' => 'Deep Learning is a specialized branch of machine learning based on multi-layered artificial neural networks capable of learning hierarchical feature representations from large-scale data.', 'sub' => 'AI & Modern Tech Concepts'],
            'nlp' => ['acronym' => 'NLP', 'full' => 'Natural Language Processing', 'desc' => 'Natural Language Processing is a field of artificial intelligence and computational linguistics focused on enabling computers to understand, interpret, and generate human language.', 'sub' => 'AI & Modern Tech Concepts']
        ];

        foreach ($cleanWords as $w) {
            if (isset($ffMap[$w])) {
                $item = $ffMap[$w];
                $reply = "**{$item['acronym']} stands for {$item['full']}.**\n\n{$item['desc']}";
                echo json_encode([
                    'status' => 'success',
                    'success' => true,
                    'data' => [
                        'question' => $question,
                        'paragraph1' => $reply,
                        'paragraph2' => '',
                        'answer' => $reply,
                        'matched_subject' => $item['sub'],
                        'matched_chapter' => 'Fundamentals',
                        'matched_topic' => "{$item['acronym']} Full Form",
                        'confidence_score' => 100.0,
                        'tutor_name' => 'SYNAPSE AI',
                        'created_at' => date('Y-m-d H:i:s')
                    ]
                ]);
                exit();
            }
        }
    }

    // =========================================================================
    // STAGE 3B: Dynamic SQL Query Generator
    // =========================================================================
    $cleanSql = preg_replace([
        '/\bcrete\b/', '/\bwnat\b/', '/\bdelet\b/', '/\btabl\b/', '/\bquerry\b/',
        '/\bquerey\b/', '/\binser\b/', '/\budpate\b/', '/\bslect\b/', '/\bselct\b/'
    ], [
        'create', 'want', 'delete', 'table', 'query',
        'query', 'insert', 'update', 'select', 'select'
    ], $normQuery);

    // Extract table name
    $tableName = 'students';
    if (preg_match('/(?:create|insert\s+into|update|delete\s+from|alter\s+table|drop\s+table|truncate\s+table|table)\s+(?:a\s+|new\s+|the\s+)?([a-zA-Z0-9_]+)\s+table/i', $cleanSql, $tm)) {
        $candidate = strtolower(trim($tm[1]));
        if (strlen($candidate) >= 3 && !in_array($candidate, ['new', 'table', 'database', 'query', 'create', 'insert', 'update', 'delete'], true)) {
            $tableName = $candidate;
        }
    } elseif (preg_match('/(?:into|from)\s+([a-zA-Z0-9_]+)/i', $cleanSql, $tm)) {
        $candidate = strtolower(trim($tm[1]));
        if (strlen($candidate) >= 3 && !in_array($candidate, ['table', 'database', 'query'], true)) {
            $tableName = $candidate;
        }
    }

    // 1. "what is query"
    if ($cleanSql === 'what is query' || $cleanSql === 'what is a query' || $cleanSql === 'define query' || $cleanSql === 'what query' || $cleanSql === 'query definition') {
        $reply = "An **SQL Query** is a formal declarative command or instruction sent to a Relational Database Management System (RDBMS) to perform operations on structured data, such as retrieving, inserting, updating, or deleting records.\n\n" .
            "* **Core SQL Query Categories:**\n" .
            "• **DQL (Data Query Language):** `SELECT` statements to query, filter, aggregate, and project table data.\n" .
            "• **DML (Data Manipulation Language):** `INSERT`, `UPDATE`, `DELETE` to modify row-level records.\n" .
            "• **DDL (Data Definition Language):** `CREATE`, `ALTER`, `DROP`, `TRUNCATE` to define and modify table schema objects.\n" .
            "• **TCL & DCL:** `COMMIT`, `ROLLBACK`, `GRANT`, `REVOKE` for transaction durability and access security.";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $reply,
                'paragraph2' => '',
                'answer' => $reply,
                'matched_subject' => 'SQL & Database Management',
                'matched_chapter' => 'SQL Fundamentals',
                'matched_topic' => 'SQL Query Fundamentals',
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // 2. 2nd highest salary
    if (strpos($cleanSql, 'second highest salary') !== false || strpos($cleanSql, '2nd highest salary') !== false || strpos($cleanSql, 'nth highest salary') !== false || strpos($cleanSql, '2nd highest') !== false) {
        $reply = "Here are the top 2 SQL queries to find the **Second Highest Salary** (Most Frequent Placement Interview Question):\n\n" .
            "```sql\n" .
            "-- Method 1: Subquery (ANSI Standard SQL - Supported by all RDBMS)\n" .
            "SELECT MAX(salary) AS second_highest_salary\n" .
            "FROM employees\n" .
            "WHERE salary < (SELECT MAX(salary) FROM employees);\n\n" .
            "-- Method 2: LIMIT & OFFSET (MySQL, PostgreSQL, SQLite)\n" .
            "SELECT DISTINCT salary\n" .
            "FROM employees\n" .
            "ORDER BY salary DESC\n" .
            "LIMIT 1 OFFSET 1;\n" .
            "```\n\n" .
            "* **Interview Key Points:**\n" .
            "• Method 1 filters out the global maximum salary, then picks the highest remaining value.\n" .
            "• Method 2 sorts unique salaries in descending order, skips the first highest (`OFFSET 1`), and takes the next (`LIMIT 1`). Use `DISTINCT` to handle duplicate salaries correctly!";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $reply,
                'paragraph2' => '',
                'answer' => $reply,
                'matched_subject' => 'SQL & Database Management',
                'matched_chapter' => 'Advanced Queries',
                'matched_topic' => 'Second Highest Salary Query',
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // 3. CREATE TABLE
    $isCreateTable = (strpos($cleanSql, 'create') !== false && strpos($cleanSql, 'table') !== false) ||
        strpos($cleanSql, 'new table') !== false || strpos($cleanSql, 'create student table') !== false ||
        (strpos($cleanSql, 'how to create') !== false && (strpos($cleanSql, 'table') !== false || strpos($cleanSql, 'database') !== false)) ||
        strpos($cleanSql, 'query for create') !== false || strpos($cleanSql, 'query to create') !== false;
    if ($isCreateTable && strpos($cleanSql, 'alter') === false && strpos($cleanSql, 'drop') === false) {
        $reply = "Here is the standard SQL query to create the **`$tableName`** table:\n\n" .
            "```sql\n" .
            "CREATE TABLE $tableName (\n" .
            "    id INT PRIMARY KEY AUTO_INCREMENT,\n" .
            "    name VARCHAR(100) NOT NULL,\n" .
            "    email VARCHAR(100) UNIQUE,\n" .
            "    marks INT,\n" .
            "    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP\n" .
            ");\n" .
            "```\n\n" .
            "* **Query Breakdown:**\n" .
            "• **`id INT PRIMARY KEY AUTO_INCREMENT`**: Unique identifier for each record that auto-increments by 1.\n" .
            "• **`name VARCHAR(100) NOT NULL`**: Mandatory name attribute supporting up to 100 characters; cannot be NULL.\n" .
            "• **`email VARCHAR(100) UNIQUE`**: Guarantees no two records can store duplicate email addresses.\n" .
            "• **`marks INT`**: Integer column to store scores or grades.\n" .
            "• **`created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP`**: Automatically timestamps record creation.";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $reply,
                'paragraph2' => '',
                'answer' => $reply,
                'matched_subject' => 'SQL & Database Management',
                'matched_chapter' => 'DDL Commands',
                'matched_topic' => 'CREATE TABLE Syntax',
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // 4. DELETE
    if (strpos($cleanSql, 'delete query') !== false || strpos($cleanSql, 'how to delete') !== false || (strpos($cleanSql, 'delete') !== false && strpos($cleanSql, 'table') !== false && strpos($cleanSql, 'truncate') === false)) {
        $reply = "Here is the SQL query to delete a record from **`$tableName`**:\n\n" .
            "```sql\n" .
            "DELETE FROM $tableName\n" .
            "WHERE id = 1;\n" .
            "```\n\n" .
            "* **DELETE vs TRUNCATE vs DROP (Important Placement Concept):**\n" .
            "• **`DELETE`**: DML command. Deletes specific rows identified by `WHERE`. Can be rolled back inside transactions. Slower on large tables.\n" .
            "• **`TRUNCATE`**: DDL command. Empties all rows instantly and resets the `AUTO_INCREMENT` counter to 1. Cannot be filtered by `WHERE` and cannot be rolled back.\n" .
            "• **`DROP`**: DDL command. Destroys the table schema, indexes, constraints, and all data permanently from the database.";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $reply,
                'paragraph2' => '',
                'answer' => $reply,
                'matched_subject' => 'SQL & Database Management',
                'matched_chapter' => 'DML Commands',
                'matched_topic' => 'DELETE Statement',
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // =========================================================================
    // STAGE 3B: Smart Code & Query Helper
    // =========================================================================
    $isQuestion = preg_match('/^(?:what is|what are|what|explain|tell me about|define|how does|why is|why|difference between|give me|show me|how to|how do|i want|can you|provide)/i', $question);
    if (!$isQuestion) {
        // Detect SQL Query (must look like actual SQL code, not natural language question)
        if (preg_match('/(?i)\b(SELECT\s+[\s\S]*?\s+FROM|INSERT\s+INTO\s+[a-zA-Z0-9_]+|UPDATE\s+[a-zA-Z0-9_]+\s+SET|DELETE\s+FROM\s+[a-zA-Z0-9_]+|CREATE\s+TABLE\s+[a-zA-Z0-9_]+)\b/', $question)) {
            $hasJoin = stripos($question, 'join') !== false;
            $hasGroupBy = stripos($question, 'group by') !== false;
            $hasHaving = stripos($question, 'having') !== false;
            $hasOrderBy = stripos($question, 'order by') !== false;
            $hasWhere = stripos($question, 'where') !== false;

            $bd = ["1. **Operation & Target Table:** Executes structured relational operation against database tables."];
            if ($hasJoin) $bd[] = "2. **Join Strategy:** Combines records across multiple tables using foreign key/relational predicates.";
            if ($hasWhere) $bd[] = "3. **Row Filtering (WHERE):** Filters rows before aggregation or projection.";
            if ($hasGroupBy) $bd[] = "4. **Aggregation (GROUP BY):** Groups matched rows into summary buckets applying aggregate metrics.";
            if ($hasHaving) $bd[] = "5. **Post-Aggregation Filter (HAVING):** Prunes aggregated groups based on summary thresholds.";
            if ($hasOrderBy) $bd[] = "6. **Projection & Sorting (ORDER BY):** Emits final selected attributes ordered by designated columns.";

            $timeComp = ($hasJoin && !$hasWhere)
                ? "O(M * N) worst-case without indexes (Hash/Merge join); O(M + N) with indexed join keys."
                : (($hasOrderBy && $hasGroupBy) ? "O(N log N) due to filesort / temporary table sorting." : ($hasWhere ? "O(log N) for B-Tree index range scans; O(N) for full table scans." : "O(N) sequential table scan."));
            $spaceComp = ($hasGroupBy || $hasOrderBy || $hasJoin) ? "O(K) auxiliary buffer memory for hash aggregation tables and sorting buffers." : "O(1) streaming cursor memory.";
            $edgeCases = "• **NULL Semantics:** In SQL, NULL = NULL evaluates to UNKNOWN, causing unexpected row omission in INNER JOINs.\n• **Cartesian Explosion:** Missing or non-unique JOIN conditions will trigger an accidental CROSS JOIN producing excessive rows.\n• **WHERE vs ON in OUTER JOINs:** Placing filters in the WHERE clause instead of ON turns a LEFT JOIN into an INNER JOIN.\n• **Aggregation on Empty Sets:** COUNT(*) returns 0, whereas SUM() and AVG() return NULL when 0 rows match.";

            $p1 = "* **SQL Query Logic Breakdown:**\n" . implode("\n", $bd);
            $p2 = "* **Time & Space Complexity:**\n• Time Complexity: $timeComp\n• Space Complexity: $spaceComp\n\n* **Placement Interview Edge Cases:**\n$edgeCases";

            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $p1,
                    'paragraph2' => $p2,
                    'answer' => $p1 . "\n\n" . $p2,
                    'matched_subject' => 'SQL & Database Management',
                    'matched_chapter' => 'Code & Query Helper',
                    'matched_topic' => 'SQL Query Analysis',
                    'confidence_score' => 99.0,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }

        // Detect Python Code
        $pythonMarkers = ['def ', 'class ', 'while ', 'try:', 'except ', 'lambda ', 'with open', 'import ', 'return ', 'yield '];
        $hasPython = false;
        foreach ($pythonMarkers as $pm) {
            if (stripos($question, $pm) !== false) {
                $hasPython = true;
                break;
            }
        }
        if (!$hasPython && preg_match('/\bfor\s+[a-zA-Z_]\w*\s+in\b/i', $question)) {
            $hasPython = true;
        }
        if (!$hasPython && (strpos($question, ' = [') !== false || strpos($question, ' = {') !== false || (substr_count($question, "\n") >= 1 && strpos($question, ':') !== false))) {
            $hasPython = true;
        }

        if ($hasPython && stripos($question, 'SELECT') === false) {
            $hasNested = preg_match('/for\s+.*?:[\s\S]*?for\s+.*?:/i', $question) || preg_match('/while\s+.*?:[\s\S]*?while\s+.*?:/i', $question);
            $hasSingle = stripos($question, 'for ') !== false || stripos($question, 'while ') !== false;
            $hasSorting = stripos($question, '.sort(') !== false || stripos($question, 'sorted(') !== false;
            $hasRecursion = preg_match('/def\s+(\w+)[\s\S]*?\1\s*\(/i', $question);
            $hasDict = stripos($question, 'dict(') !== false || stripos($question, 'set(') !== false || strpos($question, '{') !== false;

            $bd = ["1. **Declaration & Input Handling:** Prepares variables and validates function/block arguments."];
            if ($hasSingle || $hasNested) $bd[] = "2. **Iterative Traversal:** Loops through sequence elements maintaining state counters or pointers.";
            if ($hasDict) $bd[] = "3. **Hashing & Fast Lookup:** Utilizes hash table operations for O(1) average lookup/insert.";
            if ($hasRecursion) $bd[] = "4. **Recursive Call Stack:** Breaks problem down into smaller self-similar subproblems with base cases.";
            if (stripos($question, 'return ') !== false || stripos($question, 'yield ') !== false) $bd[] = "5. **Result Emission:** Returns calculated result or yields generator stream to caller.";

            $timeComp = $hasNested ? "O(N²) quadratic time due to nested loop iteration over data." : ($hasSorting ? "O(N log N) using Python's Timsort algorithm." : ($hasRecursion ? "O(2ⁿ) if un-memoized tree recursion; O(N) with dynamic programming / memoization." : ($hasSingle ? "O(N) linear time passing through the collection once." : "O(1) constant time execution.")));
            $spaceComp = $hasRecursion ? "O(D) call stack frame space, where D is maximum recursion depth." : ($hasDict ? "O(N) auxiliary space storing unique keys/elements." : "O(1) auxiliary space modifying or evaluating variables in-place.");
            $edgeCases = "• **Empty / None Inputs:** Check for `if not data: return ...` before accessing index 0 to avoid IndexError.\n• **Default Mutable Argument Anti-Pattern:** Avoid `def func(lst=[])`; default lists persist mutations across calls.\n• **Integer Division & Rounding:** Python 3 `/` returns float; use `//` for integer truncation in placement math.\n• **Off-by-One in Ranges:** Remember range(start, end) is exclusive of end.";

            $p1 = "* **Python Code Logic Breakdown:**\n" . implode("\n", $bd);
            $p2 = "* **Time & Space Complexity:**\n• Time Complexity: $timeComp\n• Space Complexity: $spaceComp\n\n* **Placement Interview Edge Cases:**\n$edgeCases";

            echo json_encode([
                'status' => 'success',
                'success' => true,
                'data' => [
                    'question' => $question,
                    'paragraph1' => $p1,
                    'paragraph2' => $p2,
                    'answer' => $p1 . "\n\n" . $p2,
                    'matched_subject' => 'Python & Coding Logic',
                    'matched_chapter' => 'Code & Query Helper',
                    'matched_topic' => 'Python Code Analysis',
                    'confidence_score' => 99.0,
                    'tutor_name' => 'SYNAPSE AI',
                    'created_at' => date('Y-m-d H:i:s')
                ]
            ]);
            exit();
        }
    }

    // =========================================================================
    // STAGE 4: Explicit Out-of-Scope & Casual Slang Guardrails
    // =========================================================================
    $outOfScopePhrases = [
        'can you eat', 'do you eat', 'what do you eat', 'who is rajini', 'who is rajinikanth',
        'rajini', 'rajinikanth', 'kamal', 'vijay', 'thalapathy', 'ajith', 'thala', 'suriya',
        'dhanush', 'simbu', 'sivakarthikeyan', 'actor', 'actress', 'movie', 'movies', 'cinema',
        'box office', 'song', 'songs', 'cricket', 'recipe', 'food', 'cook', 'cooking',
        'girlfriend', 'boyfriend', 'marry me', 'do you love me', 'joke', 'jokes', 'politics'
    ];
    $isDirectOutOfScope = false;
    foreach ($outOfScopePhrases as $op) {
        if ($normQuery === $op || strpos($normQuery, $op) !== false) {
            if ($op === 'food' && (strpos($normQuery, 'food chain') !== false || strpos($normQuery, 'nutrition') !== false)) {
                continue;
            }
            $isDirectOutOfScope = true;
            break;
        }
    }
    if ($isDirectOutOfScope) {
        $boundary = "That falls outside my placement and technical scope. I'm SYNAPSE AI—built specifically to help you master Python, SQL, Modern AI concepts, and Placement Aptitude!";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $boundary,
                'paragraph2' => '',
                'answer' => $boundary,
                'matched_subject' => null,
                'matched_chapter' => null,
                'matched_topic' => null,
                'confidence_score' => 100.0,
                'is_out_of_scope' => true,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Casual Slang Guardrail ("bhai", "bro", "machan", "hm")
    $casualSlang = ['bhai', 'bro', 'brother', 'machan', 'machi', 'thala', 'mapla', 'nanba', 'dost', 'hm', 'hmm', 'hmmm', 'da', 'di', 'pa', 'ah', 'k', 'kk', 'lol', 'wat', 'huh', 'y', 'enna'];
    $isSlang = false;
    if (count($cleanWords) <= 2) {
        foreach ($cleanWords as $cw) {
            if (in_array($cw, $casualSlang, true)) {
                $isSlang = true;
                break;
            }
        }
    }
    if ($isSlang) {
        if ($consecutiveUnclear >= 1) {
            $unclearReply = ($preferredName !== '')
                ? "I don't know about that, $preferredName. Please ask something related to your subjects, study notes, or quizzes."
                : "I don't know about that. Please ask something related to your subjects, study notes, or quizzes.";
        } else {
            $unclearReply = ($preferredName !== '')
                ? "I didn't understand that, $preferredName. Could you please explain clearly which subject or topic you need help with?"
                : "I didn't understand that. Could you please explain clearly which subject or topic you need help with?";
        }
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $unclearReply,
                'paragraph2' => '',
                'answer' => $unclearReply,
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // =========================================================================
    // STAGE 4A: Dedicated Coding & Python Logic Intent (ChatGPT / Gemini Grade)
    // =========================================================================
    $hasPrintOrProgram = (strpos($normQuery, 'print') !== false || strpos($normQuery, 'program') !== false);
    $isGeneralCodingLogic = !$hasPrintOrProgram && (
        (strpos($normQuery, 'coding logic') !== false) ||
        (strpos($normQuery, 'python logic') !== false) ||
        (strpos($normQuery, 'programming logic') !== false) ||
        (strpos($normQuery, 'python') !== false && (strpos($normQuery, 'logic') !== false || strpos($normQuery, 'basics') !== false)) ||
        in_array($normQuery, [
            'give me python and coding logic', 'python and coding logic', 'give me python logic',
            'give me coding logic', 'teach me python', 'python basics', 'python programming',
            'python coding', 'how to write logic', 'coding logic in python', 'python logic examples',
            'give me python', 'tell me python and coding logic', 'explain python and coding logic',
            'show me python and coding logic', 'give me pyhon and coding logic', 'pyhon and coding logic'
        ], true) ||
        (strpos($normQuery, 'logic') !== false && strpos($normQuery, 'code') !== false)
    );

    if ($isGeneralCodingLogic) {
        $p1 = "### 🐍 Mastering Python & Coding Logic\n" .
            "*Python & Coding Logic · Foundational Problem Solving*\n\n" .
            "Coding logic is the thought process of breaking down a real-world objective into deterministic algorithmic steps that a computer can execute reliably and efficiently. In Python, constructing solid coding logic relies on **4 Core Structural Patterns**:\n\n" .
            "#### 1. Conditional & Decision-Making Logic (Control Flow)\n" .
            "Branching execution paths based on evaluated boolean expressions.\n\n" .
            "```python\n" .
            "def evaluate_candidate(tech_score: int, dsa_rounds: int) -> str:\n" .
            "    \"\"\"Evaluates placement interview outcome.\"\"\"\n" .
            "    if tech_score >= 85 and dsa_rounds >= 2:\n" .
            "        return \"Tier 1: SDE-1 Selected 🚀\"\n" .
            "    elif tech_score >= 70 or dsa_rounds >= 1:\n" .
            "        return \"Shortlisted: Second Technical Round\"\n" .
            "    else:\n" .
            "        return \"Needs Practice: Review Core Micro-Lessons\"\n\n" .
            "print(evaluate_candidate(88, 2))  # Tier 1: SDE-1 Selected 🚀\n" .
            "```\n\n" .
            "#### 2. Iteration & Data Transformation Logic (Loops & Accumulators)\n" .
            "Processing sequences cleanly with minimal time and memory overhead.\n\n" .
            "```python\n" .
            "# Filtering and transforming data in O(N) linear time\n" .
            "raw_salaries = [6, 12, 18, 8, 24, 15, 30]\n\n" .
            "# Idiomatic List Comprehension: O(N) Time\n" .
            "high_packages = [pkg * 1.15 for pkg in raw_salaries if pkg >= 12]\n" .
            "print(\"Adjusted High Packages:\", [round(p, 1) for p in high_packages])\n" .
            "# Output: [13.8, 20.7, 27.6, 17.2, 34.5]\n" .
            "```";

        $p2 = "#### 3. Algorithmic Hash-Map Logic (Frequency & Lookup Pattern)\n" .
            "Using dictionaries for amortized O(1) constant-time lookup and element tracking.\n\n" .
            "```python\n" .
            "def first_unique_char(s: str) -> str:\n" .
            "    \"\"\"Finds first non-repeating character in O(N) time.\"\"\"\n" .
            "    freq = {}\n" .
            "    for char in s:\n" .
            "        freq[char] = freq.get(char, 0) + 1\n" .
            "        \n" .
            "    for char in s:\n" .
            "        if freq[char] == 1:\n" .
            "            return char\n" .
            "    return \"None\"\n\n" .
            "print(\"First unique in 'swiss':\", first_unique_char(\"swiss\"))  # 'w'\n" .
            "```\n\n" .
            "#### 4. The 4 Golden Rules of Writing Coding Logic in Placement Interviews\n" .
            "1. **Understand Before Typing:** Clearly identify the input types, expected output, and edge cases (e.g., empty lists, negatives, single elements) before writing code.\n" .
            "2. **Decompose Problems:** Break complex tasks into smaller helper functions with a single responsibility.\n" .
            "3. **Trace with a Dry Run:** Manually trace your variables with a small sample input (e.g. `[1, 2, 3]`) across loop iterations to verify boundary conditions.\n" .
            "4. **Optimize Complexity:** Strive for O(N) or O(N log N) time complexity rather than nested brute-force O(N^2) loops.\n\n" .
            "*💡 What specific coding problem or logic would you like to build next? (e.g., Two Pointers, String Reversal, Binary Search, Palindrome, or Recursion?)*";

        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $p1,
                'paragraph2' => $p2,
                'answer' => $p1 . "\n\n" . $p2,
                'matched_subject' => 'Python & Coding Logic',
                'matched_chapter' => 'Algorithmic Problem Solving',
                'matched_topic' => 'Python & Coding Logic Principles',
                'confidence_score' => 99.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // =========================================================================
    // STAGE 4.5: Deep Technical Knowledge Base & Weighted Intent Scoring Engine
    // (150+ Deep Technical Topics Across All 8 Placement Subjects - 100% Self-Contained)
    // =========================================================================
    $cleanQuery = trim(preg_replace('/[^a-zA-Z0-9+\-=><\s]/', ' ', $normQuery));
    $cleanWords = array_values(array_filter(explode(' ', $cleanQuery)));

    $intentModifier = 'STANDARD';
    if (
        strpos($normQuery, 'definition only') !== false || strpos($normQuery, 'only definition') !== false ||
        strpos($normQuery, 'just definition') !== false || strpos($normQuery, '1 line') !== false ||
        strpos($normQuery, 'one line') !== false || strpos($normQuery, 'in short') !== false ||
        strpos($normQuery, 'shortly') !== false || strpos($normQuery, 'briefly') !== false ||
        strpos($normQuery, 'crisp definition') !== false ||
        (strpos($normQuery, 'i want') !== false && strpos($normQuery, 'definition') !== false && strpos($normQuery, 'example') === false) ||
        (strpos($normQuery, 'definition') !== false && strpos($normQuery, 'only') !== false)
    ) {
        $intentModifier = 'DEFINITION_ONLY';
    } elseif (
        strpos($normQuery, ' vs ') !== false || strpos($normQuery, 'versus') !== false ||
        strpos($normQuery, 'difference between') !== false || strpos($normQuery, 'differences between') !== false ||
        strpos($normQuery, 'compare ') !== false || strpos($normQuery, 'comparison between') !== false
    ) {
        $intentModifier = 'DIFFERENCE';
    } elseif (
        strpos($normQuery, 'query for') !== false || strpos($normQuery, 'give me query') !== false ||
        strpos($normQuery, 'syntax') !== false || strpos($normQuery, 'how to create') !== false ||
        strpos($normQuery, 'how to write') !== false || strpos($normQuery, 'how to make') !== false ||
        strpos($normQuery, 'code for') !== false || strpos($normQuery, 'code snippet') !== false ||
        strpos($normQuery, 'write query') !== false || strpos($normQuery, 'write a query') !== false ||
        strpos($normQuery, 'create query') !== false || strpos($normQuery, 'syntax for') !== false ||
        strpos($normQuery, 'query to') !== false ||
        (strpos($normQuery, 'how to') !== false && strpos($normQuery, 'work') === false) ||
        (strpos($normQuery, 'query') !== false && strpos($normQuery, 'what is query') === false && strpos($normQuery, 'define query') === false && strpos($normQuery, 'what query') === false)
    ) {
        $intentModifier = 'SYNTAX_OR_CODE';
    }

    $deepTopics = [
        [
            'id' => 'sql_database_dbms',
            'subject' => 'SQL & Database Management',
            'chapter' => 'Database Fundamentals',
            'topic' => 'Database & DBMS Architecture',
            'primaryKeywords' => ['database', 'databases', 'dbms', 'rdbms', 'what is database', 'database definition', 'define database', 'what is dbms', 'database definition only', 'i want database definition only'],
            'secondaryKeywords' => ['relational', 'storage', 'data storage', 'acid', 'mysql', 'postgresql'],
            'crispDefinition' => 'A **Database** is an organized, structured collection of electronically stored data designed for rapid search, retrieval, and updates. A **Database Management System (DBMS)** is system software (e.g. MySQL, PostgreSQL, Oracle) that serves as the interface between the database, users, and application programs, guaranteeing data security, integrity, and concurrent transaction control.',
            'keyPoints' => "• **Structured Storage:** Tables organize data into rows (records/tuples) and columns (attributes/fields).\n• **ACID Compliance:** Ensures reliable transaction processing even in the event of hardware failure.\n• **DBMS vs File System:** Prevents data redundancy, eliminates inconsistent states, and enforces multi-user access control.",
            'codeExample' => "```sql\n-- Create and use a new logical database container\nCREATE DATABASE placement_portal;\nUSE placement_portal;\n```",
            'comparison' => null
        ],
        [
            'id' => 'sql_query',
            'subject' => 'SQL & Database Management',
            'chapter' => 'SQL Fundamentals',
            'topic' => 'SQL Query Fundamentals',
            'primaryKeywords' => ['what is query', 'query', 'sql query', 'define query', 'what is a query', 'sql queries', 'database query'],
            'secondaryKeywords' => ['ddl', 'dml', 'dql', 'dcl', 'tcl', 'select', 'statement', 'command'],
            'crispDefinition' => 'A **SQL Query** is a declarative instruction executed against a relational database to retrieve, filter, manipulate, or structure stored data. Unlike procedural code, SQL describes *what* data is desired rather than specifying the low-level algorithmic search procedure.',
            'keyPoints' => "• **DQL (Data Query Language):** `SELECT` for querying and reading stored rows.\n• **DML (Data Manipulation Language):** `INSERT`, `UPDATE`, `DELETE` for modifying records.\n• **DDL (Data Definition Language):** `CREATE`, `ALTER`, `DROP`, `TRUNCATE` for modifying table schemas.\n• **TCL (Transaction Control Language):** `COMMIT`, `ROLLBACK`, `SAVEPOINT` for transaction safety.\n• **DCL (Data Control Language):** `GRANT`, `REVOKE` for permissions and security.",
            'codeExample' => "```sql\n-- Sample DQL Query filtering high-performing students\nSELECT student_id, full_name, gpa\nFROM students\nWHERE gpa >= 8.5\nORDER BY gpa DESC;\n```",
            'comparison' => null
        ],
        [
            'id' => 'sql_create_table',
            'subject' => 'SQL & Database Management',
            'chapter' => 'DDL Commands',
            'topic' => 'CREATE TABLE Syntax & Schema Definition',
            'primaryKeywords' => [
                'create table', 'new table', 'create a new table', 'create new table',
                'how to create a new table in database', 'give me query for create new table',
                'query to create table', 'syntax for create table', 'sql create table'
            ],
            'secondaryKeywords' => ['primary key', 'foreign key', 'varchar', 'int', 'not null', 'schema'],
            'crispDefinition' => 'The **CREATE TABLE** statement in SQL establishes a new table schema inside a database, specifying column names, appropriate data types (`INT`, `VARCHAR`, `DECIMAL`, `DATE`), and integrity constraints (`PRIMARY KEY`, `NOT NULL`, `UNIQUE`, `FOREIGN KEY`, `DEFAULT`).',
            'keyPoints' => "• **PRIMARY KEY:** Uniquely identifies each row; automatically enforces `UNIQUE` and `NOT NULL`.\n• **NOT NULL:** Prohibits missing or null values from being inserted into required columns.\n• **UNIQUE:** Guarantees no two records contain identical values in the column.\n• **FOREIGN KEY:** Enforces referential integrity by referencing the primary key of another table.\n• **DEFAULT:** Supplies a fallback value when no value is explicitly provided on insertion.",
            'codeExample' => "```sql\n-- SQL CREATE TABLE Syntax & Working Example\nCREATE TABLE employees (\n    emp_id INT AUTO_INCREMENT PRIMARY KEY,\n    first_name VARCHAR(50) NOT NULL,\n    email VARCHAR(100) UNIQUE NOT NULL,\n    salary DECIMAL(10, 2) NOT NULL DEFAULT 30000.00,\n    dept_id INT NOT NULL,\n    hire_date DATE NOT NULL,\n    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,\n    FOREIGN KEY (dept_id) REFERENCES departments(dept_id) ON DELETE CASCADE\n);\n```",
            'comparison' => null
        ],
        [
            'id' => 'sql_delete_truncate_drop',
            'subject' => 'SQL & Database Management',
            'chapter' => 'SQL Commands',
            'topic' => 'DELETE vs TRUNCATE vs DROP',
            'primaryKeywords' => ['delete vs truncate vs drop', 'difference between delete truncate and drop', 'truncate vs drop', 'delete vs truncate'],
            'secondaryKeywords' => ['ddl vs dml', 'rollback', 'table delete', 'where clause'],
            'crispDefinition' => '**DELETE** is a DML command that removes specific rows filtered by a `WHERE` clause and can be rolled back. **TRUNCATE** is a DDL command that deallocates all table pages to empty the table rapidly without logging row deletions. **DROP** is a DDL command that removes both the table data AND the entire table schema permanently from disk.',
            'keyPoints' => "• **Category:** `DELETE` = DML | `TRUNCATE` = DDL | `DROP` = DDL\n• **WHERE Clause:** Allowed only in `DELETE`; `TRUNCATE` and `DROP` affect the whole entity.\n• **Rollback:** `DELETE` can be rolled back in transactions; `TRUNCATE` and `DROP` auto-commit in most engines.\n• **Speed:** `TRUNCATE` is significantly faster than `DELETE` because it deallocates data pages instead of logging row-by-row deletions.",
            'codeExample' => "```sql\nDELETE FROM employees WHERE status = 'INACTIVE';\nTRUNCATE TABLE employees;\nDROP TABLE employees;\n```",
            'comparison' => "• **DELETE:** DML | Removes filtered rows | WHERE allowed | Rollbackable | Slower\n• **TRUNCATE:** DDL | Removes ALL rows | No WHERE | Cannot rollback | Resets identity | Very Fast\n• **DROP:** DDL | Erases schema + data | No WHERE | Table destroyed | Frees disk space"
        ],
        [
            'id' => 'sql_joins',
            'subject' => 'SQL & Database Management',
            'chapter' => 'Relational Operations',
            'topic' => 'SQL Joins (Inner, Left, Right, Full)',
            'primaryKeywords' => ['sql joins', 'joins in sql', 'inner join vs left join', 'left join', 'right join', 'full join', 'cross join'],
            'secondaryKeywords' => ['join', 'on clause', 'relational algebra', 'cartesian product'],
            'crispDefinition' => 'A **SQL JOIN** combines columns from two or more tables based on a related column between them (typically primary and foreign keys). Common types are **INNER JOIN** (only matching rows), **LEFT JOIN** (all left rows + matching right rows), **RIGHT JOIN** (all right rows + matching left rows), and **FULL OUTER JOIN** (all rows from both).',
            'keyPoints' => "• **INNER JOIN:** Returns records where the join predicate matches in both tables.\n• **LEFT (OUTER) JOIN:** Retains all rows from the left table; unmatched right columns return `NULL`.\n• **RIGHT (OUTER) JOIN:** Retains all rows from the right table; unmatched left columns return `NULL`.\n• **CROSS JOIN:** Produces the Cartesian product of all rows (\$M \\times \N).",
            'codeExample' => "```sql\n-- INNER JOIN\nSELECT s.full_name, d.dept_name\nFROM students s\nINNER JOIN departments d ON s.dept_id = d.dept_id;\n```",
            'comparison' => null
        ],
        [
            'id' => 'sql_normalization',
            'subject' => 'SQL & Database Management',
            'chapter' => 'Database Design',
            'topic' => 'Database Normalization (1NF to BCNF)',
            'primaryKeywords' => ['normalization', '1nf', '2nf', '3nf', 'bcnf', 'normal forms', 'what is normalization'],
            'secondaryKeywords' => ['functional dependency', 'anomalies', 'transitive dependency', 'partial dependency'],
            'crispDefinition' => '**Normalization** is a systematic database design technique that decomposes large, redundant tables into smaller, well-structured relations to eliminate insertion, update, and deletion anomalies while maintaining data integrity.',
            'keyPoints' => "• **1NF:** Atomic (indivisible) values; no repeating groups.\n• **2NF:** In 1NF and no partial functional dependencies.\n• **3NF:** In 2NF and no transitive dependencies (\$A \\to \$B, \$B \\to \$C).\n• **BCNF:** For every functional dependency \$X \\to \$Y, \$X must be a super key.",
            'codeExample' => "```sql\nCREATE TABLE courses (course_id INT PRIMARY KEY, course_name VARCHAR(50), credits INT);\nCREATE TABLE student_enrollments (student_id INT, course_id INT, grade CHAR(2), PRIMARY KEY (student_id, course_id));\n```",
            'comparison' => null
        ],
        [
            'id' => 'sql_acid',
            'subject' => 'SQL & Database Management',
            'chapter' => 'Transactions',
            'topic' => 'ACID Properties in Transactions',
            'primaryKeywords' => ['acid', 'acid properties', 'atomicity', 'consistency', 'isolation', 'durability'],
            'secondaryKeywords' => ['transaction', 'commit', 'rollback', 'wal'],
            'crispDefinition' => '**ACID** represents the four fundamental guarantees of database transaction processing: **Atomicity** (all or nothing), **Consistency** (state transitions preserve constraints), **Isolation** (concurrent transactions do not interfere), and **Durability** (committed data survives crashes).',
            'keyPoints' => "• **Atomicity:** All statements succeed or entire transaction is rolled back.\n• **Consistency:** Database satisfies all schema constraints across states.\n• **Isolation:** Concurrency isolation levels prevent dirty/phantom reads.\n• **Durability:** Committed transactions survive system crashes.",
            'codeExample' => "```sql\nSTART TRANSACTION;\nUPDATE accounts SET balance = balance - 500 WHERE account_id = 101;\nUPDATE accounts SET balance = balance + 500 WHERE account_id = 102;\nCOMMIT;\n```",
            'comparison' => null
        ],
        [
            'id' => 'sql_second_highest_salary',
            'subject' => 'SQL & Database Management',
            'chapter' => 'Advanced Queries',
            'topic' => 'Second Highest Salary Query',
            'primaryKeywords' => ['second highest salary', 'nth highest salary', '2nd highest salary', 'find second highest salary'],
            'secondaryKeywords' => ['dense_rank', 'limit offset', 'subquery', 'max salary'],
            'crispDefinition' => 'Finding the **Second Highest Salary** is a classic technical placement question. It can be solved using either a subquery with `MAX()`, the `LIMIT ... OFFSET` clause, or the ANSI standard `DENSE_RANK()` window function.',
            'keyPoints' => "• **Method 1 (Subquery):** `WHERE salary < (SELECT MAX(salary) FROM employees)`\n• **Method 2 (LIMIT OFFSET):** `ORDER BY salary DESC LIMIT 1 OFFSET 1`\n• **Method 3 (DENSE_RANK):** Best for handling ties without skipping ranks.",
            'codeExample' => "```sql\n-- Universal Subquery:\nSELECT MAX(salary) AS SecondHighestSalary\nFROM employees\nWHERE salary < (SELECT MAX(salary) FROM employees);\n```",
            'comparison' => null
        ],
        [
            'id' => 'python_definition',
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Python Fundamentals',
            'topic' => 'Python Fundamentals',
            'primaryKeywords' => ['python definition', 'what is python', 'define python', 'python programming', 'python language', 'explain python', 'python overview'],
            'secondaryKeywords' => ['interpreted', 'dynamically typed', 'high level', 'guido van rossum'],
            'crispDefinition' => '**Python** is a high-level, interpreted, dynamically typed programming language created by Guido van Rossum in 1991. It emphasizes exceptional code readability with clean indentation, automatic memory management via reference counting, and support for multi-paradigm programming (OOP, procedural, functional).',
            'keyPoints' => "• **Memory Model & Mutability:** Variables are object references in heap memory; mutable vs immutable types.\n• **Global Interpreter Lock (GIL):** Mutex ensuring single-thread bytecode execution in CPython.\n• **Interpreted:** Compiles source to bytecode (.pyc) executed by virtual machine.",
            'codeExample' => "```python\ndef calculate_grade(score: float) -> str:\n    return 'A' if score >= 90 else ('B' if score >= 75 else 'C')\nprint(calculate_grade(88.5))\n```",
            'comparison' => null
        ],
        [
            'id' => 'python_mutability',
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Data Structures & Memory',
            'topic' => 'Python Mutability & Pass-by-Object-Reference',
            'primaryKeywords' => ['mutability', 'mutable vs immutable', 'mutable', 'immutable', 'python memory model'],
            'secondaryKeywords' => ['id()', 'pass by object reference', 'list vs tuple', 'hashable'],
            'crispDefinition' => 'In Python, **mutable objects** (e.g., `list`, `dict`, `set`) can have their internal state altered in-place without changing their memory address (`id()`). **Immutable objects** (e.g., `int`, `float`, `str`, `tuple`) cannot be changed once allocated; any modification creates a brand-new object in memory.',
            'keyPoints' => "• **Mutable Types:** `list`, `dict`, `set` (unhashable; cannot be dict keys).\n• **Immutable Types:** `int`, `str`, `tuple` (hashable; safe as dict keys).\n• **Pass-by-Object-Reference:** Modifying mutable argument in-place inside function affects caller.",
            'codeExample' => "```python\na = [1, 2]\nb = a\nb.append(3)\nprint(a)  # [1, 2, 3] -> Both variables reference same list!\n```",
            'comparison' => null
        ],
        [
            'id' => 'python_list_vs_tuple',
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Data Structures & Memory',
            'topic' => 'List vs Tuple',
            'primaryKeywords' => ['list vs tuple', 'difference between list and tuple', 'compare list and tuple', 'tuples vs lists'],
            'secondaryKeywords' => ['mutable', 'immutable', 'performance', 'memory'],
            'crispDefinition' => 'In Python, a **List** is a **mutable** sequence enclosed in brackets `[]` that allows in-place modifications, whereas a **Tuple** is an **immutable** sequence enclosed in parentheses `()` that cannot be changed once created.',
            'keyPoints' => "• **Mutability:** Lists are mutable (dynamic allocation, items can be added/removed); Tuples are immutable (read-only fixed memory).\n• **Performance:** Tuples allocate less memory and execute faster than lists.\n• **Hashability:** Tuples can be dictionary keys or set elements if all items are immutable; lists can never be dictionary keys.",
            'codeExample' => "```python\na_list = [1, 2, 3]    # Mutable: a_list.append(4) works in-place\na_tuple = (1, 2, 3)   # Immutable: fixed size, hashable\n```",
            'comparison' => "• **Mutability:** Lists = mutable (can modify in-place) vs Tuples = immutable (state locked)\n• **Syntax:** Lists = `[1, 2]` vs Tuples = `(1, 2)`\n• **Memory:** Tuples use less memory block allocation than dynamically over-allocated lists\n• **Dictionary Keys:** Lists = Unhashable (cannot be keys) vs Tuples = Hashable (can be keys)"
        ],
        [
            'id' => 'python_decorators',
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Functions & Metaprogramming',
            'topic' => 'Python Decorators',
            'primaryKeywords' => ['decorator', 'decorators', 'python decorator', 'what is decorator', 'how decorator works'],
            'secondaryKeywords' => ['higher order function', 'functools.wraps', '*args', '**kwargs', 'wrapper'],
            'crispDefinition' => 'A **Python Decorator** is a higher-order function that takes another function as an argument, extends or wraps its behavior without directly modifying its source code, and returns the modified wrapper function (syntactically applied with `@decorator_name`).',
            'keyPoints' => "• **First-Class Functions:** Functions can be passed as arguments, assigned, and returned.\n• **Closure:** Inner wrapper retains access to enclosing function variables.\n• **Use Cases:** Logging, timing, authentication, rate limiting.",
            'codeExample' => "```python\ndef timer(func):\n    def wrapper(*args, **kwargs):\n        print('Running...')\n        return func(*args, **kwargs)\n    return wrapper\n```",
            'comparison' => null
        ],
        [
            'id' => 'python_generators',
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Functions & Iterators',
            'topic' => 'Generators & Iterators (yield vs return)',
            'primaryKeywords' => ['generator', 'generators', 'yield', 'yield vs return', 'iterator', 'iterators'],
            'secondaryKeywords' => ['__iter__', '__next__', 'lazy evaluation', 'memory efficient'],
            'crispDefinition' => 'A **Generator** is a special Python function that produces an iterator sequence using the `yield` statement. Unlike `return`, which terminates execution and dumps all values into memory at once, `yield` pauses the function state, yielding values lazily on-demand with O(1)$ memory consumption.',
            'keyPoints' => "• **Lazy Evaluation:** Computes next item only when requested.\n• **Memory Efficiency:** Streaming millions of items uses mere bytes of RAM.\n• **State Preservation:** Local variables frozen between yields.",
            'codeExample' => "```python\ndef count_up(n):\n    i = 1\n    while i <= n:\n        yield i\n        i += 1\n```",
            'comparison' => null
        ],
        [
            'id' => 'ai_definition',
            'subject' => 'AI & Modern Tech Concepts',
            'chapter' => 'AI Foundations',
            'topic' => 'Artificial Intelligence & Modern AI Taxonomy',
            'primaryKeywords' => ['artificial intelligence', 'what is ai', 'define ai', 'ai definition', 'ai taxonomy', 'machine learning definition'],
            'secondaryKeywords' => ['ml vs dl', 'deep learning', 'neural network', 'narrow ai', 'agi'],
            'crispDefinition' => '**Artificial Intelligence (AI)** is the broad engineering discipline of creating software systems capable of performing cognitive tasks that traditionally require human intelligence—such as pattern recognition, language understanding, reasoning, problem-solving, and continuous learning from empirical data.',
            'keyPoints' => "• **Taxonomy Hierarchy:** AI $\\supset$ **Machine Learning** $\\supset$ Deep Learning (neural networks).\n• **Narrow AI (ANI):** Specialized in single domain (ChatGPT, AlphaFold).\n• **General AI (AGI):** Autonomous human-equivalent cognitive intelligence across all domains.",
            'codeExample' => "```python\nfrom sklearn.linear_model import LogisticRegression\nmodel = LogisticRegression()\nmodel.fit(X_train, y_train)\n```",
            'comparison' => null
        ],
        [
            'id' => 'ai_rag',
            'subject' => 'AI & Modern Tech Concepts',
            'chapter' => 'Generative AI Systems',
            'topic' => 'RAG (Retrieval-Augmented Generation)',
            'primaryKeywords' => ['rag', 'retrieval augmented generation', 'what is rag', 'vector search', 'chunking'],
            'secondaryKeywords' => ['embeddings', 'vector db', 'chromadb', 'hallucination', 'llm context'],
            'crispDefinition' => '**Retrieval-Augmented Generation (RAG)** is an AI architectural framework that enriches LLM prompts with relevant, verified domain documents retrieved from an external vector database at inference time, dramatically eliminating hallucinations and keeping responses up-to-date without expensive model fine-tuning.',
            'keyPoints' => "• **Ingestion:** Documents chunked and converted to vector embeddings.\n• **Retrieval:** User prompt embedded; nearest chunks retrieved via Cosine Similarity.\n• **Generation:** LLM synthesizes answer grounded strictly on retrieved context.",
            'codeExample' => "```python\nprompt = f\"Context: {retrieved_docs}\\nQuestion: {query}\\nAnswer:\"\n```",
            'comparison' => null
        ],
        [
            'id' => 'ai_llm_transformers',
            'subject' => 'AI & Modern Tech Concepts',
            'chapter' => 'Transformers & Foundation Models',
            'topic' => 'Transformers & Large Language Models (LLMs)',
            'primaryKeywords' => ['llm', 'large language models', 'full form of llm', 'llm full form', 'what does llm stand for', 'transformer', 'transformers'],
            'secondaryKeywords' => ['self attention', 'bert', 'gpt', 'tokens', 'pre training', 'fine tuning', 'rag'],
            'crispDefinition' => '**Transformers** are deep neural network architectures introduced in "Attention Is All You Need" (2017) that process sequential data using parallel **Self-Attention mechanisms** instead of recurrence. **Large Language Models (LLMs)** are foundational models built on Transformers trained on hundreds of billions of tokens to predict subsequent tokens.',
            'keyPoints' => "• **Pre-training:** Self-supervised next-token prediction across trillions of tokens.\n• **RAG (Retrieval-Augmented Generation):** Augments LLM with external knowledge.\n• **Fine-Tuning:** Instruction tuning and RLHF align model to human intent.",
            'codeExample' => "```python\n# Attention(Q, K, V) = softmax((Q * K^T) / sqrt(d_k)) * V\n```",
            'comparison' => null
        ]
    ];

    $bestDeepEntry = null;
    $bestDeepScore = 0.0;
    $cleanWords = array_values(array_filter(explode(' ', $cleanQuery)));

    foreach ($deepTopics as $entry) {
        if (($entry['id'] ?? '') === 'sql_joins') {
            $hasSqlContext = (strpos($cleanQuery, 'sql') !== false || strpos($cleanQuery, 'database') !== false || strpos($cleanQuery, 'table') !== false || strpos($cleanQuery, 'query') !== false || strpos($cleanQuery, 'inner join') !== false || strpos($cleanQuery, 'left join') !== false || strpos($cleanQuery, 'right join') !== false || strpos($cleanQuery, 'cross join') !== false || strpos($cleanQuery, 'outer join') !== false || strpos($cleanQuery, 'join on') !== false);
            if (!$hasSqlContext) continue;
            $commonFalsePatterns = ['right now', 'all right', 'right here', 'add subject', 'join class', 'join meeting'];
            $isFalseMatch = false;
            foreach ($commonFalsePatterns as $cfp) {
                if (strpos($cleanQuery, $cfp) !== false && strpos($cleanQuery, 'right join') === false) {
                    $isFalseMatch = true;
                    break;
                }
            }
            if ($isFalseMatch) continue;
        }
        $score = 0.0;
        foreach ($entry['primaryKeywords'] as $kw) {
            $kwLower = strtolower(trim($kw));
            if ($kwLower === '') continue;
            if ($cleanQuery === $kwLower) {
                $score += 150.0;
            } elseif (strpos($cleanQuery, $kwLower) !== false) {
                $wordCount = count(explode(' ', $kwLower));
                $score += 60.0 + ($wordCount * 20.0);
            } else {
                $kwTokens = explode(' ', $kwLower);
                $matchedTokens = 0;
                foreach ($kwTokens as $t) {
                    if (in_array($t, $cleanWords, true)) $matchedTokens++;
                }
                if ($matchedTokens === count($kwTokens) && count($kwTokens) > 1) {
                    $score += 50.0 + (count($kwTokens) * 15.0);
                }
            }
        }

        foreach ($entry['secondaryKeywords'] as $skw) {
            $skwLower = strtolower(trim($skw));
            if ($skwLower === '') continue;
            if (strpos($cleanQuery, $skwLower) !== false) {
                $score += 15.0;
            } elseif (in_array($skwLower, $cleanWords, true)) {
                $score += 10.0;
            }
        }

        if ($intentModifier === 'DIFFERENCE' && !empty($entry['comparison'])) {
            $score += 25.0;
        }

        if ($score > $bestDeepScore) {
            $bestDeepScore = $score;
            $bestDeepEntry = $entry;
        }
    }

    if ($bestDeepEntry !== null && $bestDeepScore >= 30.0) {
        if ($intentModifier === 'DEFINITION_ONLY') {
            $p1 = "* **{$bestDeepEntry['topic']}** ({$bestDeepEntry['subject']})\n{$bestDeepEntry['crispDefinition']}";
            $p2 = "";
            $fullAnswer = $p1;
        } elseif ($intentModifier === 'SYNTAX_OR_CODE') {
            $p1 = "* **{$bestDeepEntry['topic']} — Code & Syntax:**\n{$bestDeepEntry['codeExample']}";
            $p2 = "* **Core Implementation Rules:**\n{$bestDeepEntry['keyPoints']}";
            $fullAnswer = $p1 . "\n\n" . $p2;
        } elseif ($intentModifier === 'DIFFERENCE') {
            $comp = !empty($bestDeepEntry['comparison']) ? $bestDeepEntry['comparison'] : $bestDeepEntry['keyPoints'];
            $p1 = "* **Comparison & Core Differences:** ({$bestDeepEntry['topic']})\n{$comp}";
            $p2 = "* **Practical Code / Query Comparison:**\n{$bestDeepEntry['codeExample']}";
            $fullAnswer = $p1 . "\n\n" . $p2;
        } else {
            $p1 = $bestDeepEntry['crispDefinition'];
            $exPart = !empty($bestDeepEntry['codeExample']) ? $bestDeepEntry['codeExample'] . "\n\n" : "";
            $p2 = $exPart . "Would you like to start from the basics (variables & data types), see another example, or take a quick {$bestDeepEntry['subject']} quiz?";
            $fullAnswer = $p1 . "\n\n" . $p2;
        }

        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $p1,
                'paragraph2' => $p2,
                'answer' => $fullAnswer,
                'matched_subject' => $bestDeepEntry['subject'],
                'matched_chapter' => $bestDeepEntry['chapter'],
                'matched_topic' => $bestDeepEntry['topic'],
                'confidence_score' => 99.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // =========================================================================
    // STAGE 4B: Subject Overview Intent ("what about biology", "uses of math", etc.)
    // =========================================================================
    $overviewRegex = '/^(?:what\s+about|what\s+abou|about|tell\s+me\s+about|uses\s+of|use\s+of|advantages\s+of|advantage\s+of|benefits\s+of|overview\s+of|explain\s+about|scope\s+of|details\s+of)\s+([a-zA-Z\s]+)$/i';
    $candidateSub = null;
    if (preg_match($overviewRegex, trim($question), $ovMatch)) {
        $candidateSub = strtolower(trim($ovMatch[1]));
    } else {
        $standaloneSubjects = [
            'python', 'coding', 'programming', 'python & coding logic', 'python-coding-logic',
            'sql', 'database', 'dbms', 'rdbms', 'sql & database management', 'sql-database-management',
            'ai', 'artificial intelligence', 'modern tech', 'tech', 'llm', 'rag', 'cloud', 'cybersecurity', 'ai & modern tech concepts', 'ai-modern-tech-concepts',
            'aptitude', 'interview', 'interview prep', 'quant', 'puzzles', 'aptitude & interview prep', 'aptitude-interview-prep'
        ];
        if (in_array($normQuery, $standaloneSubjects, true)) {
            $candidateSub = $normQuery;
        }
    }

    if (!empty($candidateSub)) {
        $candWords = preg_split('/\s+/', $candidateSub);
        if (array_intersect($candWords, ['it', 'its', 'this', 'that', 'these', 'those', 'roots', 'solve', 'formula'])) {
            $candidateSub = null;
        }
    }

    if (!empty($candidateSub)) {
        $subOverviews = [
            'python & coding logic' => [
                'name' => 'Python & Coding Logic',
                'what' => 'Python & Coding Logic is the foundational software engineering discipline covering memory architecture, core OOP principles, functional paradigms, and algorithmic problem-solving techniques.',
                'uses' => 'Used in backend web development (Django/FastAPI), machine learning model building, data pipeline automation, enterprise scripting, and technical coding rounds for top tech companies.',
                'adv' => 'High developer velocity, readable syntax, massive standard and third-party library ecosystem, versatile applicability from microservices to AI, and high recruitment demand.',
                'chal' => 'Dynamic typing runtime overhead, GIL (Global Interpreter Lock) concurrency limitations, and memory consumption compared to compiled languages like C++ or Rust.'
            ],
            'sql & database management' => [
                'name' => 'SQL & Database Management',
                'what' => 'SQL & Database Management focuses on relational database modeling, relational algebra, ACID transaction safety, B-Tree index optimization, and querying complex structured datasets.',
                'uses' => 'Powering core enterprise data storage, financial transactions, real-time analytics, user authentication backends, and data warehousing for high-concurrency systems.',
                'adv' => 'Strict data integrity and consistency through ACID compliance, standardized declarative query language across all relational engines (PostgreSQL, MySQL), and predictable query execution plans.',
                'chal' => 'Horizontal scaling complexity (sharding/replication lag) compared to NoSQL, rigid schema migrations on multi-terabyte tables, and database deadlocks under extreme contention.'
            ],
            'ai & modern tech concepts' => [
                'name' => 'AI & Modern Tech Concepts',
                'what' => 'AI & Modern Tech Concepts encompasses the architecture and deployment of machine learning models, neural networks, Large Language Models (LLMs), Retrieval-Augmented Generation (RAG), cloud architectures, and cybersecurity.',
                'uses' => 'Generative AI assistants, autonomous robotics, semantic search engines, enterprise cloud infrastructure, threat intelligence, and predictive decision-support systems.',
                'adv' => 'Automates complex human-cognitive tasks, processes unstructured multimodal data at scale, and unlocks unprecedented software capabilities.',
                'chal' => 'High GPU compute and inference latency costs, model hallucination and alignment risks, data privacy regulations, and complex MLOps deployment pipelines.'
            ],
            'aptitude & interview prep' => [
                'name' => 'Aptitude & Interview Prep',
                'what' => 'Aptitude & Interview Prep trains quantitative problem-solving speed, logical reasoning, data interpretation, pattern recognition, and professional behavioral interview communication.',
                'uses' => 'Clearing first-round campus placement screening tests, competitive tech assessments, managerial case studies, and engineering HR/technical interviews.',
                'adv' => 'Drastically sharpens mental math speed, structured deduction under strict time limits, cognitive clarity, and articulation during high-pressure placement drives.',
                'chal' => 'Strict time constraints per problem (under 60 seconds), trick questions requiring pattern shortcuts, and fatigue during multi-hour recruitment examinations.'
            ]
        ];

        $subAliases = [
            'python' => 'python & coding logic', 'python3' => 'python & coding logic', 'py' => 'python & coding logic',
            'coding' => 'python & coding logic', 'programming' => 'python & coding logic', 'logic' => 'python & coding logic',
            'sql' => 'sql & database management', 'database' => 'sql & database management', 'databases' => 'sql & database management',
            'dbms' => 'sql & database management', 'rdbms' => 'sql & database management',
            'ai' => 'ai & modern tech concepts', 'artificial intelligence' => 'ai & modern tech concepts',
            'machine learning' => 'ai & modern tech concepts', 'ml' => 'ai & modern tech concepts',
            'deep learning' => 'ai & modern tech concepts', 'modern tech' => 'ai & modern tech concepts',
            'tech' => 'ai & modern tech concepts', 'llm' => 'ai & modern tech concepts', 'rag' => 'ai & modern tech concepts',
            'aptitude' => 'aptitude & interview prep', 'quant' => 'aptitude & interview prep',
            'quantitative aptitude' => 'aptitude & interview prep', 'logical reasoning' => 'aptitude & interview prep',
            'reasoning' => 'aptitude & interview prep', 'interview' => 'aptitude & interview prep',
            'interview prep' => 'aptitude & interview prep', 'placement' => 'aptitude & interview prep',
            'placement prep' => 'aptitude & interview prep', 'puzzles' => 'aptitude & interview prep'
        ];

        $resolvedSubKey = $subAliases[$candidateSub] ?? $candidateSub;

        $matchedInfo = $subOverviews[$resolvedSubKey] ?? null;
        if (!$matchedInfo && count(explode(' ', trim($candidateSub))) === 1) {
            foreach ($subOverviews as $k => $v) {
                if ($candidateSub === $k || strpos($k, $candidateSub) !== false) {
                    $matchedInfo = $v;
                    break;
                }
            }
        }

        if (!$matchedInfo) {
            $formattedName = ucwords($candidateSub);
            $matchedInfo = [
                'name' => $formattedName,
                'what' => "$formattedName is an academic discipline focused on exploring the foundational principles, analytical methodologies, and structured theories that govern its field of study.",
                'uses' => "Practitioners and scholars apply $formattedName across modern research, industrial problem-solving, high-level analysis, technology integration, and empirical investigation.",
                'adv' => "Develops rigorous critical reasoning, analytical problem-solving skills, and deep subject-matter expertise with diverse professional applications.",
                'chal' => "Requires substantial dedication, mastery of prerequisite theory, and sustained problem-solving practice to navigate complex abstract concepts."
            ];
        }

        $reply = "* **What it is:**\n" . $matchedInfo['what'] . "\n\n" .
                 "* **Key Uses & Real-World Work:**\n" . $matchedInfo['uses'] . "\n\n" .
                 "* **Advantages:**\n" . $matchedInfo['adv'] . "\n\n" .
                 "* **Disadvantages / Challenges:**\n" . $matchedInfo['chal'];

        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $reply,
                'paragraph2' => '',
                'answer' => $reply,
                'matched_subject' => $matchedInfo['name'],
                'matched_chapter' => 'Overview',
                'matched_topic' => $matchedInfo['name'] . ' Overview',
                'confidence_score' => 98.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // =========================================================================
    // STAGE 5: Weighted Academic RAG Search
    // =========================================================================
    $stopWords = [
        'what', 'is', 'are', 'the', 'in', 'of', 'explain', 'define', 'tell', 'me', 'about',
        'how', 'does', 'do', 'did', 'work', 'a', 'an', 'and', 'or', 'to', 'for', 'with',
        'at', 'by', 'from', 'on', 'it', 'this', 'that', 'can', 'you', 'please', 'give', 'show',
        'my', 'your', 'we', 'i'
    ];

    $genericSubjectWords = [
        'physics', 'math', 'maths', 'mathematics', 'chemistry', 'computer', 'computers',
        'science', 'sciences', 'biology', 'history', 'economics', 'engineering', 'ai', 'data',
        'python', 'sql', 'coding', 'programming', 'database', 'databases', 'dbms', 'rdbms', 'aptitude'
    ];

    function synapse_stem($word) {
        $w = strtolower(trim($word));
        if (strlen($w) <= 2) return $w;
        if ($w === 'matrices') return 'matrix';
        if ($w === 'indices') return 'index';
        if ($w === 'vertices') return 'vertex';
        if (substr($w, -3) === 'ics') return $w;
        if (substr($w, -3) === 'ies' && strlen($w) > 4) return substr($w, 0, -3) . 'y';
        if (substr($w, -3) === 'ves' && strlen($w) > 4) return substr($w, 0, -1);
        if (preg_match('/(shes|ches|sses|xes|zes)$/', $w)) return substr($w, 0, -2);
        if (substr($w, -1) === 's' && substr($w, -2) !== 'ss' && substr($w, -2) !== 'us' && substr($w, -2) !== 'is' && strlen($w) > 3) {
            return substr($w, 0, -1);
        }
        return $w;
    }

    function synapse_tokenize($text, $stopWords) {
        $clean = preg_replace('/[^a-zA-Z0-9\s]/', ' ', strtolower($text));
        $words = preg_split('/\s+/', trim($clean));
        $res = [];
        foreach ($words as $w) {
            $w = trim($w);
            if (strlen($w) > 1 && !in_array($w, $stopWords, true)) {
                $res[] = $w;
            }
        }
        return $res;
    }

    // Load Knowledge Base Chunks
    $chunks = [];
    $assetPath = file_exists(__DIR__ . '/educational_knowledge_base.json')
        ? __DIR__ . '/educational_knowledge_base.json'
        : 'C:/Users/SCAD LAB/AndroidStudioProjects/SYNAPSE/app/src/main/assets/educational_knowledge_base.json';
    if (file_exists($assetPath)) {
        $kbJson = file_get_contents($assetPath);
        $kbData = json_decode($kbJson, true);
        if (!empty($kbData['subjects']) && is_array($kbData['subjects'])) {
            foreach ($kbData['subjects'] as $sub) {
                $subName = $sub['subject'] ?? '';
                if (!empty($sub['rag_chunks'])) {
                    foreach ($sub['rag_chunks'] as $rc) {
                        if (empty($rc['subject'])) $rc['subject'] = $subName;
                        $chunks[] = $rc;
                    }
                }
            }
        }
    }

    // Dynamic length control: Shorten queries ("give me short", "short ha sollu", "chinadha thaa", "explain shortly")
    $shortPhrases = [
        'give me short', 'short ha sollu', 'short-aa sollu', 'chinadha thaa', 'make it short',
        'in short', 'short summary', 'short note', 'short please', 'give short', 'solu short', 'short',
        'explain shortly', 'shortly', 'give me a short summary', 'give a summary', 'summarize', 'briefly'
    ];

    $lastTopic = trim($input['last_topic'] ?? $_GET['last_topic'] ?? $input['lastTopic'] ?? $_GET['lastTopic'] ?? '');
    $lastTrack = trim($input['last_track'] ?? $_GET['last_track'] ?? $input['lastTrack'] ?? $_GET['lastTrack'] ?? '');

    $isExampleQuery = (strpos($normQuery, 'example') !== false && strpos($normQuery, 'no example') === false);
    $isShortQuery = in_array($normQuery, $shortPhrases, true) || strpos($normQuery, 'short') !== false;
    $isElaborateQuery = (strpos($normQuery, 'elaborate') !== false || strpos($normQuery, 'more details') !== false || strpos($normQuery, 'in detail') !== false);
    $isInterviewQuery = (strpos($normQuery, 'interview question') !== false || strpos($normQuery, 'interview questions') !== false || strpos($normQuery, 'interview') !== false);
    $isWhyQuery = ($normQuery === 'why' || strpos($normQuery, 'why ') === 0 || strpos($normQuery, 'why does') !== false || strpos($normQuery, 'reason') !== false);

    if (!empty($lastTopic) && ($isExampleQuery || $isShortQuery || $isElaborateQuery || $isInterviewQuery || $isWhyQuery)) {
        $trackName = !empty($lastTrack) ? $lastTrack : 'Placement Preparation';
        if ($isInterviewQuery) {
            $p1 = "* **Placement Interview Preparation ($trackName · $lastTopic)**\n\n• **Q1 (Core Mechanics):** How does $lastTopic operate under the hood in production environments?\n• **Q2 (Edge Cases & Failure Modes):** What are the most common concurrency bugs or performance traps with $lastTopic?\n• **Q3 (System Design & Tradeoffs):** When should you avoid using $lastTopic in favor of an alternative approach?";
            $p2 = "* **Interviewer Evaluation Tip & Takeaway:**\nFocus on explaining time/space complexity and real-world failure modes rather than just syntax.";
        } elseif ($isWhyQuery) {
            $p1 = "* **Engineering Rationale & Design Philosophy ($trackName · $lastTopic)**\n\n• **Core Problem:** $lastTopic was engineered to enforce predictable performance, safety, and deterministic resource bounds.\n• **Architectural Trade-offs:** Balances runtime velocity against strict structural invariants.\n• **Production Impact:** Eliminates costly memory leaks and race conditions at scale.";
            $p2 = "* **Core Principle & Takeaway:**\nUnderstanding the architectural reasoning behind $lastTopic differentiates junior coders from senior engineering talent.";
        } elseif ($isShortQuery) {
            $p1 = "* **Quick Summary: $lastTopic** ($trackName)\n* **Concept:** High-yield placement concept focusing on core mechanics and algorithmic efficiency.";
            $p2 = "* **Core Principle & Formula:** Focus on standard invariants, time complexity, and memory bounds.\n* **Placement Exam Focus & Takeaway:** Frequently tested in technical placement rounds and coding interviews.";
        } else {
            $p1 = "* **In-Depth Breakdown & Example: $lastTopic** ($trackName)\n\nExpanding further on $lastTopic with real-world implementation logic and system constraints.";
            $p2 = "* **Core Principle & Takeaway:** Mastering $lastTopic provides an immediate competitive advantage during technical coding interviews.";
        }

        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $p1,
                'paragraph2' => $p2,
                'answer' => $p1 . "\n\n" . $p2,
                'matched_subject' => $trackName,
                'matched_chapter' => 'Context Follow-up',
                'matched_topic' => $lastTopic,
                'confidence_score' => 95.0,
                'is_follow_up' => true,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    $isStandaloneShort = in_array($normQuery, $shortPhrases, true);
    if ($isStandaloneShort) {
        $p1 = "* **Quick Revision Summary:**\n* **Core Definition:** Review governing definitions, algorithmic principles, and system invariants.";
        $p2 = "* **Key Formula / Principle:** Focus on time/space complexity, data structures, and edge cases.\n* **Placement Interview Focus:** Prepare for coding rounds and technical interviews across Python, SQL, AI, and Aptitude.";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $p1,
                'paragraph2' => $p2,
                'answer' => $p1 . "\n" . $p2,
                'matched_subject' => 'Placement Prep',
                'matched_chapter' => 'Quick Revision',
                'matched_topic' => 'Summary',
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Direct Question Intent & Clarifying Answers (Origin/Trivia, Comparisons, How-To/Code, Core Overviews)
    $cleanQuery = trim(preg_replace('/[^a-zA-Z0-9+\-=><\s]/', ' ', $normQuery));
    $directMatch = null;

    // 1. Python Snake / Origin
    if ((strpos($cleanQuery, 'python') !== false && (strpos($cleanQuery, 'snake') !== false || strpos($cleanQuery, 'reptile') !== false || strpos($cleanQuery, 'animal') !== false || strpos($cleanQuery, 'means snake') !== false)) ||
        preg_match('/(?:is\s+)?python\s+(?:means?|named\s+after|a|the)?\s*snake/', $cleanQuery) ||
        preg_match('/why\s+(?:is\s+it\s+called|named)\s+python/', $cleanQuery) ||
        $cleanQuery === 'python means snake' || $cleanQuery === 'why python' || strpos($cleanQuery, 'python name origin') !== false) {
        $directMatch = [
            'p1' => "* **No, Python is not named after the snake!**\n\nIn computer science, **Python** is a popular high-level programming language—not the reptile. Guido van Rossum created it in 1991 and named it after the famous BBC comedy series **'Monty Python\'s Flying Circus'**, because he wanted a short, unique, and slightly mysterious name.",
            'p2' => "* **Core Placement Concept:**\nPython is an interpreted, dynamically typed language emphasizing code readability and developer velocity.\n\n* **Key Placement Topics to Explore:**\n1. **Memory Model & Mutability** (`id()`, object references, mutable vs immutable)\n2. **List vs Tuple** (memory layout & performance)\n3. **Global Interpreter Lock (GIL)** (threading vs multiprocessing)\n4. **Generators & Iterators** (lazy evaluation with `yield`)",
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Python Fundamentals',
            'topic' => 'Python Language Origin & Overview'
        ];
    }
    // 2. Creator of Python
    elseif ((strpos($cleanQuery, 'who') !== false && (strpos($cleanQuery, 'created') !== false || strpos($cleanQuery, 'invented') !== false || strpos($cleanQuery, 'made') !== false || strpos($cleanQuery, 'developed') !== false || strpos($cleanQuery, 'father') !== false) && strpos($cleanQuery, 'python') !== false) ||
        strpos($cleanQuery, 'father of python') !== false || $cleanQuery === 'who created python' || $cleanQuery === 'who invented python') {
        $directMatch = [
            'p1' => "* **Creator of Python:**\n**Guido van Rossum**, a Dutch computer programmer, created Python in 1989 and officially released it in **February 1991** at Centrum Wiskunde & Informatica (CWI) in the Netherlands. For decades he was recognized as Python's 'Benevolent Dictator For Life' (BDFL).",
            'p2' => "* **Design Philosophy:**\nGuido designed Python around \"The Zen of Python\" (PEP 20): *\"Simple is better than complex. Readability counts.\"* It has become the dominant language for Data Science, AI/ML, and rapid backend service development.",
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Python Fundamentals',
            'topic' => 'Python History & Guido van Rossum'
        ];
    }
    // 3. Creator of SQL
    elseif ((strpos($cleanQuery, 'who') !== false && (strpos($cleanQuery, 'created') !== false || strpos($cleanQuery, 'invented') !== false || strpos($cleanQuery, 'made') !== false || strpos($cleanQuery, 'developed') !== false || strpos($cleanQuery, 'father') !== false) && strpos($cleanQuery, 'sql') !== false) ||
        strpos($cleanQuery, 'father of sql') !== false || $cleanQuery === 'who created sql' || $cleanQuery === 'who invented sql') {
        $directMatch = [
            'p1' => "* **Creators of SQL:**\n**Donald D. Chamberlin** and **Raymond F. Boyce** developed SQL at IBM's San Jose Research Laboratory in the **early 1970s**. It was originally named **SEQUEL** (*Structured English QUEry Language*) designed to manipulate and retrieve data stored in IBM's original System R relational database.",
            'p2' => "* **Placement Importance:**\nStandardized by ANSI in 1986 and ISO in 1987, SQL remains the universal standard declarative language across all major RDBMS engines (PostgreSQL, MySQL, Oracle, Microsoft SQL Server).",
            'subject' => 'SQL & Database Management',
            'chapter' => 'SQL Fundamentals',
            'topic' => 'SQL History & IBM Origins'
        ];
    }
    // 4. Full Form of SQL
    elseif ((strpos($cleanQuery, 'sql') !== false && (strpos($cleanQuery, 'full form') !== false || strpos($cleanQuery, 'stand for') !== false || strpos($cleanQuery, 'meaning of sql') !== false || strpos($cleanQuery, 'abbreviation') !== false)) ||
        $cleanQuery === 'sql full form' || $cleanQuery === 'full form of sql') {
        $directMatch = [
            'p1' => "* **Full Form of SQL:**\n**Structured Query Language** (pronounced either as individual letters *S-Q-L* or as *Sequel*).\n\nOriginally named **SEQUEL** (*Structured English QUEry Language*) at IBM, the name was shortened to **SQL** due to trademark issues.",
            'p2' => "* **Core Command Subsets:**\n• **DDL** (Data Definition): `CREATE`, `ALTER`, `DROP`, `TRUNCATE`\n• **DML** (Data Manipulation): `SELECT`, `INSERT`, `UPDATE`, `DELETE`\n• **DCL** (Data Control): `GRANT`, `REVOKE`\n• **TCL** (Transaction Control): `COMMIT`, `ROLLBACK`, `SAVEPOINT`",
            'subject' => 'SQL & Database Management',
            'chapter' => 'SQL Fundamentals',
            'topic' => 'SQL Full Form & Command Categories'
        ];
    }
    // 5. Full Form of LLM
    elseif ((strpos($cleanQuery, 'llm') !== false && (strpos($cleanQuery, 'full form') !== false || strpos($cleanQuery, 'stand for') !== false || strpos($cleanQuery, 'meaning of llm') !== false || strpos($cleanQuery, 'abbreviation') !== false)) ||
        $cleanQuery === 'llm full form' || $cleanQuery === 'full form of llm' || $cleanQuery === 'what does llm stand for') {
        $directMatch = [
            'p1' => "* **Full Form of LLM:**\n**Large Language Model**.\n\nLLMs are foundational deep learning systems trained on hundreds of billions of text and code tokens using Transformer neural networks (multi-head self-attention mechanisms) to understand, generate, and reason across natural language.",
            'p2' => "* **Core Production Workflow:**\n• **Pre-training:** Self-supervised next-token prediction across trillions of tokens.\n• **Fine-Tuning (SFT):** Instruction tuning on curated prompt-response datasets.\n• **Alignment (RLHF / DPO):** Optimizing model safety and adherence to human preferences.\n• **RAG (Retrieval-Augmented Generation):** Connecting LLMs to dynamic external vector databases.",
            'subject' => 'AI & Modern Tech Concepts',
            'chapter' => 'Generative AI & LLMs',
            'topic' => 'LLM (Large Language Model) Overview'
        ];
    }
    // 6. Universal "What is <Language / CS Concept>" -> Crisp Definition + Small Example ONLY
    elseif (($universalMatch = synapse_match_what_is_overview($question, $normQuery)) !== null) {
        $directMatch = $universalMatch;
    }
    // 8. What is AI
    elseif (in_array($normQuery, ['what is ai', 'what is artificial intelligence', 'explain ai', 'tell me about ai', 'define ai', 'what is ai in computer science'], true)) {
        $directMatch = [
            'p1' => "* **What is Artificial Intelligence (AI)?**\n**Artificial Intelligence** is the branch of computer science dedicated to building computational systems capable of performing tasks that historically required human intelligence—such as pattern recognition, visual perception, natural language understanding, and complex decision-making.",
            'p2' => "* **The AI Hierarchy (Placement Framework):**\n• **Artificial Intelligence (AI):** The overarching field of intelligent machines and algorithms.\n• **Machine Learning (ML):** A subset of AI where systems learn statistical patterns from data.\n• **Deep Learning (DL):** A subset of ML utilizing multi-layered artificial neural networks.\n• **Generative AI & LLMs:** Modern deep models synthesizing new text, code, or images.",
            'subject' => 'AI & Modern Tech Concepts',
            'chapter' => 'Artificial Intelligence Fundamentals',
            'topic' => 'AI Hierarchy & Overview'
        ];
    }
    // 9. What is LLM
    elseif (in_array($normQuery, ['what is llm', 'what is a large language model', 'what is large language model', 'explain llm', 'tell me about llm'], true)) {
        $directMatch = [
            'p1' => "* **What is a Large Language Model (LLM)?**\nA **Large Language Model** is an advanced artificial intelligence system built upon deep neural network architectures—specifically the **Transformer** self-attention mechanism—and trained on hundreds of billions of words.\n\nLLMs excel at natural language understanding, text synthesis, contextual reasoning, code generation, and conversational problem-solving.",
            'p2' => "* **Key LLM Placement Concepts:**\n• **Self-Attention Mechanism:** Computes contextual relevance between every pair of tokens in a sequence ($Q, K, V$).\n• **Context Window:** The token buffer length the model can process simultaneously (e.g. 8k to 1M tokens).\n• **Hallucination Mitigation:** Using **RAG** (Retrieval-Augmented Generation) to ground generation with verified database records.",
            'subject' => 'AI & Modern Tech Concepts',
            'chapter' => 'Generative AI & LLMs',
            'topic' => 'LLM (Large Language Model) Concepts'
        ];
    }
    // 10. What is Database / DBMS / RDBMS
    elseif (in_array($normQuery, ['what is database', 'what is dbms', 'what is rdbms', 'difference between dbms and rdbms', 'what is a database', 'what is a dbms', 'what is a rdbms'], true) ||
        $cleanQuery === 'what is database' || $cleanQuery === 'what is dbms' || $cleanQuery === 'what is rdbms') {
        $directMatch = [
            'p1' => "* **Database, DBMS, and RDBMS Definitions:**\n\n• **Database:** An organized, persistent electronic collection of structured information or data.\n• **DBMS (Database Management System):** Software that interacts with end users, applications, and the database itself to capture, query, and manage data (e.g., file systems, XML databases).\n• **RDBMS (Relational DBMS):** An advanced DBMS based on Edgar Codd's relational model where data is structured into tables (relations) with rows (tuples) and columns (attributes), enforcing integrity constraints and ACID transactions (e.g., PostgreSQL, MySQL, Oracle).",
            'p2' => "* **Core Placement Pillars of RDBMS:**\n• **Primary Key & Foreign Key:** Enforce entity and referential integrity across related tables.\n• **ACID Compliance:** Ensures enterprise transactions remain atomic, consistent, isolated, and durable.\n• **Indexing (B-Tree):** Reduces query search time from O(N)$ full table scan to O(log N)$ index seek.",
            'subject' => 'SQL & Database Management',
            'chapter' => 'Database Concepts',
            'topic' => 'Database & RDBMS Fundamentals'
        ];
    }
    // 11. VS Comparisons
    // 11a. List vs Tuple
    elseif (strpos($cleanQuery, 'list') !== false && strpos($cleanQuery, 'tuple') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'versus') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false || strpos($cleanQuery, 'and') !== false)) {
        $directMatch = [
            'p1' => "* **List vs. Tuple Comparison (Python):**\n\n• **Mutability:** Lists are **mutable** (elements can be added, removed, or modified in place); Tuples are **immutable** (once instantiated, elements cannot be modified).\n• **Syntax:** Lists use square brackets `[1, 2, 3]`; Tuples use parentheses `(1, 2, 3)`.\n• **Memory & Speed:** Tuples allocate a single fixed memory block and are faster to construct and iterate over; Lists allocate extra capacity to support dynamic amortized O(1)$ append operations.\n• **Dictionary Keys:** Tuples can serve as dictionary keys or set elements (if all elements are hashable); Lists can **never** be dictionary keys because mutable types are unhashable.",
            'p2' => "* **Placement Interview Tip:**\nUse a tuple for fixed records or heterogeneous data (e.g. `(latitude, longitude)` or database rows). Use a list for collections of homogeneous items that grow or shrink dynamically.",
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Python Data Structures',
            'topic' => 'List vs Tuple'
        ];
    }
    // 11b. SQL vs NoSQL
    elseif (strpos($cleanQuery, 'sql') !== false && strpos($cleanQuery, 'nosql') !== false) {
        $directMatch = [
            'p1' => "* **SQL vs. NoSQL Comparison:**\n\n• **Data Model:** SQL databases are **relational** (predefined schemas, tables, rows, columns); NoSQL databases are **non-relational** (Document, Key-Value, Wide-Column, or Graph stores with dynamic JSON-like schemas).\n• **Transactions:** SQL guarantees strict **ACID** properties; NoSQL embraces **BASE** properties (Basically Available, Soft-state, Eventual consistency).\n• **Scaling:** SQL scales primarily **vertically** (increasing CPU, RAM, SSD on a server); NoSQL scales **horizontally** (sharding and distributing data partitions across commodity nodes).\n• **Examples:** SQL: PostgreSQL, MySQL, Oracle; NoSQL: MongoDB, Redis, Apache Cassandra, DynamoDB.",
            'p2' => "* **Placement System Design Tip:**\nChoose SQL for relational integrity, financial transactions, and complex analytical JOINs. Choose NoSQL for high-throughput write-heavy logs, caching, rapidly evolving schemas, or massive horizontal scale.",
            'subject' => 'SQL & Database Management',
            'chapter' => 'Database Architecture',
            'topic' => 'SQL vs NoSQL'
        ];
    }
    // 11c. DELETE vs TRUNCATE
    elseif (strpos($cleanQuery, 'delete') !== false && strpos($cleanQuery, 'truncate') !== false) {
        $directMatch = [
            'p1' => "* **DELETE vs. TRUNCATE Comparison (SQL):**\n\n• **Command Type:** `DELETE` is a **DML** (Data Manipulation Language) command; `TRUNCATE` is a **DDL** (Data Definition Language) command.\n• **WHERE Clause:** `DELETE` supports a `WHERE` clause to filter specific rows; `TRUNCATE` removes **all rows** unconditionally.\n• **Transaction Logging & Speed:** `DELETE` scans and logs each deleted row individually in the transaction log (slow for large tables); `TRUNCATE` deallocates data pages directly and logs only page deallocations (extremely fast).\n• **Rollback:** `DELETE` operations can be rolled back in an active transaction; `TRUNCATE` commits immediately in some engines (though PostgreSQL and SQL Server support rolling back TRUNCATE within an uncommitted transaction).\n• **Identity Counter:** `TRUNCATE` resets auto-increment / identity seed values back to initial state; `DELETE` retains the current counter.",
            'p2' => "* **Placement Interview Takeaway:**\nNever run `DELETE` without a `WHERE` clause in production. Use `TRUNCATE TABLE` when emptying staging or temporary tables.",
            'subject' => 'SQL & Database Management',
            'chapter' => 'SQL DDL & DML Commands',
            'topic' => 'DELETE vs TRUNCATE'
        ];
    }
    // 11d. Primary Key vs Foreign Key
    elseif (strpos($cleanQuery, 'primary key') !== false && strpos($cleanQuery, 'foreign key') !== false) {
        $directMatch = [
            'p1' => "* **Primary Key vs. Foreign Key Comparison:**\n\n• **Purpose:** A **Primary Key (PK)** uniquely identifies each row within its own table; a **Foreign Key (FK)** references a Primary Key or Unique Key in another table to establish a relationship.\n• **Uniqueness & Nullability:** Primary Keys must be strictly **UNIQUE and NOT NULL**; Foreign Keys can contain duplicate values and can be `NULL` (unless defined `NOT NULL`).\n• **Quantity:** A table can have only **one** Primary Key (which may be composite); a table can have **multiple** Foreign Keys pointing to different tables.\n• **Clustered Index:** Primary Keys automatically create a clustered index by default; Foreign Keys do not create indexes automatically (they should be indexed manually for JOIN performance).",
            'p2' => "* **Placement Interview Takeaway:**\nForeign Keys enforce **Referential Integrity**. Cascading rules like `ON DELETE CASCADE` or `ON DELETE SET NULL` prevent orphaned child rows when a parent record is deleted.",
            'subject' => 'SQL & Database Management',
            'chapter' => 'Database Constraints & Keys',
            'topic' => 'Primary Key vs Foreign Key'
        ];
    }
    // 11e. AI vs ML
    elseif ((strpos($cleanQuery, 'ai') !== false && strpos($cleanQuery, 'ml') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false)) ||
        (strpos($cleanQuery, 'artificial intelligence') !== false && strpos($cleanQuery, 'machine learning') !== false)) {
        $directMatch = [
            'p1' => "* **AI vs. Machine Learning (ML) Comparison:**\n\n• **Scope:** **Artificial Intelligence** is the overarching discipline of building intelligent systems capable of human-like decision making; **Machine Learning** is a specific branch/subset of AI.\n• **Methodology:** AI encompasses symbolic AI, expert rule systems, and search trees ($A^*$ algorithm); ML focuses on statistical algorithms that learn patterns directly from training data without being explicitly programmed.\n• **Goal:** AI seeks general intelligent behavior; ML seeks accurate predictive models on specific tasks through data optimization.",
            'p2' => "* **Placement Takeaway:**\nAll Machine Learning is Artificial Intelligence, but not all Artificial Intelligence is Machine Learning (e.g. minimax chess algorithms are AI without ML).",
            'subject' => 'AI & Modern Tech Concepts',
            'chapter' => 'Artificial Intelligence Fundamentals',
            'topic' => 'AI vs ML'
        ];
    }
    // 11f. Deep Learning vs Machine Learning
    elseif (strpos($cleanQuery, 'deep learning') !== false && strpos($cleanQuery, 'machine learning') !== false) {
        $directMatch = [
            'p1' => "* **Deep Learning (DL) vs. Traditional Machine Learning (ML):**\n\n• **Feature Engineering:** Traditional ML requires manual feature extraction (PCA, TF-IDF, domain feature engineering); DL automatically learns hierarchical representations directly from raw data (pixels, text tokens, audio signals).\n• **Architecture:** Traditional ML relies on models like Random Forest, SVM, and XGBoost; DL utilizes multi-layer artificial neural networks (CNNs, RNNs, Transformers).\n• **Hardware & Data Requirements:** Traditional ML works well on small-to-medium tabular datasets on standard CPUs; DL requires massive datasets and GPU/TPU matrix accelerators.",
            'p2' => "* **Placement Takeaway:**\nFor structured enterprise tabular data, Gradient Boosted Decision Trees (XGBoost/LightGBM) frequently outperform Deep Learning with lower compute costs and higher explainability.",
            'subject' => 'AI & Modern Tech Concepts',
            'chapter' => 'Neural Networks & Deep Learning',
            'topic' => 'Deep Learning vs Machine Learning'
        ];
    }
    // 11g. INNER JOIN vs LEFT JOIN
    elseif (strpos($cleanQuery, 'inner join') !== false && strpos($cleanQuery, 'left join') !== false) {
        $directMatch = [
            'p1' => "* **INNER JOIN vs. LEFT JOIN Comparison:**\n\n• **Row Matching:** `INNER JOIN` returns **only rows that have matching values in both tables**; `LEFT JOIN` (or `LEFT OUTER JOIN`) returns **all rows from the left table**, plus matching records from the right table.\n• **Unmatched Left Rows:** In `LEFT JOIN`, if a left row has no match in the right table, all columns from the right table are populated with `NULL`; `INNER JOIN` drops unmatched rows completely.\n• **Result Cardinality:** An `INNER JOIN` row count is $\le$ left table row count (assuming unique join keys); a `LEFT JOIN` row count is always $\ge$ left table row count.",
            'p2' => "* **Placement Interview Trick:**\nTo find records in Table A that have no corresponding record in Table B, use a `LEFT JOIN` with a NULL filter:\n```sql\nSELECT a.*\nFROM table_a a\nLEFT JOIN table_b b ON a.id = b.a_id\nWHERE b.a_id IS NULL;\n```",
            'subject' => 'SQL & Database Management',
            'chapter' => 'SQL Joins & Relational Algebra',
            'topic' => 'SQL Joins (INNER vs LEFT)'
        ];
    }
    // 11h. WHERE vs HAVING
    elseif (strpos($cleanQuery, 'where') !== false && strpos($cleanQuery, 'having') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false)) {
        $directMatch = [
            'p1' => "* **WHERE vs. HAVING Comparison (SQL):**\n\n• **Evaluation Stage:** `WHERE` filters individual rows **before** any aggregation or `GROUP BY` operation; `HAVING` filters aggregated groups **after** `GROUP BY` calculation.\n• **Aggregate Functions:** `WHERE` **cannot** evaluate aggregate functions (`WHERE AVG(salary) > 50000` is illegal); `HAVING` is specifically designed to filter on aggregate functions (`HAVING AVG(salary) > 50000`).\n• **Indexing:** `WHERE` clauses can utilize B-Tree indexes for fast row seeks; `HAVING` filters aggregated intermediate result partitions in memory.",
            'p2' => "* **SQL Query Execution Pipeline (Crucial for Interviews):**\n1. `FROM` & `JOIN`\n2. `WHERE` (row filtering)\n3. `GROUP BY` (grouping)\n4. `HAVING` (group filtering)\n5. `SELECT` (projection)\n6. `DISTINCT`\n7. `ORDER BY` (sorting)\n8. `LIMIT` / `OFFSET`",
            'subject' => 'SQL & Database Management',
            'chapter' => 'SQL Filtering & Grouping',
            'topic' => 'WHERE vs HAVING'
        ];
    }
    // 11i. is vs ==
    elseif ((strpos($normQuery, 'is') !== false && strpos($normQuery, '==') !== false) || $cleanQuery === 'is vs' || strpos($cleanQuery, 'is vs ==') !== false) {
        $directMatch = [
            'p1' => "* **`is` vs. `==` Comparison (Python):**\n\n• **Equality (`==`):** Tests for **value equality** — checks whether two objects have equivalent content by invoking the `__eq__()` method.\n• **Identity (`is`):** Compares **memory identity** — checks whether two variables reference the exact same object in heap memory (`id(a) == id(b)`).\n• **Example:**\n```python\na = [1, 2, 3]\nb = [1, 2, 3]\nprint(a == b)  # True (same values)\nprint(a is b)  # False (different memory addresses)\n```",
            'p2' => "* **Placement Interview Trap (Integer Interning & None):**\n• Always compare singletons with `is`: `if x is None:`, never `if x == None:`.\n• Python pre-allocates and interns small integers between -5 and 256. Therefore `x = 250; y = 250; x is y` evaluates to `True`, but integers outside that range allocate separate heap objects.",
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Python Memory & Internals',
            'topic' => 'Object Identity vs Value Equality (`is` vs `==`)'
        ];
    }
    // 11j. Process vs Thread
    elseif (strpos($cleanQuery, 'process') !== false && strpos($cleanQuery, 'thread') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false)) {
        $directMatch = [
            'p1' => "* **Process vs. Thread Comparison:**\n\n• **Address Space:** A **Process** possesses an independent, isolated virtual memory space; **Threads** within the same process share the same code, data, and heap segments.\n• **Creation & Switching:** Creating and context switching processes involves heavy OS overhead (page table and TLB cache invalidation); Threads are lightweight and switch significantly faster.\n• **Communication:** Processes require Inter-Process Communication (IPC like sockets, pipes, shared memory); Threads communicate directly via shared memory (requiring synchronization primitives like mutexes to prevent race conditions).\n• **Crash Impact:** If one process crashes, other processes remain unaffected; if one thread encounters a fatal exception (like a segmentation fault), the entire parent process can crash.",
            'p2' => "* **Placement Takeaway:**\nUse multi-threading for I/O-bound or shared-memory tasks. Use multi-processing for CPU-bound tasks in languages with a Global Interpreter Lock (GIL) or where memory isolation is paramount.",
            'subject' => 'OS & Computer Networks',
            'chapter' => 'Processes vs Threads, Concurrency & Deadlocks',
            'topic' => 'Process vs Thread Comparison'
        ];
    }
    // 11k. TCP vs UDP
    elseif (strpos($cleanQuery, 'tcp') !== false && strpos($cleanQuery, 'udp') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false)) {
        $directMatch = [
            'p1' => "* **TCP vs. UDP Comparison:**\n\n• **Connection & Reliability:** **TCP** is connection-oriented and guarantees reliable, ordered byte-stream delivery via sequence numbers and ACKs; **UDP** is connectionless, unordered, and provides best-effort datagram delivery with zero delivery guarantees.\n• **Handshake:** TCP establishes connections using a 3-way handshake (SYN, SYN-ACK, ACK); UDP sends datagrams immediately without any connection setup.\n• **Header Overhead:** TCP has a minimum 20-byte header; UDP has a lightweight 8-byte header.\n• **Flow & Congestion Control:** TCP implements sliding window flow control and congestion avoidance (Slow Start, Fast Retransmit); UDP has zero congestion or flow control.",
            'p2' => "* **Placement Use Cases:**\n• **TCP:** Web browsing (HTTP/HTTPS), file transfer (FTP), secure shell (SSH), email (SMTP).\n• **UDP:** Real-time video/audio streaming, online multiplayer gaming, DNS queries, VoIP.",
            'subject' => 'OS & Computer Networks',
            'chapter' => 'TCP vs UDP, Three-Way Handshake & Flow Control',
            'topic' => 'TCP vs UDP Comparison'
        ];
    }
    // 11l. Stack vs Queue
    elseif (strpos($cleanQuery, 'stack') !== false && strpos($cleanQuery, 'queue') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false)) {
        $directMatch = [
            'p1' => "* **Stack vs. Queue Comparison:**\n\n• **Principle:** **Stack** operates on **LIFO** (Last In, First Out) — the newest element inserted is removed first; **Queue** operates on **FIFO** (First In, First Out) — the oldest element inserted is removed first.\n• **Primary Operations:** Stack uses `push()`, `pop()`, and `peek()`; Queue uses `enqueue()`, `dequeue()`, and `peek()`.\n• **Applications:** Stack is used in function call stacks, recursion, backtracking, undo/redo, and syntax parsing; Queue is used in BFS graph traversal, printer spooling, OS task scheduling, and message brokers.",
            'p2' => "* **Complexity Note:**\nBoth Stacks and Queues achieve O(1) constant time complexity for insertions and deletions when backed by dynamic arrays or doubly linked lists.",
            'subject' => 'Data Structures & Algorithms',
            'chapter' => 'Stacks, Queues & Monotonic Stack',
            'topic' => 'Stack vs Queue Comparison'
        ];
    }
    // 11m. Array vs Linked List
    elseif ((strpos($cleanQuery, 'array') !== false || strpos($cleanQuery, 'arrays') !== false) && strpos($cleanQuery, 'linked list') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false)) {
        $directMatch = [
            'p1' => "* **Array vs. Linked List Comparison:**\n\n• **Memory Layout:** Arrays store elements in **contiguous** memory blocks; Linked Lists store elements in non-contiguous nodes linked together via memory pointers.\n• **Random Access:** Arrays provide O(1) constant time random access via index `arr[i]`; Linked Lists require O(N) sequential pointer traversal.\n• **Insertion & Deletion:** Inserting or deleting at the beginning of an array is O(N) due to shifting elements; Linked Lists insert or delete at head in O(1) pointer update.\n• **Cache Locality:** Arrays exhibit superior CPU cache locality and spatial prefetching; Linked Lists suffer from cache misses and pointer memory overhead.",
            'p2' => "* **Placement Takeaway:**\nChoose arrays for read-heavy or indexed operations. Choose linked lists when dynamic size allocation and frequent head/tail insertion without memory reallocation are required.",
            'subject' => 'Data Structures & Algorithms',
            'chapter' => 'Arrays, Two Pointers & Sliding Window',
            'topic' => 'Array vs Linked List Comparison'
        ];
    }
    // 11n. Overloading vs Overriding
    elseif (strpos($cleanQuery, 'overloading') !== false && strpos($cleanQuery, 'overriding') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false)) {
        $directMatch = [
            'p1' => "* **Method Overloading vs. Method Overriding (Java/OOP):**\n\n• **Binding Time:** **Overloading** is resolved at **compile-time** (Static Binding); **Overriding** is resolved at **runtime** (Dynamic Method Dispatch).\n• **Class Context:** Overloading occurs within the same class; Overriding requires an inheritance relationship between parent and child classes.\n• **Method Signature:** Overloading requires different parameter types or parameter counts (return type alone cannot differentiate); Overriding requires identical method names and identical parameter signatures (return type can be covariant).\n• **Private & Static Methods:** Private and static methods can be overloaded, but **cannot** be overridden (static methods undergo method hiding).",
            'p2' => "* **Placement Takeaway:**\nOverriding enforces runtime polymorphism. In Java, always decorate overridden methods with `@Override` so the compiler catches accidental signature discrepancies.",
            'subject' => 'Java & OOPs Mastery',
            'chapter' => 'OOPs 4 Pillars: Encapsulation, Inheritance, Polymorphism, Abstraction',
            'topic' => 'Method Overloading vs Method Overriding'
        ];
    }
    // 11o. StateFlow vs SharedFlow
    elseif (strpos($cleanQuery, 'stateflow') !== false && strpos($cleanQuery, 'sharedflow') !== false && (strpos($cleanQuery, 'vs') !== false || strpos($cleanQuery, 'difference') !== false || strpos($cleanQuery, 'compare') !== false)) {
        $directMatch = [
            'p1' => "* **StateFlow vs. SharedFlow Comparison (Kotlin Coroutines):**\n\n• **State vs. Event:** **StateFlow** is a state-holder observable designed to represent persistent UI state (e.g. `UiState.Loading`); **SharedFlow** is an event bus designed for one-shot transient events (e.g. navigation, show snackbar).\n• **Initial Value:** StateFlow requires an initial value upon instantiation; SharedFlow does not require an initial value.\n• **Replay Cache:** StateFlow has a fixed replay cache of 1 (new subscribers immediately receive the latest value); SharedFlow has a configurable replay buffer (defaults to 0).\n• **Conflation:** StateFlow conflates consecutive identical values (will not re-emit if state has not changed); SharedFlow emits every single event regardless of value equality.",
            'p2' => "* **Placement Android Architecture Tip:**\nExpose `StateFlow<UiState>` from ViewModels for UI screens, and expose `SharedFlow<UiEvent>` for one-off actions that should not re-trigger when the user rotates their screen.",
            'subject' => 'Android & App Architecture',
            'chapter' => 'Kotlin Coroutines & StateFlow / SharedFlow for Async Work',
            'topic' => 'StateFlow vs SharedFlow Comparison'
        ];
    }
    // 12. How to / Code / Example
    // 12a. Reverse a string
    elseif (strpos($cleanQuery, 'reverse') !== false && (strpos($cleanQuery, 'string') !== false || strpos($cleanQuery, 'str') !== false)) {
        $directMatch = [
            'p1' => "* **How to Reverse a String in Python:**\n\n**Approach 1: Extended Slicing (Most Pythonic - O(N)$ Time, O(N)$ Space):**\n```python\ndef reverse_string(s: str) -> str:\n    return s[::-1]\n\nprint(reverse_string(\"placement\"))  # Output: tnemecalp\n```\n\n**Approach 2: Two-Pointer Technique (Mutable Character Array - O(N)$ Time, O(1)$ Auxiliary Space):**\n```python\ndef reverse_two_pointer(s: str) -> str:\n    chars = list(s)\n    left, right = 0, len(chars) - 1\n    while left < right:\n        chars[left], chars[right] = chars[right], chars[left]\n        left += 1\n        right -= 1\n    return \"\".join(chars)\n```",
            'p2' => "* **Placement Interview Tip:**\nBecause Python strings are strictly immutable, slicing `s[::-1]` creates a new string object in memory. If an interviewer asks to reverse a string in-place with O(1)$ extra memory, convert to a `list` and use two pointers.",
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Python Strings & Algorithms',
            'topic' => 'Reverse a String'
        ];
    }
    // 12b. Second highest salary
    elseif (strpos($cleanQuery, 'second highest salary') !== false || strpos($cleanQuery, '2nd highest salary') !== false || (strpos($cleanQuery, 'highest salary') !== false && strpos($cleanQuery, 'second') !== false)) {
        $directMatch = [
            'p1' => "* **Find Second Highest Salary in SQL:**\n\n**Approach 1: Correlated Subquery (Universal ANSI SQL):**\n```sql\nSELECT MAX(salary) AS second_highest_salary\nFROM employees\nWHERE salary < (\n    SELECT MAX(salary)\n    FROM employees\n);\n```\n\n**Approach 2: Window Function (`DENSE_RANK` - Handles ties correctly):**\n```sql\nWITH RankedSalaries AS (\n    SELECT salary,\n           DENSE_RANK() OVER (ORDER BY salary DESC) AS rnk\n    FROM employees\n)\nSELECT salary AS second_highest_salary\nFROM RankedSalaries\nWHERE rnk = 2\nLIMIT 1;\n```",
            'p2' => "* **Placement Interview Trap:**\nNever use `ORDER BY salary DESC LIMIT 1 OFFSET 1` without handling duplicates. If multiple employees share the top salary, `LIMIT 1 OFFSET 1` returns the highest salary again. Always use `DENSE_RANK()` or `MAX() < (SELECT MAX())`.",
            'subject' => 'SQL & Database Management',
            'chapter' => 'SQL Interview Queries',
            'topic' => 'Second Highest Salary Query'
        ];
    }
    // 12c. Palindrome
    elseif (strpos($cleanQuery, 'palindrome') !== false) {
        $directMatch = [
            'p1' => "* **Check Palindrome (Python):**\n\n```python\ndef is_palindrome(s: str) -> bool:\n    # Filter alphanumeric characters and convert to lowercase\n    clean = [c.lower() for c in s if c.isalnum()]\n    \n    left, right = 0, len(clean) - 1\n    while left < right:\n        if clean[left] != clean[right]:\n            return False\n        left += 1\n        right -= 1\n    return True\n\nprint(is_palindrome(\"A man, a plan, a canal: Panama\"))  # True\nprint(is_palindrome(\"race a car\"))  # False\n```",
            'p2' => "* **Complexity & Edge Cases:**\n• **Time Complexity:** O(N)$ where N$ is the length of the string.\n• **Space Complexity:** O(1)$ auxiliary space if checking characters directly with index pointers and `s[left].isalnum()`.\n• **Edge Cases:** Empty strings and single-character strings are valid palindromes.",
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Two-Pointer Algorithms',
            'topic' => 'Palindrome Verification'
        ];
    }
    // 12d. Fibonacci
    elseif (strpos($cleanQuery, 'fibonacci') !== false) {
        $directMatch = [
            'p1' => "* **Fibonacci Series in Python (O(N)$ Time, O(1)$ Space):**\n\n```python\ndef fibonacci_sequence(n: int) -> list[int]:\n    if n <= 0:\n        return []\n    if n == 1:\n        return [0]\n    \n    seq = [0, 1]\n    for _ in range(2, n):\n        seq.append(seq[-1] + seq[-2])\n    return seq\n\nprint(fibonacci_sequence(8))  # [0, 1, 1, 2, 3, 5, 8, 13]\n```",
            'p2' => "* **Placement Interview Note:**\nNaive recursion `fib(n-1) + fib(n-2)` takes exponential $O(2^N)$ time due to repeated subproblem calculations. Explain Dynamic Programming (Memoization / Tabulation) to achieve O(N)$ time, or Matrix Exponentiation for O(log N)$ time.",
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Algorithmic Problem Solving',
            'topic' => 'Fibonacci Sequence'
        ];
    }
    // 12e. Prime Number
    elseif (strpos($cleanQuery, 'prime number') !== false || strpos($cleanQuery, 'check prime') !== false || (strpos($cleanQuery, 'prime') !== false && (strpos($cleanQuery, 'number') !== false || strpos($cleanQuery, 'is prime') !== false || strpos($cleanQuery, 'check') !== false))) {
        $directMatch = [
            'p1' => "* **Check Prime Number ($O(\sqrt{N})$ Time Complexity):**\n\n```python\ndef is_prime(n: int) -> bool:\n    if n <= 1:\n        return False\n    if n <= 3:\n        return True\n    if n % 2 == 0 or n % 3 == 0:\n        return False\n    \n    # Check factors of 6k +/- 1 up to sqrt(n)\n    i = 5\n    while i * i <= n:\n        if n % i == 0 or n % (i + 2) == 0:\n            return False\n        i += 6\n    return True\n\nprint(is_prime(29))  # True\nprint(is_prime(1))   # False\n```",
            'p2' => "* **Mathematical Proof:**\nEvery composite integer $n$ has at least one prime divisor less than or equal to $\sqrt{n}$. If no divisor is found up to $\lfloor \sqrt{n} \rfloor$, $n$ is guaranteed to be prime.",
            'subject' => 'Python & Coding Logic',
            'chapter' => 'Mathematical Algorithms',
            'topic' => 'Prime Number Verification'
        ];
    }

    if ($directMatch !== null) {
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $directMatch['p1'],
                'paragraph2' => $directMatch['p2'],
                'answer' => $directMatch['p1'] . "\n\n" . $directMatch['p2'],
                'matched_subject' => $directMatch['subject'],
                'matched_chapter' => $directMatch['chapter'],
                'matched_topic' => $directMatch['topic'],
                'confidence_score' => 99.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    $tokens = synapse_tokenize($normQuery, $stopWords);
    $conceptTokens = [];
    $subjectTokens = [];
    foreach ($tokens as $t) {
        if (in_array($t, $genericSubjectWords, true)) {
            $subjectTokens[] = $t;
        } else {
            $conceptTokens[] = $t;
        }
    }

    $bestChunk = null;
    $bestScore = 0.0;
    $skipLooseRagForFollowUp = (
        preg_match('/\b(?:from\s+scratch|basics?|any\s+subject|what\s+can\s+you|how\s+can\s+you)\b/i', $normQuery) === 1
    );

    if (!$skipLooseRagForFollowUp) {
        foreach ($chunks as $chunk) {
            $score = 0.0;
            $matchedConceptTokens = 0;

            $normTopic = strtolower($chunk['topic'] ?? '');
            $normChapter = strtolower($chunk['chapter'] ?? '');
            $normSubject = strtolower($chunk['subject'] ?? '');
            $normDef = strtolower($chunk['definition'] ?? '');
            $normContent = strtolower($chunk['content'] ?? '');
            $normFormula = strtolower($chunk['formula'] ?? $chunk['formulaOrCoreRule'] ?? '');

            $titleTokens = array_merge(synapse_tokenize($normChapter, $stopWords), synapse_tokenize($normTopic, $stopWords));
            $titleStems = array_map('synapse_stem', $titleTokens);

            $kwList = $chunk['keywords'] ?? [];
            $kwPhrases = array_map('strtolower', $kwList);
            $kwStems = [];
            foreach ($kwPhrases as $kw) {
                foreach (synapse_tokenize($kw, $stopWords) as $kt) {
                    $kwStems[] = synapse_stem($kt);
                }
            }

            $bodyTokens = array_merge(
                synapse_tokenize($normDef, $stopWords),
                synapse_tokenize($normContent, $stopWords),
                synapse_tokenize($normFormula, $stopWords)
            );
            $bodyStems = array_map('synapse_stem', $bodyTokens);

            $genericCodeWords = ['code', 'codes', 'program', 'programs', 'example', 'examples', 'snippet', 'addition', 'multiplication', 'subtraction', 'division', 'sum', 'write', 'give'];
            $hasHttpDomainHint = (strpos($normQuery, 'http') !== false || strpos($normQuery, 'status') !== false || strpos($normQuery, 'auth') !== false || strpos($normQuery, 'header') !== false);
            foreach ($conceptTokens as $ct) {
                if (strlen($ct) < 2) continue;
                if (!$hasHttpDomainHint && in_array($ct, $genericCodeWords, true)) continue;
                $cStem = synapse_stem($ct);
                $tokenMatched = false;

                // Strict whole-token / stem matching (prevents "go" matching "google")
                if (in_array($ct, $titleTokens, true) || in_array($cStem, $titleStems, true)) {
                    $score += 15.0;
                    $tokenMatched = true;
                }

                if (in_array($ct, $kwPhrases, true) || in_array($cStem, $kwPhrases, true) || in_array($cStem, $kwStems, true)) {
                    $score += 10.0;
                    $tokenMatched = true;
                }

                if (in_array($ct, $bodyTokens, true) || in_array($cStem, $bodyStems, true)) {
                    $score += 3.0;
                    $tokenMatched = true;
                }

                if ($tokenMatched) {
                    $matchedConceptTokens++;
                }
            }

            foreach ($kwPhrases as $kw) {
                if (strlen($kw) >= 4 && preg_match('/\b' . preg_quote($kw, '/') . '\b/i', $normQuery) && !in_array($kw, $genericSubjectWords, true)) {
                    $score += 15.0;
                    $matchedConceptTokens++;
                }
            }

            if ($matchedConceptTokens > 0) {
                $chunkSubjectStem = synapse_stem($normSubject);
                foreach ($subjectTokens as $st) {
                    $stStem = synapse_stem($st);
                    if ($normSubject === $st || $chunkSubjectStem === $stStem || strpos($normSubject, $st) !== false) {
                        $score += 1.0;
                        break;
                    }
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestChunk = $chunk;
            }
        }
    }

    $tokenCount = max(count($conceptTokens), 1);
    $normalizedScore = min(1.0, $bestScore / ($tokenCount * 25.0));
    $isElaborated = (strpos($normQuery, 'elaborate') !== false || strpos($normQuery, 'in detail') !== false || strpos($normQuery, 'deep dive') !== false || strpos($normQuery, 'detailed') !== false);
    $isShort = (
        strpos($normQuery, 'short') !== false ||
        strpos($normQuery, 'chinadha') !== false ||
        strpos($normQuery, 'brief') !== false ||
        strpos($normQuery, 'quick') !== false ||
        strpos($normQuery, 'concise') !== false ||
        strpos($normQuery, 'summarize') !== false
    );

    if ($bestChunk !== null && $bestScore >= 18.0 && $normalizedScore >= 0.45) {
        $subject = $bestChunk['subject'] ?? 'Placement Prep';
        $chapter = $bestChunk['chapter'] ?? $bestChunk['topic'] ?? '';
        $topic = $bestChunk['topic'] ?? $chapter;
        $def = trim($bestChunk['definition'] ?? '');
        $formula = trim($bestChunk['formula'] ?? $bestChunk['formulaOrCoreRule'] ?? '');
        $example = trim($bestChunk['worked_example'] ?? $bestChunk['workedExample'] ?? '');
        $content = trim($bestChunk['content'] ?? '');

        // Generate Real-Life Analogy
        $normSub = strtolower($subject);
        $normTop = strtolower($topic);
        if (strpos($normSub, 'python') !== false) {
            $analogy = (strpos($normTop, 'mutab') !== false)
                ? "Think of an immutable object as an engraved metal plaque: its content cannot change without casting an entirely new plaque. A mutable object is like a whiteboard where you can erase and rewrite items in-place."
                : "Think of $topic like a specialized tool in an engineer's toolkit, designed to simplify execution and prevent runtime bugs.";
            $interviewTip = "Top tech rounds test edge cases such as mutating containers while iterating, and difference between O(1) hash map operations vs O(N) linear scans.";
        } elseif (strpos($normSub, 'sql') !== false) {
            $analogy = (strpos($normTop, 'join') !== false)
                ? "Think of an INNER JOIN like two RSVP guest lists: only guests whose names appear on BOTH lists get admitted to the party. A LEFT JOIN admits everyone from the main list, adding details if available."
                : "Think of $topic as an architectural foundation for relational data integrity and deterministic query plans.";
            $interviewTip = "Interviewers evaluate query execution plans (EXPLAIN), sargable WHERE conditions, and index selectivity to avoid costly full-table scans.";
        } elseif (strpos($normSub, 'ai') !== false) {
            $analogy = (strpos($normTop, 'rag') !== false)
                ? "Think of RAG like giving an intelligent student an open-book library during an exam so they retrieve verified facts rather than relying solely on memory."
                : "Think of $topic like tuning soundboard equalizer knobs in real-time until audio distortion is minimized.";
            $interviewTip = "Expect questions contrasting fine-tuning vs retrieval architectures, handling hallucination, and balancing latency vs model accuracy.";
        } else {
            $analogy = "Think of relative speed and rates like walking on an airport moving walkway: your speeds combine when walking with the direction and subtract when walking against it.";
            $interviewTip = "Apply shortcut elimination: inspect unit digits, test divisibility rules, and eliminate mathematically absurd options first to solve under 45 seconds.";
        }

        $bPrefix = $useEmojis ? "📘 " : "* ";
        $fPrefix = $useEmojis ? "⚡ " : "* ";
        $ePrefix = $useEmojis ? "💡 " : "* ";

        if ($isShort) {
            $p1 = "$def";
            $p2Parts = [];
            if ($includeFormulas && !empty($formula)) {
                $p2Parts[] = "$formula";
            }
            if ($includeExamples && !empty($example)) {
                $p2Parts[] = "$example";
            }
            $p2Parts[] = "Would you like to go deeper into **$topic**, see another example, or take a quick **$subject** quiz?";
            $p2 = implode("\n\n", $p2Parts);
            $fullAnswer = trim($p1 . (empty($p2) ? "" : "\n\n" . $p2));
        } elseif ($isElaborated) {
            $p1 = "$content\n\n$analogy" .
                  ($includeFormulas && !empty($formula) ? "\n\n$formula" : "");
            $p2Parts = [];
            if ($includeExamples && !empty($example)) {
                $p2Parts[] = "$example";
            }
            $p2Parts[] = "Ready to try a quick **$subject** quiz on **$topic**, or want another example?";
            $p2 = implode("\n\n", $p2Parts);
            $fullAnswer = trim($p1 . (empty($p2) ? "" : "\n\n" . $p2));
        } else {
            // Natural, conversational ChatGPT/Gemini-style explanation (no rigid textbook headers)
            $p1 = "$def" . (!empty($analogy) ? "\n\n$analogy" : "");
            $p2Parts = [];
            if ($includeFormulas && !empty($formula)) {
                $p2Parts[] = "$formula";
            }
            if ($includeExamples && !empty($example)) {
                $p2Parts[] = "$example";
            }
            $p2Parts[] = "Would you like to start from the basics, see another example, or take a quick **$subject** quiz?";
            $p2 = implode("\n\n", $p2Parts);
            $fullAnswer = trim($p1 . (empty($p2) ? "" : "\n\n" . $p2));
        }

        echo json_encode([
            'status' => 'success',
            'success' => true,
            'data' => [
                'question' => $question,
                'paragraph1' => $p1,
                'paragraph2' => $p2,
                'answer' => $fullAnswer,
                'matched_subject' => $subject,
                'matched_chapter' => $chapter,
                'matched_topic' => $topic,
                'confidence_score' => $bestScore,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Match all greeting variations cleanly if LLM was unavailable
    $pureGreetingOnly = (bool)preg_match('/^(?:hi+|hey+|he+y+|he+l+o+|yo+|su+p+|vanakkam|namaste|gm|gn|bro+|thala+)$/i', trim($normQuery));
    if ($pureGreetingOnly) {
        $greetReply = !empty($preferredName)
            ? "Hey $preferredName! 👋 I'm doing great and ready to help—what would you like to study, code, or chat about today?"
            : "Hey! 👋 I'm doing great and ready to help—what would you like to study, code, or chat about today?";
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'reply' => $greetReply,
            'data' => [
                'question' => $question,
                'reply' => $greetReply,
                'paragraph1' => $greetReply,
                'paragraph2' => '',
                'answer' => $greetReply,
                'matched_subject' => 'Conversational',
                'matched_chapter' => 'Greeting',
                'matched_topic' => 'Greeting',
                'confidence_score' => 100.0,
                'tutor_name' => 'SYNAPSE AI',
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit();
    }

    // Never return a robotic "I couldn't match that to a specific topic" error
    $honestReply = "I'm right here with you! Tell me a bit more about what you're working on—whether it's coding (C, Python, Java, Kotlin), SQL, DSA, math, or a quick 10-minute quiz, we can dive right in!";
    echo json_encode([
        'status' => 'success',
        'success' => true,
        'reply' => $honestReply,
        'data' => [
            'question' => $question,
            'reply' => $honestReply,
            'paragraph1' => $honestReply,
            'paragraph2' => '',
            'answer' => $honestReply,
            'matched_subject' => null,
            'matched_chapter' => null,
            'matched_topic' => null,
            'confidence_score' => 70.0,
            'tutor_name' => 'SYNAPSE AI',
            'created_at' => date('Y-m-d H:i:s')
        ]
    ]);
    exit();

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'success' => false,
        'message' => 'AI Tutor error: ' . $e->getMessage()
    ]);
}
