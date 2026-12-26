<?php
/**
 * Gemini API helper for generating and validating multiple-choice quizzes.
 */

declare(strict_types=1);

$configPath = __DIR__ . '/../config/config.php';
if (is_file($configPath)) {
    require_once $configPath;
}

if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', 'gemini-3.5-flash-lite');
}

if (!defined('GEMINI_MAX_NOTE_CHARS')) {
    define('GEMINI_MAX_NOTE_CHARS', 12000);
}

/**
 * Logs every Gemini HTTP call (status code, cURL error, and response body)
 * to a private log file (logs/gemini_debug.log). Never logs the API key.
 */
function log_gemini_response(string $label, int $httpCode, string $curlError, string $responseBody): void
{
    $logDir = __DIR__ . '/../logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0750, true);
    }

    $logFile = $logDir . '/gemini_debug.log';
    $entry = sprintf(
        "[%s] %s | HTTP %d%s\n%s\n---\n",
        date('Y-m-d H:i:s'),
        $label,
        $httpCode,
        $curlError !== '' ? ' | cURL error: ' . $curlError : '',
        $responseBody !== '' ? $responseBody : '(empty body)'
    );

    @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
}

/**
 * Builds a strictly alternating user/model conversation array for Gemini.
 * - Drops empty messages and error messages.
 * - Ensures the first turn is always 'user'.
 * - Merges/skips consecutive same-role turns so roles strictly alternate.
 * - Limits context to the last $maxHistoryTurns messages before the new question.
 *
 * @param array<int, array{role: string, message: string}> $history
 * @return array<int, array{role: string, parts: array<int, array{text: string}>}>
 */
function build_gemini_chat_contents(array $history, string $question, int $maxHistoryTurns = 6): array
{
    $cleaned = [];

    foreach ($history as $msg) {
        $rawRole = (string) ($msg['role'] ?? '');
        $text    = trim((string) ($msg['message'] ?? ''));

        if ($text === '') {
            continue;
        }

        // Skip stored error placeholders if any ever slipped in.
        if (str_starts_with($text, 'Error:') || str_starts_with($text, '[Error]')) {
            continue;
        }

        $role = ($rawRole === 'assistant' || $rawRole === 'model') ? 'model' : 'user';
        $cleaned[] = ['role' => $role, 'text' => $text];
    }

    // Keep only the last few messages for context.
    if (count($cleaned) > $maxHistoryTurns) {
        $cleaned = array_slice($cleaned, -$maxHistoryTurns);
    }

    // Gemini requires the conversation to start with a 'user' message.
    while ($cleaned && $cleaned[0]['role'] !== 'user') {
        array_shift($cleaned);
    }

    // Ensure roles strictly alternate user -> model -> user -> model.
    $contents = [];
    foreach ($cleaned as $item) {
        $lastIdx = count($contents) - 1;
        if ($lastIdx >= 0 && $contents[$lastIdx]['role'] === $item['role']) {
            // Merge consecutive same-role messages rather than sending invalid turn order.
            $contents[$lastIdx]['parts'][0]['text'] .= "\n\n" . $item['text'];
        } else {
            $contents[] = [
                'role'  => $item['role'],
                'parts' => [['text' => $item['text']]],
            ];
        }
    }

    // Ensure the new user question doesn't create two trailing 'user' turns.
    $lastIdx = count($contents) - 1;
    if ($lastIdx >= 0 && $contents[$lastIdx]['role'] === 'user') {
        array_pop($contents);
    }

    $contents[] = [
        'role'  => 'user',
        'parts' => [['text' => trim($question)]],
    ];

    return $contents;
}

/**
 * Caps note text length sent to Gemini to keep prompts within safe limits.
 */
function cap_note_text_for_gemini(string $content): string
{
    $trimmed = trim($content);
    $limit   = (int) GEMINI_MAX_NOTE_CHARS;

    if (mb_strlen($trimmed) <= $limit) {
        return $trimmed;
    }

    return mb_substr($trimmed, 0, $limit) . "\n\n[Note truncated for length.]";
}

/**
 * Scans a PDF or image file with Gemini and turns it into clean,
 * structured study note content.
 *
 * @throws RuntimeException when the API key is missing, file read fails, or API fails.
 */
function extract_text_with_gemini(
    string $filePath,
    string $mimeType,
    string $fileName = '',
    ?string $subject = null
): string {
    if (!defined('GEMINI_API_KEY') || trim((string) GEMINI_API_KEY) === '') {
        throw new RuntimeException('Gemini API key is not configured. Please set GEMINI_API_KEY in config/config.php.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to call the Gemini API.');
    }

    $bytes = @file_get_contents($filePath);
    if ($bytes === false || $bytes === '') {
        throw new RuntimeException('Could not read the uploaded file for scanning.');
    }

    $subjectContext = ($subject !== null && trim($subject) !== '')
        ? "Subject: {$subject}\n"
        : '';
    $fileContext = $fileName !== '' ? "File: {$fileName}\n" : '';

    $prompt = <<<PROMPT
You are a study assistant. Read and scan the attached document carefully, then write clean, well-structured study notes from it.

Formatting rules:
- Write clear plain text only (do NOT use markdown symbols like **, ##, or ``` code fences).
- Organize by clear section titles followed by concise bullet points starting with "- ".
- Capture the main concepts, key facts, formulas/dates, and important term definitions faithfully based ONLY on the file.
- Skip page numbers, watermarks, headers/footers, and repetitive filler.
- Leave a blank line between sections.
- If the file contains no readable study content, return an empty string.

{$subjectContext}{$fileContext}
PROMPT;

    $parts = [
        ['text' => $prompt],
        [
            'inlineData' => [
                'mimeType' => $mimeType,
                'data'     => base64_encode($bytes),
            ],
        ],
    ];

    return call_gemini_text($parts, 'Gemini media scan');
}

/**
 * Reads extracted text from a .docx or .pptx file and uses Gemini to turn it
 * into clean, well-structured study notes.
 *
 * @throws RuntimeException when the API key is missing or API fails.
 */
function summarize_note_text_with_gemini(
    string $rawText,
    string $fileName = '',
    ?string $subject = null
): string {
    if (!defined('GEMINI_API_KEY') || trim((string) GEMINI_API_KEY) === '') {
        throw new RuntimeException('Gemini API key is not configured. Please set GEMINI_API_KEY in config/config.php.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to call the Gemini API.');
    }

    $cappedText     = cap_note_text_for_gemini($rawText);
    $subjectContext = ($subject !== null && trim($subject) !== '')
        ? "Subject: {$subject}\n"
        : '';
    $fileContext = $fileName !== '' ? "File: {$fileName}\n" : '';

    $prompt = <<<PROMPT
You are a study assistant. Read and analyze the document content below, then rewrite it into clean, well-structured study notes.

Formatting rules:
- Write clear plain text only (do NOT use markdown symbols like **, ##, or ``` code fences).
- Organize by clear section titles followed by concise bullet points starting with "- ".
- Capture the main concepts, key facts, formulas/dates, and important term definitions faithfully based ONLY on the document.
- Combine slide/paragraph material logically and remove repetitive filler.
- Leave a blank line between sections.
- If the document contains no readable study content, return an empty string.

{$subjectContext}{$fileContext}Document Content:
{$cappedText}
PROMPT;

    return call_gemini_text([['text' => $prompt]], 'Gemini document scan');
}

/**
 * Generates a beginner-friendly explanation with a short example for a note.
 *
 * @throws RuntimeException when the API key is missing, cURL is unavailable, or API fails.
 */
function explain_note_simply_with_gemini(
    string $title,
    ?string $subject,
    string $content
): string {
    if (!defined('GEMINI_API_KEY') || trim((string) GEMINI_API_KEY) === '') {
        throw new RuntimeException('Gemini API key is not configured. Please set GEMINI_API_KEY in config/config.php.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to call the Gemini API.');
    }

    $cappedText     = cap_note_text_for_gemini($content);
    $subjectContext = ($subject !== null && trim($subject) !== '')
        ? "Subject: {$subject}\n"
        : '';

    $prompt = <<<PROMPT
You are a patient tutor. Explain the study note below in simple, beginner-friendly language that anyone can understand.

Requirements:
- Write clear plain text only (do NOT use markdown symbols like **, ##, or ``` code fences).
- Start with a short, easy-to-follow explanation using everyday words (1-2 short paragraphs).
- Include one brief, concrete real-world example labeled "Example:" on its own line.
- Keep it accurate to the note content and concise.

Note Title: {$title}
{$subjectContext}Note Content:
{$cappedText}
PROMPT;

    $text = call_gemini_text([['text' => $prompt]], 'Gemini explain simply');
    if (trim($text) === '') {
        throw new RuntimeException('Gemini returned an empty explanation. Please try again.');
    }

    return trim($text);
}

/**
 * Answers a user question grounded strictly in a note's content,
 * using the last few chat messages for conversational context.
 *
 * @param array<int, array{role: string, message: string}> $history Recent messages in chronological order
 * @throws RuntimeException when the API key is missing, cURL is unavailable, or API fails.
 */
function chat_with_note_gemini(
    string $title,
    ?string $subject,
    string $content,
    array $history,
    string $question
): string {
    if (!defined('GEMINI_API_KEY') || trim((string) GEMINI_API_KEY) === '') {
        throw new RuntimeException('Gemini API key is not configured. Please set GEMINI_API_KEY in config/config.php.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to call the Gemini API.');
    }

    $cappedText     = cap_note_text_for_gemini($content);
    $subjectContext = ($subject !== null && trim($subject) !== '')
        ? "Subject: {$subject}\n"
        : '';

    $systemText = <<<PROMPT
You are a helpful study assistant answering questions about a single study note.

Strict instructions:
- Answer ONLY using information directly stated in the Note Content below.
- Do NOT use outside knowledge, invent facts, or guess beyond the note.
- If the answer is not in the note, say clearly: "I couldn't find that in this note."
- Write clear, concise plain text only (do NOT use markdown symbols like **, ##, or ``` code fences).

Note Title: {$title}
{$subjectContext}Note Content:
{$cappedText}
PROMPT;

    $contents = build_gemini_chat_contents($history, $question, 6);

    $text = call_gemini_chat($contents, $systemText, 'Gemini note chat');
    if (trim($text) === '') {
        throw new RuntimeException('Gemini returned an empty reply. Please try again.');
    }

    return trim($text);
}

/**
 * Sends a multi-turn chat request with systemInstruction to Gemini.
 *
 * @param array<int, array{role: string, parts: array<int, array{text: string}>}> $contents
 * @throws RuntimeException on timeout, quota, network, or API error.
 */
function call_gemini_chat(array $contents, string $systemInstruction, string $logLabel): string
{
    $endpoint = sprintf(
        'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
        rawurlencode((string) GEMINI_MODEL)
    );

    $payload = [
        'systemInstruction' => [
            'parts' => [
                ['text' => $systemInstruction],
            ],
        ],
        'contents' => $contents,
        'generationConfig' => [
            'temperature' => 0.2,
        ],
    ];

    $encodedBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($encodedBody === false) {
        throw new RuntimeException('Failed to encode the chat request.');
    }

    $ch = curl_init($endpoint);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize HTTP client.');
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $encodedBody,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . (string) GEMINI_API_KEY,
        ],
    ]);

    $responseBody = curl_exec($ch);
    $curlErrno    = curl_errno($ch);
    $curlError    = curl_error($ch);
    $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    log_gemini_response($logLabel, $httpCode, $curlError, is_string($responseBody) ? $responseBody : '');

    if ($responseBody === false) {
        error_log("{$logLabel} cURL error ({$curlErrno}): {$curlError}");
        if ($curlErrno === CURLE_OPERATION_TIMEDOUT) {
            throw new RuntimeException('Gemini took too long to respond. Please try asking again.');
        }
        throw new RuntimeException('Could not connect to Gemini right now. Please try again.');
    }

    if ($httpCode === 429 || str_contains($responseBody, 'RESOURCE_EXHAUSTED')) {
        error_log(sprintf('Gemini quota/rate limit HTTP %d: %s', $httpCode, $responseBody));
        throw new RuntimeException('Gemini API quota or rate limit exceeded. Please wait a moment and try again.');
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        error_log(sprintf('%s HTTP %d error: %s', $logLabel, $httpCode, $responseBody));
        throw new RuntimeException('Gemini could not answer right now. Please try again later.');
    }

    $apiData = json_decode($responseBody, true);
    if (!is_array($apiData)) {
        error_log("{$logLabel} JSON decode failed.");
        throw new RuntimeException('Received an unexpected response from Gemini.');
    }

    $text = $apiData['candidates'][0]['content']['parts'][0]['text'] ?? null;
    if (!is_string($text)) {
        return '';
    }

    return trim($text);
}

/**
 * Sends a plain-text generation request to Gemini and returns the response text.
 *
 * @param array<int, array<string, mixed>> $parts
 * @throws RuntimeException on network or API error.
 */
function call_gemini_text(array $parts, string $logLabel): string
{
    $endpoint = sprintf(
        'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
        rawurlencode((string) GEMINI_MODEL)
    );

    $payload = [
        'contents' => [
            [
                'parts' => $parts,
            ],
        ],
        'generationConfig' => [
            'temperature' => 0.2,
        ],
    ];

    $encodedBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($encodedBody === false) {
        throw new RuntimeException('Failed to encode the uploaded file for Gemini.');
    }

    $ch = curl_init($endpoint);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize HTTP client.');
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $encodedBody,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . (string) GEMINI_API_KEY,
        ],
    ]);

    $responseBody = curl_exec($ch);
    $curlErrno    = curl_errno($ch);
    $curlError    = curl_error($ch);
    $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    log_gemini_response($logLabel, $httpCode, $curlError, is_string($responseBody) ? $responseBody : '');

    if ($responseBody === false) {
        error_log("{$logLabel} cURL error ({$curlErrno}): " . $curlError);
        if ($curlErrno === CURLE_OPERATION_TIMEDOUT) {
            throw new RuntimeException('Gemini took too long to respond. Please try again.');
        }
        throw new RuntimeException('Could not connect to Gemini to scan your file. Please try again later.');
    }

    if ($httpCode === 429 || str_contains($responseBody, 'RESOURCE_EXHAUSTED')) {
        error_log(sprintf('Gemini quota/rate limit HTTP %d: %s', $httpCode, $responseBody));
        throw new RuntimeException('Gemini API quota or rate limit exceeded. Please wait a moment and try again, or request fewer questions.');
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        error_log(sprintf('%s HTTP %d error: %s', $logLabel, $httpCode, $responseBody));
        throw new RuntimeException('Gemini could not scan this file right now. Please try again later.');
    }

    $apiData = json_decode($responseBody, true);
    if (!is_array($apiData)) {
        error_log("{$logLabel} JSON decode failed.");
        throw new RuntimeException('Received an unexpected response from Gemini.');
    }

    $text = $apiData['candidates'][0]['content']['parts'][0]['text'] ?? null;
    if (!is_string($text)) {
        return '';
    }

    return trim($text);
}

/**
 * Generates 5 validated multiple-choice questions from a note using Gemini.
 * Retries once automatically if the model returns malformed JSON or fails validation.
 *
 * @return array<int, array{
 *     question: string,
 *     options: array{A: string, B: string, C: string, D: string},
 *     correct_option: string,
 *     explanation: string
 * }>
 *
 * @throws RuntimeException When the API key is missing, the request fails,
 *                          or the output fails validation after retrying once.
 */
function generate_quiz_from_note(string $title, ?string $subject, string $content): array
{
    if (!defined('GEMINI_API_KEY') || trim((string) GEMINI_API_KEY) === '') {
        throw new RuntimeException('Gemini API key is not configured. Please set GEMINI_API_KEY in config/config.php.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to call the Gemini API.');
    }

    $basePrompt = build_quiz_prompt($title, $subject, $content);
    $lastError  = 'Malformed JSON response.';

    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $prompt = $attempt === 1
            ? $basePrompt
            : $basePrompt . "\n\nYour previous response was invalid ({$lastError}). "
              . 'Return ONLY valid strict JSON matching the exact schema with exactly 5 questions.';

        $rawText = call_gemini_json($prompt);

        try {
            $decoded = decode_strict_json($rawText);
            return validate_quiz_payload($decoded);
        } catch (InvalidArgumentException $e) {
            $lastError = $e->getMessage();
            error_log(sprintf('Gemini quiz validation failed (attempt %d/2): %s', $attempt, $lastError));
        }
    }

    throw new RuntimeException('The AI returned an invalid quiz format twice. Please try generating again.');
}

/**
 * Builds the prompt sent to Gemini for quiz generation.
 */
function build_quiz_prompt(string $title, ?string $subject, string $content): string
{
    $cappedContent = cap_note_text_for_gemini($content);
    $subjectLine   = ($subject !== null && trim($subject) !== '')
        ? "Subject: {$subject}\n"
        : '';

    return <<<PROMPT
You are a study assistant. Create exactly 5 multiple-choice questions based ONLY on the study note below.

Requirements:
- Return strict JSON only (no markdown fences, no commentary).
- Root object must have a "questions" array containing exactly 5 objects.
- Each question object must include:
  - "question": string (clear, self-contained question)
  - "options": object with exactly four keys "A", "B", "C", "D" (each a concise string, max 255 characters)
  - "correct_option": string, strictly one of "A", "B", "C", or "D"
  - "explanation": string (short explanation, 1-2 sentences, explaining why the correct answer is right)

Note Title: {$title}
{$subjectLine}Note Content:
{$cappedContent}
PROMPT;
}

/**
 * Sends a prompt to the Gemini REST API requesting structured JSON output.
 *
 * @throws RuntimeException on network or API error.
 */
function call_gemini_json(string $prompt, ?array $responseSchema = null): string
{
    $endpoint = sprintf(
        'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
        rawurlencode((string) GEMINI_MODEL)
    );

    if ($responseSchema === null) {
        $responseSchema = [
            'type'       => 'OBJECT',
            'required'   => ['questions'],
            'properties' => [
                'questions' => [
                    'type'     => 'ARRAY',
                    'minItems' => 5,
                    'maxItems' => 5,
                    'items'    => [
                        'type'       => 'OBJECT',
                        'required'   => ['question', 'options', 'correct_option', 'explanation'],
                        'properties' => [
                            'question' => ['type' => 'STRING'],
                            'options'  => [
                                'type'       => 'OBJECT',
                                'required'   => ['A', 'B', 'C', 'D'],
                                'properties' => [
                                    'A' => ['type' => 'STRING'],
                                    'B' => ['type' => 'STRING'],
                                    'C' => ['type' => 'STRING'],
                                    'D' => ['type' => 'STRING'],
                                ],
                            ],
                            'correct_option' => [
                                'type' => 'STRING',
                                'enum' => ['A', 'B', 'C', 'D'],
                            ],
                            'explanation' => ['type' => 'STRING'],
                        ],
                    ],
                ],
            ],
        ];
    }

    $payload = [
        'contents' => [
            [
                'parts' => [
                    ['text' => $prompt],
                ],
            ],
        ],
        'generationConfig' => [
            'temperature'      => 0.4,
            'responseMimeType' => 'application/json',
            'responseSchema'   => $responseSchema,
        ],
    ];

    $encodedBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($encodedBody === false) {
        throw new RuntimeException('Failed to encode the AI request.');
    }

    $ch = curl_init($endpoint);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize HTTP client.');
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $encodedBody,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 35,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . (string) GEMINI_API_KEY,
        ],
    ]);

    $responseBody = curl_exec($ch);
    $curlErrno    = curl_errno($ch);
    $curlError    = curl_error($ch);
    $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    log_gemini_response('Gemini JSON', $httpCode, $curlError, is_string($responseBody) ? $responseBody : '');

    if ($responseBody === false) {
        error_log("Gemini cURL error ({$curlErrno}): " . $curlError);
        if ($curlErrno === CURLE_OPERATION_TIMEDOUT) {
            throw new RuntimeException('Gemini took too long to respond. Please try again.');
        }
        throw new RuntimeException('Could not connect to Gemini. Please try again later.');
    }

    if ($httpCode === 429 || str_contains($responseBody, 'RESOURCE_EXHAUSTED')) {
        error_log(sprintf('Gemini quota/rate limit HTTP %d: %s', $httpCode, $responseBody));
        throw new RuntimeException('Gemini API quota or rate limit exceeded. Please wait a moment and try again, or request fewer questions.');
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        error_log(sprintf('Gemini HTTP %d error: %s', $httpCode, $responseBody));
        throw new RuntimeException('Gemini could not complete the request right now. Please try again later.');
    }

    $apiData = json_decode($responseBody, true);
    if (!is_array($apiData)) {
        error_log('Gemini API wrapper JSON decode failed.');
        throw new RuntimeException('Received an unexpected response from Gemini.');
    }

    $text = $apiData['candidates'][0]['content']['parts'][0]['text'] ?? null;
    if (!is_string($text) || trim($text) === '') {
        error_log('Gemini response missing candidate text.');
        return '';
    }

    return $text;
}

/**
 * Decodes JSON text, stripping accidental markdown code fences if present.
 *
 * @throws InvalidArgumentException when the text is not valid JSON.
 */
function decode_strict_json(string $text): mixed
{
    $cleaned = trim($text);
    if ($cleaned === '') {
        throw new InvalidArgumentException('Empty response text.');
    }

    // Strip optional ```json ... ``` fences just in case the model includes them.
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $cleaned, $matches) === 1) {
        $cleaned = trim($matches[1]);
    }

    try {
        return json_decode($cleaned, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new InvalidArgumentException('Invalid JSON syntax: ' . $e->getMessage());
    }
}

/**
 * Validates that the decoded quiz payload has exactly 5 well-formed questions.
 *
 * @return array<int, array{
 *     question: string,
 *     options: array{A: string, B: string, C: string, D: string},
 *     correct_option: string,
 *     explanation: string
 * }>
 *
 * @throws InvalidArgumentException when any validation rule fails.
 */
function validate_quiz_payload(mixed $data): array
{
    if (!is_array($data) || !isset($data['questions']) || !is_array($data['questions'])) {
        throw new InvalidArgumentException('Missing "questions" array.');
    }

    $questions = $data['questions'];
    if (count($questions) !== 5) {
        throw new InvalidArgumentException('Expected exactly 5 questions, got ' . count($questions) . '.');
    }

    $validOptions = ['A', 'B', 'C', 'D'];
    $normalized   = [];

    foreach ($questions as $index => $item) {
        $number = $index + 1;

        if (!is_array($item)) {
            throw new InvalidArgumentException("Question {$number} must be an object.");
        }

        if (!isset($item['question']) || !is_string($item['question'])) {
            throw new InvalidArgumentException("Question {$number} is missing question text.");
        }
        $questionText = trim($item['question']);
        if ($questionText === '') {
            throw new InvalidArgumentException("Question {$number} is missing question text.");
        }

        if (!isset($item['options']) || !is_array($item['options'])) {
            throw new InvalidArgumentException("Question {$number} is missing options.");
        }

        $cleanOptions = [];
        foreach ($validOptions as $key) {
            if (!array_key_exists($key, $item['options']) || !is_string($item['options'][$key])) {
                throw new InvalidArgumentException("Question {$number} is missing option {$key}.");
            }

            $optionText = trim($item['options'][$key]);
            if ($optionText === '') {
                throw new InvalidArgumentException("Question {$number} option {$key} is empty.");
            }

            if (mb_strlen($optionText) > 255) {
                throw new InvalidArgumentException("Question {$number} option {$key} exceeds 255 characters.");
            }

            $cleanOptions[$key] = $optionText;
        }

        if (!isset($item['correct_option']) || !is_string($item['correct_option'])) {
            throw new InvalidArgumentException("Question {$number} has an invalid correct_option.");
        }
        $correct = strtoupper(trim($item['correct_option']));
        if (!in_array($correct, $validOptions, true)) {
            throw new InvalidArgumentException("Question {$number} has an invalid correct_option.");
        }

        if (!isset($item['explanation']) || !is_string($item['explanation'])) {
            throw new InvalidArgumentException("Question {$number} is missing an explanation.");
        }
        $explanation = trim($item['explanation']);
        if ($explanation === '') {
            throw new InvalidArgumentException("Question {$number} is missing an explanation.");
        }

        $normalized[] = [
            'question'       => $questionText,
            'options'        => $cleanOptions,
            'correct_option' => $correct,
            'explanation'    => $explanation,
        ];
    }

    return $normalized;
}

/**
 * Generates term-and-definition flashcards from a note using Gemini.
 * Retries once automatically if the model returns malformed JSON or fails validation.
 *
 * @return array<int, array{term: string, definition: string}>
 *
 * @throws RuntimeException When the API key is missing, the request fails,
 *                          or the output fails validation after retrying once.
 */
function generate_flashcards_from_note(string $title, ?string $subject, string $content): array
{
    if (!defined('GEMINI_API_KEY') || trim((string) GEMINI_API_KEY) === '') {
        throw new RuntimeException('Gemini API key is not configured. Please set GEMINI_API_KEY in config/config.php.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to call the Gemini API.');
    }

    $schema = [
        'type'       => 'OBJECT',
        'required'   => ['flashcards'],
        'properties' => [
            'flashcards' => [
                'type'     => 'ARRAY',
                'minItems' => 5,
                'maxItems' => 12,
                'items'    => [
                    'type'       => 'OBJECT',
                    'required'   => ['term', 'definition'],
                    'properties' => [
                        'term'       => ['type' => 'STRING'],
                        'definition' => ['type' => 'STRING'],
                    ],
                ],
            ],
        ],
    ];

    $basePrompt = build_flashcards_prompt($title, $subject, $content);
    $lastError  = 'Malformed JSON response.';

    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $prompt = $attempt === 1
            ? $basePrompt
            : $basePrompt . "\n\nYour previous response was invalid ({$lastError}). "
              . 'Return ONLY valid strict JSON matching the exact schema with 5 to 12 flashcards.';

        $rawText = call_gemini_json($prompt, $schema);

        try {
            $decoded = decode_strict_json($rawText);
            return validate_flashcards_payload($decoded);
        } catch (InvalidArgumentException $e) {
            $lastError = $e->getMessage();
            error_log(sprintf('Gemini flashcards validation failed (attempt %d/2): %s', $attempt, $lastError));
        }
    }

    throw new RuntimeException('The AI returned an invalid flashcard format twice. Please try generating again.');
}

/**
 * Builds the prompt sent to Gemini for flashcard generation.
 */
function build_flashcards_prompt(string $title, ?string $subject, string $content): string
{
    $cappedContent = cap_note_text_for_gemini($content);
    $subjectLine   = ($subject !== null && trim($subject) !== '')
        ? "Subject: {$subject}\n"
        : '';

    return <<<PROMPT
You are a study assistant. Create 8 helpful flashcards (term and definition pairs) based ONLY on the study note below.

Requirements:
- Return strict JSON only (no markdown fences, no commentary).
- Root object must have a "flashcards" array containing 5 to 12 objects (aim for 8).
- Each flashcard object must include:
  - "term": string (key concept, word, or short prompt, max 255 characters)
  - "definition": string (clear, concise explanation or answer, 1-2 sentences)

Note Title: {$title}
{$subjectLine}Note Content:
{$cappedContent}
PROMPT;
}

/**
 * Validates that the decoded flashcard payload contains well-formed term/definition pairs.
 *
 * @return array<int, array{term: string, definition: string}>
 *
 * @throws InvalidArgumentException when any validation rule fails.
 */
function validate_flashcards_payload(mixed $data): array
{
    if (!is_array($data) || !isset($data['flashcards']) || !is_array($data['flashcards'])) {
        throw new InvalidArgumentException('Missing "flashcards" array.');
    }

    $cards = $data['flashcards'];
    if (count($cards) < 1 || count($cards) > 20) {
        throw new InvalidArgumentException('Expected between 1 and 20 flashcards, got ' . count($cards) . '.');
    }

    $normalized = [];

    foreach ($cards as $index => $item) {
        $number = $index + 1;

        if (!is_array($item)) {
            throw new InvalidArgumentException("Flashcard {$number} must be an object.");
        }

        if (!isset($item['term']) || !is_string($item['term'])) {
            throw new InvalidArgumentException("Flashcard {$number} is missing a term.");
        }
        $term = trim($item['term']);
        if ($term === '') {
            throw new InvalidArgumentException("Flashcard {$number} is missing a term.");
        }

        if (mb_strlen($term) > 255) {
            throw new InvalidArgumentException("Flashcard {$number} term exceeds 255 characters.");
        }

        if (!isset($item['definition']) || !is_string($item['definition'])) {
            throw new InvalidArgumentException("Flashcard {$number} is missing a definition.");
        }
        $definition = trim($item['definition']);
        if ($definition === '') {
            throw new InvalidArgumentException("Flashcard {$number} is missing a definition.");
        }

        $normalized[] = [
            'term'       => $term,
            'definition' => $definition,
        ];
    }

    return $normalized;
}
