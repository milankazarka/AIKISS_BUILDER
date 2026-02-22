#!/usr/bin/env php
<?php
/**
 * AIKISS Production Unit Builder v3.2 (VERBOSE EDITION)
 * Immutable core.
 * Full instrumentation mode.
 */

declare(strict_types=1);

const MAX_ITERATIONS = 20;
const GENERATED_DIR = __DIR__ . '/generated_units';
const AIKISS_PRIMER_PATH = __DIR__ . '/AIKISS_PRIMER.txt';
const VERBOSE = true;

/* ===============================
   ANSI COLORS
================================= */
function c(string $text, string $color): string {
    $colors = [
        "red" => "0;31",
        "green" => "0;32",
        "yellow" => "1;33",
        "blue" => "0;34",
        "magenta" => "0;35",
        "cyan" => "0;36",
        "white" => "1;37"
    ];
    return "\033[" . ($colors[$color] ?? "0") . "m$text\033[0m";
}

function section(string $title, string $color = "cyan"): void {
    echo "\n" . c(str_repeat("=", 70), $color) . "\n";
    echo c(">>> $title\n", $color);
    echo c(str_repeat("=", 70), $color) . "\n\n";
}

function fail(string $msg): void {
    fwrite(STDERR, c("[FATAL] $msg\n", "red"));
    exit(1);
}

function env_or_fail(string $key): string {
    $v = getenv($key);
    if (!$v) fail("Missing environment variable: $key");
    return $v;
}

if (!file_exists(AIKISS_PRIMER_PATH)) {
    fail("AIKISS primer file not found.");
}
$AIKISS_PRIMER = file_get_contents(AIKISS_PRIMER_PATH);

if ($argc < 2) fail("Usage: php aikiss_builder.php spec.json");
$specFile = $argv[1];
if (!file_exists($specFile)) fail("Spec file not found.");

$spec = json_decode(file_get_contents($specFile), true);
if (!$spec) fail("Invalid JSON spec.");

if (!is_dir(GENERATED_DIR)) mkdir(GENERATED_DIR, 0777, true);

$unitFile = GENERATED_DIR . '/' . $spec['unit_id'] . '.unit.php';
$validatorFile = GENERATED_DIR . '/' . $spec['unit_id'] . '.validator.php';

$apiKey = env_or_fail("OPENAI_API_KEY");
$model  = env_or_fail("OPENAI_MODEL");
$url    = env_or_fail("OPENAI_URL");

/* ===============================
   LLM CALL
================================= */
function call_llm(string $system, string $user): string {
    global $apiKey, $model, $url;

    section("LLM SYSTEM PROMPT", "blue");
    echo $system . "\n";

    section("LLM USER PROMPT", "blue");
    echo $user . "\n";

    $payload = [
        "model" => $model,
        "messages" => [
            ["role" => "system", "content" => $system],
            ["role" => "user", "content" => $user]
        ],
        "temperature" => 0
    ];

    section("LLM REQUEST PAYLOAD (JSON)", "blue");
    echo json_encode($payload, JSON_PRETTY_PRINT) . "\n";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            "Content-Type: application/json",
            "Authorization: Bearer $apiKey"
        ],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload)
    ]);

    $resp = curl_exec($ch);
    if ($resp === false) fail("LLM call failed: " . curl_error($ch));
    curl_close($ch);

    section("RAW LLM RESPONSE", "magenta");
    echo $resp . "\n";

    $data = json_decode($resp, true);
    if (!isset($data['choices'][0]['message']['content'])) {
        fail("Invalid LLM response.");
    }

    $content = trim($data['choices'][0]['message']['content']);

    section("LLM CONTENT EXTRACTED", "magenta");
    echo $content . "\n";

    return $content;
}

/* ===============================
   HELPERS
================================= */
function sanitize(string $code): string {
    $code = trim($code);
    $code = preg_replace('/```[a-zA-Z]*\s*/', '', $code);
    $code = str_replace('```', '', $code);
    return trim($code);
}

function lint(string $file): bool {
    exec("php -l " . escapeshellarg($file), $out, $exit);
    return $exit === 0;
}

function run_php_script(string $file, array $payload): array {

    section("RUNNING: $file", "yellow");

    echo c("Payload (decoded):\n", "yellow");
    print_r($payload);

    $encoded = base64_encode(json_encode($payload));

    echo c("Payload (base64):\n", "yellow");
    echo $encoded . "\n\n";

    $cmd = "php " . escapeshellarg($file);

    $descriptorspec = [
        0 => ["pipe", "r"],
        1 => ["pipe", "w"],
        2 => ["pipe", "w"]
    ];

    $process = proc_open($cmd, $descriptorspec, $pipes);
    if (!is_resource($process)) {
        return ["error" => "Failed to execute."];
    }

    fwrite($pipes[0], $encoded);
    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    section("PROCESS RESULT", "yellow");
    echo c("Exit Code: $exitCode\n", "yellow");
    echo c("STDOUT RAW:\n", "yellow") . $stdout . "\n";
    echo c("STDERR:\n", "red") . $stderr . "\n";

    $decoded = null;
    $trim = trim($stdout);
    if (!empty($trim)) {
        $json = base64_decode($trim, true);
        if ($json !== false) {
            $decoded = json_decode($json, true);
        }
    }

    echo c("STDOUT DECODED:\n", "green");
    print_r($decoded);

    return [
        "exit_code" => $exitCode,
        "stdout_raw" => $stdout,
        "stdout_decoded" => $decoded,
        "stderr" => $stderr
    ];
}

/* ===============================
   MAIN LOOP
================================= */

$currentBuilderSource = file_get_contents(__FILE__);
$specPretty = json_encode($spec, JSON_PRETTY_PRINT);
$testInput = $spec['test_case']['input'];
$previousOutputs = [];

for ($iteration = 1; $iteration <= MAX_ITERATIONS; $iteration++) {

    section("ITERATION $iteration", "white");

    $userPrompt = <<<PROMPT
AIKISS PRIMER:
$AIKISS_PRIMER

FULL BUILDER CODE:
$currentBuilderSource

FULL SPEC:
$specPretty

PREVIOUS OUTPUTS:
PROMPT;

    $response = call_llm(
        "You are a production AIKISS unit + validator generator.",
        $userPrompt
    );

    if (!str_contains($response, "===UNIT===") ||
        !str_contains($response, "===VALIDATOR===")) {
        echo c("[ERROR] Missing markers\n", "red");
        continue;
    }

    $parts = explode("===UNIT===", $response);
    $afterUnit = $parts[1] ?? '';

    $parts2 = explode("===VALIDATOR===", $afterUnit);
    $unitPart = sanitize($parts2[0] ?? '');
    $validatorPart = sanitize($parts2[1] ?? '');

    section("UNIT SOURCE (EXTRACTED)", "green");
    echo $unitPart . "\n";

    section("VALIDATOR SOURCE (EXTRACTED)", "green");
    echo $validatorPart . "\n";

    file_put_contents($unitFile, $unitPart);
    file_put_contents($validatorFile, $validatorPart);
    chmod($unitFile, 0755);
    chmod($validatorFile, 0755);

    if (!lint($unitFile)) {
        echo c("[ERROR] Unit syntax error\n", "red");
        continue;
    }

    if (!lint($validatorFile)) {
        echo c("[ERROR] Validator syntax error\n", "red");
        continue;
    }

    $unitRun = run_php_script($unitFile, [
        "request_id" => "test",
        "input" => $testInput
    ]);

    $validatorRun = run_php_script($validatorFile, [
        "run" => $unitRun,
        "spec" => $spec
    ]);

    if (($validatorRun['stdout_decoded']['valid'] ?? false) === true) {
        section("SUCCESS", "green");
        exit(0);
    }
}

fail("Max iterations reached.");
