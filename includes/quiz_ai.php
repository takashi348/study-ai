<?php
/**
 * Custom batched quiz generation and AI essay grading via Gemini.
 * Supports 5 question types: multiple_choice, true_false, identification,
 * enumeration, and essay — each with its own strict JSON schema and validator.
 */

declare(strict_types=1);

require_once __DIR__ . '/gemini.php';

const QUIZ_MAX_QUESTIONS = 50;
const QUIZ_BATCH_SIZE    = 10;
const ESSAY_MAX_POINTS   = 5.0;

/**
 * Returns the supported question types with human-readable labels.
 *
 * @return array<string, string>
 */
function quiz_question_types(): array
{
    return [
        'multiple_choice' => 'Multiple Choice',
        'true_false'      => 'True / False',
        'identification'  => 'Identification',
        'enumeration'     => 'Enumeration',
        'essay'           => 'Essay',
    ];
}

/**
 * Returns a human-readable label for a question type.
 */
function quiz_type_label(string $type): string
{
    return quiz_question_types()[$type] ?? ucfirst(str_replace('_', ' ', $type));
}

/**
 * Generates a custom quiz in batches (up to 10 questions per request per type).
 *
 * @param array<string, int> $counts Map of question_type => requested count
 * @return array<int, array<string, mixed>> Normalized list of validated questions
 *
 * @throws RuntimeException on configuration, quota, network, or repeated validation failures.
 */
function generate_custom_quiz_from_note(
    string $title,
    ?string $subject,
    string $content,
    string $difficulty,
    array $counts
): array {
    if (!defined('GEMINI_API_KEY') || trim((string) GEMINI_API_KEY) === '') {
        throw new RuntimeException('Gemini API key is not configured. Please set GEMINI_API_KEY in config/config.php.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to call the Gemini API.');
    }

    $difficulty = in_array($difficulty, ['easy', 'medium', 'hard'], true) ? $difficulty : 'medium';
    $allQuestions = [];

    foreach (array_keys(quiz_question_types()) as $type) {
        $requested = max(0, (int) ($counts[$type] ?? 0));
        if ($requested === 0) {
            continue;
        }

        $remaining    = $requested;
        $alreadyAsked = [];

        while ($remaining > 0) {
            $batchCount = min(QUIZ_BATCH_SIZE, $remaining);
            $batch = generate_quiz_batch(
                $type,
                $batchCount,
                $difficulty,
                $title,
                $subject,
                $content,
                $alreadyAsked
            );

            foreach ($batch as $q) {
                $allQuestions[] = $q;
                $alreadyAsked[] = mb_substr((string) $q['question'], 0, 120);
            }

            $remaining -= $batchCount;
        }
    }

    return $allQuestions;
}

/**
 * Generates a single batch of questions for one type, retrying once if malformed.
 *
 * @param array<int, string> $alreadyAsked
 * @return array<int, array<string, mixed>>
 */
function generate_quiz_batch(
    string $type,
    int $count,
    string $difficulty,
    string $title,
    ?string $subject,
    string $content,
    array $alreadyAsked = []
): array {
    $schema     = quiz_batch_schema($type, $count);
    $basePrompt = build_typed_quiz_prompt($type, $count, $difficulty, $title, $subject, $content, $alreadyAsked);
    $lastError  = 'Malformed JSON response.';

    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $prompt = $attempt === 1
            ? $basePrompt
            : $basePrompt . "\n\nYour previous response was invalid ({$lastError}). "
              . "Return ONLY valid strict JSON matching the exact schema with exactly {$count} {$type} questions.";

        $rawText = call_gemini_json($prompt, $schema);

        try {
            $decoded = decode_strict_json($rawText);
            return validate_typed_quiz_batch($type, $decoded, $count);
        } catch (InvalidArgumentException $e) {
            $lastError = $e->getMessage();
            error_log(sprintf('Gemini %s batch validation failed (attempt %d/2): %s', $type, $attempt, $lastError));
        }
    }

    throw new RuntimeException(
        sprintf(
            'The AI returned an invalid %s format twice. Please try generating again.',
            strtolower(quiz_type_label($type))
        )
    );
}

/**
 * Returns the strict Gemini JSON responseSchema for a given question type.
 *
 * @return array<string, mixed>
 */
function quiz_batch_schema(string $type, int $count): array
{
    $itemSchema = match ($type) {
        'multiple_choice' => [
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
        'true_false' => [
            'type'       => 'OBJECT',
            'required'   => ['question', 'correct_answer', 'explanation'],
            'properties' => [
                'question'       => ['type' => 'STRING'],
                'correct_answer' => [
                    'type' => 'STRING',
                    'enum' => ['True', 'False'],
                ],
                'explanation' => ['type' => 'STRING'],
            ],
        ],
        'identification' => [
            'type'       => 'OBJECT',
            'required'   => ['question', 'correct_answer', 'accepted_alternatives', 'explanation'],
            'properties' => [
                'question'              => ['type' => 'STRING'],
                'correct_answer'        => ['type' => 'STRING'],
                'accepted_alternatives' => [
                    'type'  => 'ARRAY',
                    'items' => ['type' => 'STRING'],
                ],
                'explanation' => ['type' => 'STRING'],
            ],
        ],
        'enumeration' => [
            'type'       => 'OBJECT',
            'required'   => ['question', 'items', 'explanation'],
            'properties' => [
                'question' => ['type' => 'STRING'],
                'items'    => [
                    'type'     => 'ARRAY',
                    'minItems' => 2,
                    'maxItems' => 8,
                    'items'    => ['type' => 'STRING'],
                ],
                'explanation' => ['type' => 'STRING'],
            ],
        ],
        'essay' => [
            'type'       => 'OBJECT',
            'required'   => ['question', 'model_answer', 'grading_rubric', 'explanation'],
            'properties' => [
                'question'       => ['type' => 'STRING'],
                'model_answer'   => ['type' => 'STRING'],
                'grading_rubric' => ['type' => 'STRING'],
                'explanation'    => ['type' => 'STRING'],
            ],
        ],
        default => throw new InvalidArgumentException("Unsupported question type: {$type}"),
    };

    return [
        'type'       => 'OBJECT',
        'required'   => ['questions'],
        'properties' => [
            'questions' => [
                'type'     => 'ARRAY',
                'minItems' => $count,
                'maxItems' => $count,
                'items'    => $itemSchema,
            ],
        ],
    ];
}

/**
 * Builds the prompt for a single batch of a specific question type.
 *
 * @param array<int, string> $alreadyAsked
 */
function build_typed_quiz_prompt(
    string $type,
    int $count,
    string $difficulty,
    string $title,
    ?string $subject,
    string $content,
    array $alreadyAsked = []
): string {
    $cappedContent = cap_note_text_for_gemini($content);
    $subjectLine   = ($subject !== null && trim($subject) !== '') ? "Subject: {$subject}\n" : '';

    $difficultyGuide = match ($difficulty) {
        'easy'   => 'easy (basic recall, definitions, straightforward facts)',
        'hard'   => 'hard (analysis, application, deeper comprehension, subtle distinctions)',
        default  => 'medium (understanding, connections between ideas, practical concepts)',
    };

    $typeInstructions = match ($type) {
        'multiple_choice' => <<<INST
Type: Multiple Choice
Each object in "questions" must contain:
- "question": string (clear, self-contained question)
- "options": object with keys "A", "B", "C", "D" (concise strings, max 255 chars each)
- "correct_option": strictly "A", "B", "C", or "D"
- "explanation": string (1-2 sentences explaining why the answer is correct)
INST,
        'true_false' => <<<INST
Type: True / False
Each object in "questions" must contain:
- "question": string (a clear factual statement that is unambiguously true or false)
- "correct_answer": strictly "True" or "False"
- "explanation": string (1-2 sentences explaining why the statement is true or false)
INST,
        'identification' => <<<INST
Type: Identification (short-answer recall)
Each object in "questions" must contain:
- "question": string (prompt asking to identify a specific term, concept, person, or fact)
- "correct_answer": string (the single best canonical short answer, 1-5 words)
- "accepted_alternatives": array of 0-4 alternate valid spellings/phrasings/synonyms
- "explanation": string (1-2 sentences explaining the answer)
INST,
        'enumeration' => <<<INST
Type: Enumeration (list items)
Each object in "questions" must contain:
- "question": string (clearly ask to list a specific set of items, e.g. "List 3...")
- "items": array of 2 to 6 concise, distinct string items that answer the question
- "explanation": string (1-2 sentences summarizing the list)
INST,
        'essay' => <<<INST
Type: Essay (open-ended explanation)
Each object in "questions" must contain:
- "question": string (thoughtful open-ended question grounded in the note)
- "model_answer": string (well-written ideal answer, 1-2 short paragraphs)
- "grading_rubric": string (clear criteria describing what earns full, partial, or low credit out of 5 points)
- "explanation": string (1-2 sentences noting the key points a strong answer includes)
INST,
        default => throw new InvalidArgumentException("Unsupported question type: {$type}"),
    };

    $avoidBlock = '';
    if ($alreadyAsked) {
        $list = implode("\n", array_map(fn($q) => '- ' . $q, array_slice($alreadyAsked, -20)));
        $avoidBlock = "\nDo NOT repeat or closely paraphrase these already-generated questions:\n{$list}\n";
    }

    return <<<PROMPT
You are a study assistant. Create EXACTLY {$count} questions based ONLY on the study note below.
Difficulty level: {$difficultyGuide}.
Return strict JSON only (no markdown fences, no commentary) with a root "questions" array of exactly {$count} items.

{$typeInstructions}
{$avoidBlock}
Note Title: {$title}
{$subjectLine}Note Content:
{$cappedContent}
PROMPT;
}

/**
 * Validates and normalizes a batch of questions for a specific type.
 *
 * @return array<int, array<string, mixed>>
 * @throws InvalidArgumentException on any malformed or missing field.
 */
function validate_typed_quiz_batch(string $type, mixed $data, int $expectedCount): array
{
    if (!is_array($data) || !isset($data['questions']) || !is_array($data['questions'])) {
        throw new InvalidArgumentException('Missing "questions" array.');
    }

    $items = $data['questions'];
    if (count($items) !== $expectedCount) {
        throw new InvalidArgumentException("Expected {$expectedCount} questions, got " . count($items) . '.');
    }

    $validOptions = ['A', 'B', 'C', 'D'];
    $normalized   = [];

    foreach ($items as $idx => $item) {
        $num = $idx + 1;
        if (!is_array($item)) {
            throw new InvalidArgumentException("Question {$num} must be an object.");
        }

        if (!isset($item['question']) || !is_string($item['question']) || trim($item['question']) === '') {
            throw new InvalidArgumentException("Question {$num} is missing question text.");
        }
        $questionText = trim($item['question']);

        if (!isset($item['explanation']) || !is_string($item['explanation']) || trim($item['explanation']) === '') {
            throw new InvalidArgumentException("Question {$num} is missing an explanation.");
        }
        $explanation = trim($item['explanation']);

        $base = [
            'question_type'         => $type,
            'question'              => $questionText,
            'options'               => ['A' => null, 'B' => null, 'C' => null, 'D' => null],
            'correct_option'        => null,
            'correct_answer'        => null,
            'accepted_answers'      => null,
            'model_answer'          => null,
            'grading_rubric'        => null,
            'max_points'            => 1.0,
            'explanation'           => $explanation,
        ];

        if ($type === 'multiple_choice') {
            if (!isset($item['options']) || !is_array($item['options'])) {
                throw new InvalidArgumentException("Question {$num} is missing options.");
            }
            foreach ($validOptions as $key) {
                if (!isset($item['options'][$key]) || !is_string($item['options'][$key])) {
                    throw new InvalidArgumentException("Question {$num} is missing option {$key}.");
                }
                $optText = trim($item['options'][$key]);
                if ($optText === '' || mb_strlen($optText) > 255) {
                    throw new InvalidArgumentException("Question {$num} option {$key} is invalid.");
                }
                $base['options'][$key] = $optText;
            }
            if (!isset($item['correct_option']) || !is_string($item['correct_option'])) {
                throw new InvalidArgumentException("Question {$num} is missing correct_option.");
            }
            $correctOpt = strtoupper(trim($item['correct_option']));
            if (!in_array($correctOpt, $validOptions, true)) {
                throw new InvalidArgumentException("Question {$num} has invalid correct_option.");
            }
            $base['correct_option'] = $correctOpt;
            $base['correct_answer'] = $correctOpt;
        } elseif ($type === 'true_false') {
            if (!isset($item['correct_answer']) || !is_string($item['correct_answer'])) {
                throw new InvalidArgumentException("Question {$num} is missing correct_answer.");
            }
            $tf = ucfirst(strtolower(trim($item['correct_answer'])));
            if (!in_array($tf, ['True', 'False'], true)) {
                throw new InvalidArgumentException("Question {$num} correct_answer must be True or False.");
            }
            $base['correct_answer'] = $tf;
        } elseif ($type === 'identification') {
            if (!isset($item['correct_answer']) || !is_string($item['correct_answer']) || trim($item['correct_answer']) === '') {
                throw new InvalidArgumentException("Question {$num} is missing correct_answer.");
            }
            $alts = [];
            if (isset($item['accepted_alternatives']) && is_array($item['accepted_alternatives'])) {
                foreach ($item['accepted_alternatives'] as $alt) {
                    if (is_string($alt) && trim($alt) !== '') {
                        $alts[] = trim($alt);
                    }
                }
            }
            $base['correct_answer']   = trim($item['correct_answer']);
            $base['accepted_answers'] = array_values(array_unique($alts));
        } elseif ($type === 'enumeration') {
            if (!isset($item['items']) || !is_array($item['items'])) {
                throw new InvalidArgumentException("Question {$num} is missing items array.");
            }
            $cleanItems = [];
            foreach ($item['items'] as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $cleanItems[] = trim($entry);
                }
            }
            if (count($cleanItems) < 2) {
                throw new InvalidArgumentException("Question {$num} enumeration needs at least 2 items.");
            }
            $base['accepted_answers'] = $cleanItems;
            $base['max_points']       = (float) count($cleanItems);
        } elseif ($type === 'essay') {
            if (!isset($item['model_answer']) || !is_string($item['model_answer']) || trim($item['model_answer']) === '') {
                throw new InvalidArgumentException("Question {$num} is missing model_answer.");
            }
            if (!isset($item['grading_rubric']) || !is_string($item['grading_rubric']) || trim($item['grading_rubric']) === '') {
                throw new InvalidArgumentException("Question {$num} is missing grading_rubric.");
            }
            $base['model_answer']   = trim($item['model_answer']);
            $base['grading_rubric'] = trim($item['grading_rubric']);
            $base['max_points']     = ESSAY_MAX_POINTS;
        }

        $normalized[] = $base;
    }

    return $normalized;
}

/**
 * Grades a student's essay answer against the model answer and rubric via Gemini.
 *
 * @return array{score: float, feedback: string}
 */
function grade_essay_with_gemini(
    string $question,
    string $modelAnswer,
    string $rubric,
    string $userAnswer,
    float $maxPoints = ESSAY_MAX_POINTS
): array {
    $trimmedAnswer = trim($userAnswer);
    if ($trimmedAnswer === '') {
        return [
            'score'    => 0.0,
            'feedback' => 'No answer provided.',
        ];
    }

    $schema = [
        'type'       => 'OBJECT',
        'required'   => ['score', 'feedback'],
        'properties' => [
            'score'    => ['type' => 'NUMBER'],
            'feedback' => ['type' => 'STRING'],
        ],
    ];

    $basePrompt = <<<PROMPT
You are a fair, encouraging teacher grading a short essay answer.
Score the student's answer from 0 to {$maxPoints} (decimals like 3.5 allowed) based on the grading rubric and model answer.
Return strict JSON only with "score" (number) and "feedback" (short constructive feedback, 1-2 sentences, plain text).

Question: {$question}
Model Answer: {$modelAnswer}
Grading Rubric: {$rubric}
Student Answer: {$trimmedAnswer}
PROMPT;

    $lastError = 'Malformed JSON response.';

    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $prompt = $attempt === 1
            ? $basePrompt
            : $basePrompt . "\n\nPrevious response was invalid ({$lastError}). Return ONLY valid JSON with numeric \"score\" and string \"feedback\".";

        $rawText = call_gemini_json($prompt, $schema);

        try {
            $decoded = decode_strict_json($rawText);
            if (!is_array($decoded) || !isset($decoded['score']) || !is_numeric($decoded['score'])) {
                throw new InvalidArgumentException('Missing numeric score.');
            }
            if (!isset($decoded['feedback']) || !is_string($decoded['feedback']) || trim($decoded['feedback']) === '') {
                throw new InvalidArgumentException('Missing feedback string.');
            }

            $score = max(0.0, min($maxPoints, round((float) $decoded['score'], 2)));
            return [
                'score'    => $score,
                'feedback' => trim($decoded['feedback']),
            ];
        } catch (InvalidArgumentException $e) {
            $lastError = $e->getMessage();
            error_log(sprintf('Gemini essay grading validation failed (attempt %d/2): %s', $attempt, $lastError));
        }
    }

    throw new RuntimeException('Could not grade the essay answer right now. Please try submitting again.');
}

/**
 * Normalizes a short text answer for case-insensitive comparison.
 */
function normalize_answer_text(string $value): string
{
    $lower = mb_strtolower(trim($value));
    $clean = preg_replace('/\s+/', ' ', $lower) ?? $lower;
    return trim($clean, " \t\n\r\0\x0B.,;:!?");
}
