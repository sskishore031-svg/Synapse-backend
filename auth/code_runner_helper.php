<?php
// Multi-Language Code Sandbox Runner for SYNAPSE AI Tutor

function synapse_run_process($cmd, $cwd, $timeoutSec = 5, $stdinText = '') {
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes, $cwd);
    if (!is_resource($proc)) {
        return ['code' => -1, 'stdout' => '', 'stderr' => 'Process failed to start.'];
    }
    if ($stdinText !== '') {
        fwrite($pipes[0], $stdinText);
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $start = microtime(true);

    while (true) {
        $status = proc_get_status($proc);
        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);

        if (!$status['running']) {
            break;
        }
        if ((microtime(true) - $start) > $timeoutSec) {
            proc_terminate($proc, 9);
            $stderr .= "\nExecution timed out after {$timeoutSec}s.";
            break;
        }
        usleep(50000);
    }

    $stdout .= stream_get_contents($pipes[1]);
    $stderr .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    return [
        'code' => $exitCode,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
    ];
}

function synapse_detect_code_language($code) {
    if (preg_match('/^\s*<\?php/i', $code) || (strpos($code, '$') !== false && preg_match('/\b(echo|print_r|var_dump)\b/', $code))) {
        return 'PHP';
    }
    if (preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|CREATE\s+TABLE)\b/i', $code) && preg_match('/\b(FROM|INTO|VALUES|TABLE)\b/i', $code)) {
        return 'SQL';
    }
    if (preg_match('/\bpublic\s+static\s+void\s+main\b|\bSystem\.out\.print/', $code)) {
        return 'Java';
    }
    if (preg_match('/#include\s*<iostream>|\bstd::cout\b|\bcout\s*<</', $code)) {
        return 'C++';
    }
    if (preg_match('/#include\s*<stdio\.h>|\bprintf\s*\(/', $code)) {
        return 'C';
    }
    if (preg_match('/\bconsole\.log\s*\(|\bfunction\s+\w+\s*\(|\b(const|let|var)\s+\w+\s*=/', $code)) {
        return 'JavaScript';
    }
    if (preg_match('/\b(def\s+\w+|import\s+\w+|print\s*\(|for\s+\w+\s+in\s+|while\s+.+:|elif\s+)/', $code)) {
        return 'Python';
    }
    return null;
}

function synapse_explain_code($lang, $code) {
    $points = [];
    if ($lang === 'Python') {
        if (preg_match_all('/\bclass\s+([A-Za-z_]\w*)/', $code, $cm) && !empty($cm[1])) {
            $points[] = "Defines class(es): `" . implode('`, `', array_unique($cm[1])) . "`.";
        }
        if (preg_match_all('/\bdef\s+([A-Za-z_]\w*)\s*\(/', $code, $fm) && !empty($fm[1])) {
            $methods = array_slice(array_unique($fm[1]), 0, 8);
            $points[] = "Implements function(s)/method(s): `" . implode('()`, `', $methods) . "()`.";
        }
        if (preg_match('/\[.+\s+for\s+\w+\s+in\s+.+\]/', $code)) $points[] = "Uses a **list comprehension** to transform/filter items concisely.";
        if (preg_match('/\bwhile\b/', $code)) $points[] = "Runs a `while` loop (e.g., interactive menu or iterative condition).";
        if (preg_match('/\bfor\s+\w+\s+in\s+/', $code)) $points[] = "Iterates through elements using a `for` loop.";
        if (preg_match('/\binput\s*\(/', $code)) $points[] = "Reads user input via `input()` (simulated automatically if no custom `stdin` is provided).";
        if (preg_match('/\bprint\s*\(/', $code)) $points[] = "Outputs evaluated results via `print()`.";
    } elseif ($lang === 'Java') {
        $points[] = "Defines a Java class with `public static void main(String[] args)` as the JVM entry point.";
        if (strpos($code, 'System.out.print') !== false) $points[] = "Prints output to standard output using `System.out.println` / `print`.";
    } elseif ($lang === 'C' || $lang === 'C++') {
        $points[] = "Includes standard I/O headers and executes `main()` as the compiled native entry point.";
    } elseif ($lang === 'JavaScript') {
        $points[] = "Executes JavaScript statements in the Node.js runtime.";
        if (strpos($code, 'console.log') !== false) $points[] = "Logs output using `console.log()`.";
    } elseif ($lang === 'SQL') {
        $points[] = "Executes relational SQL statements against an isolated in-memory SQLite sandbox.";
    } elseif ($lang === 'PHP') {
        $points[] = "Executes PHP statements on the CLI runtime.";
    }
    if (empty($points)) {
        $points[] = "Executes the {$lang} statements sequentially and returns standard output.";
    }
    return "- " . implode("\n- ", $points);
}

function synapse_format_flattened_python($code) {
    if (strpos($code, "\n") !== false) {
        return $code;
    }
    // Reconstruct newlines & indentation for single-line flattened Python
    $formatted = preg_replace('/:\s+(?=[a-zA-Z_])/', ":\n    ", $code);
    $formatted = preg_replace('/(?<!\n    )\s+(for\s+\w+\s+in\s+)/', "\n    $1", $formatted);
    $formatted = preg_replace('/(?<!\n    )\s+(while\s+[^:]+:)/', "\n    $1", $formatted);
    $formatted = preg_replace('/\s+(yield\s+)/', "\n        $1", $formatted);
    $formatted = preg_replace('/\s+(return\s+)/', "\n    $1", $formatted);
    $formatted = preg_replace('/\s+([a-zA-Z_]\w*(?:\s*,\s*[a-zA-Z_]\w*)*\s*=\s*[^=\n]+)(?=\s*$|\n)/', "\n        $1", $formatted);
    $formatted = preg_replace('/\s+(print\s*\()/', "\n\n$1", $formatted);
    return trim($formatted);
}

function synapse_generate_default_stdin($code) {
    $lower = strtolower($code);
    if (strpos($lower, 'deposit') !== false || strpos($lower, 'withdraw') !== false || strpos($lower, 'account') !== false) {
        return "Tharun\n1000\n2\n500\n4\n5\n0\nexit\n";
    }
    if (preg_match('/\b(option|choice|menu)\b/', $lower)) {
        return "1\n10\n2\n5\n0\nexit\n";
    }
    return "Tharun\n10\n5\n1\n0\nexit\nno\n";
}

function synapse_try_execute_code($rawInput, $customStdin = '') {
    $code = trim((string)$rawInput);
    if ($code === '') return null;

    // Strip markdown code fences if pasted with ```lang ... ```
    if (preg_match('/^```[a-zA-Z0-9+#_-]*\s*\R([\s\S]*?)\R```$/', $code, $m)) {
        $code = trim($m[1]);
    }

    $lang = synapse_detect_code_language($code);
    if ($lang === null) {
        return null;
    }

    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synapse_run_' . uniqid('', true);
    @mkdir($tmpDir, 0777, true);

    $output = '';
    $error = '';

    $needsInput = preg_match('/\b(input\s*\(|scanf\s*\(|cin\s*>>|Scanner\s*\(|readline\s*\()/i', $code);
    $stdinToUse = trim((string)$customStdin) !== ''
        ? rtrim((string)$customStdin, "\r\n") . "\n"
        : ($needsInput ? synapse_generate_default_stdin($code) : '');

    try {
        if ($lang === 'Python') {
            $pyCode = synapse_format_flattened_python($code);
            $sampleCallAdded = false;
            if (strpos($pyCode, 'print(') === false && preg_match('/\bdef\s+([A-Za-z_]\w*)\s*\(([^)]*)\)/', $pyCode, $fm)) {
                $fnName = $fm[1];
                $isGen = strpos($pyCode, 'yield ') !== false;
                $arg = trim($fm[2]) !== '' ? '6' : '';
                $pyCode .= $isGen ? "\n\nprint(list({$fnName}({$arg})))" : "\n\nprint({$fnName}({$arg}))";
                $sampleCallAdded = true;
            }
            if ($needsInput) {
                $eofGuard = "import builtins as _b, sys as _s\n_orig_in = _b.input\ndef _safe_in(p=''):\n    try:\n        return _orig_in(p)\n    except EOFError:\n        print('[End of simulated input]')\n        _s.exit(0)\n_b.input = _safe_in\n";
                $pyCode = $eofGuard . $pyCode;
            }
            $file = $tmpDir . DIRECTORY_SEPARATOR . 'main.py';
            file_put_contents($file, $pyCode);
            $res = synapse_run_process("python \"$file\"", $tmpDir, 5, $stdinToUse);
            $output = $res['stdout'];
            $error = $res['stderr'];
            if ($sampleCallAdded && $error === '' && $output !== '') {
                $output = "(Sample call: {$fnName}(" . ($arg ?: '') . "))\n" . $output;
            }
        } elseif ($lang === 'JavaScript') {
            $file = $tmpDir . DIRECTORY_SEPARATOR . 'main.js';
            file_put_contents($file, $code);
            $nodeBin = file_exists('C:\\Program Files\\nodejs\\node.exe') ? '"C:\\Program Files\\nodejs\\node.exe"' : 'node';
            $res = synapse_run_process("$nodeBin \"$file\"", $tmpDir, 5);
            $output = $res['stdout'];
            $error = $res['stderr'];
        } elseif ($lang === 'PHP') {
            $file = $tmpDir . DIRECTORY_SEPARATOR . 'main.php';
            $phpCode = preg_match('/^\s*<\?php/i', $code) ? $code : "<?php\n" . $code;
            file_put_contents($file, $phpCode);
            $phpBin = file_exists('C:\\xampp\\php\\php.exe') ? '"C:\\xampp\\php\\php.exe"' : 'php';
            $res = synapse_run_process("$phpBin \"$file\"", $tmpDir, 5);
            $output = $res['stdout'];
            $error = $res['stderr'];
        } elseif ($lang === 'Java') {
            $className = 'Main';
            if (preg_match('/\b(?:public\s+)?class\s+([A-Za-z_][A-Za-z0-9_]*)/', $code, $cm)) {
                $className = $cm[1];
            }
            $file = $tmpDir . DIRECTORY_SEPARATOR . $className . '.java';
            file_put_contents($file, $code);
            $comp = synapse_run_process("javac \"$file\"", $tmpDir, 5);
            if ($comp['code'] !== 0) {
                $error = $comp['stderr'] ?: $comp['stdout'];
            } else {
                $run = synapse_run_process("java -cp \"$tmpDir\" $className", $tmpDir, 5);
                $output = $run['stdout'];
                $error = $run['stderr'];
            }
        } elseif ($lang === 'C' || $lang === 'C++') {
            $ext = ($lang === 'C++') ? 'cpp' : 'c';
            $compiler = ($lang === 'C++') ? 'g++' : 'gcc';
            $src = $tmpDir . DIRECTORY_SEPARATOR . "main.$ext";
            $exe = $tmpDir . DIRECTORY_SEPARATOR . 'main.exe';
            file_put_contents($src, $code);
            $comp = synapse_run_process("$compiler \"$src\" -o \"$exe\"", $tmpDir, 5);
            if ($comp['code'] !== 0) {
                $error = $comp['stderr'] ?: 'Compiler not available or compilation failed.';
            } else {
                $run = synapse_run_process("\"$exe\"", $tmpDir, 5);
                $output = $run['stdout'];
                $error = $run['stderr'];
            }
        } elseif ($lang === 'SQL') {
            $pdoMem = new PDO('sqlite::memory:');
            $pdoMem->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            // Seed sample students table for quick SELECT demos
            $pdoMem->exec("CREATE TABLE IF NOT EXISTS students (id INTEGER PRIMARY KEY, name TEXT, score INTEGER, track TEXT)");
            $pdoMem->exec("INSERT INTO students (name, score, track) VALUES ('Tharun', 92, 'Python'), ('Kishore', 88, 'SQL'), ('Ananya', 95, 'DSA')");

            $stmts = array_filter(array_map('trim', explode(';', $code)));
            $rowsOut = [];
            foreach ($stmts as $sql) {
                $stmt = $pdoMem->query($sql);
                if ($stmt && $stmt->columnCount() > 0) {
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    if (empty($rows)) {
                        $rowsOut[] = "(0 rows returned)";
                    } else {
                        $cols = array_keys($rows[0]);
                        $rowsOut[] = implode(' | ', $cols);
                        $rowsOut[] = str_repeat('-', strlen(implode(' | ', $cols)));
                        foreach ($rows as $r) {
                            $rowsOut[] = implode(' | ', array_map('strval', array_values($r)));
                        }
                    }
                }
            }
            $output = implode("\n", $rowsOut);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }

    // Clean up temp directory
    foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);

    // Sanitize local temp file paths from any compiler/runtime error messages
    if ($error !== '') {
        $error = preg_replace('/[A-Za-z]:\\\\[^\s"\']*\\\\([^\\\\\s"\']+)/', '$1', $error);
    }

    // Optional 12s Ollama qwen2.5-coder:3b explanation for executed code
    $ollamaExplanation = null;
    $ch = @curl_init('http://127.0.0.1:11434/api/generate');
    if ($ch) {
        $prompt = "Explain this {$lang} code step-by-step in 3-5 concise bullet points based on its actual output.\n\nCode:\n{$code}\n\nOutput:\n" . ($error !== '' ? $error : $output);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'model' => 'qwen2.5-coder:3b',
            'prompt' => $prompt,
            'stream' => false,
            'options' => ['temperature' => 0.3, 'num_predict' => 260],
        ]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        $ores = @curl_exec($ch);
        $ocode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($ocode >= 200 && $ocode < 300 && !empty($ores)) {
            $odata = json_decode($ores, true);
            if (!empty($odata['response'])) {
                $ollamaExplanation = trim((string)$odata['response']);
            }
        }
    }

    $explanation = $ollamaExplanation ?: synapse_explain_code($lang, $code);
    $actualBlock = $error !== ''
        ? "**Error / Compiler Output:**\n```text\n{$error}\n```"
        : "**Actual Output:**\n```text\n" . ($output !== '' ? $output : '(no output)') . "\n```";

    $reply = "**Detected Language:** {$lang}\n\n{$actualBlock}\n\n**Step-by-Step Explanation:**\n{$explanation}";

    return [
        'reply' => $reply,
        'matched_subject' => $lang,
        'matched_topic' => 'Code Execution',
    ];
}
