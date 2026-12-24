<?php
/**
 * AJAX endpoint for extracting text from an uploaded PDF, image, .docx, or .pptx file.
 * Returns JSON so the note form can auto-fill Content (and Title if empty).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/file_extractor.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Please log in to upload files.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Invalid request method.']);
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.']);
    exit;
}

if (!isset($_FILES['note_file']) || !is_array($_FILES['note_file'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Please choose a file to upload.']);
    exit;
}

$subject = trim((string) ($_POST['subject'] ?? ''));

try {
    $result = extract_text_from_upload($_FILES['note_file'], $subject !== '' ? $subject : null);
    echo json_encode([
        'ok'              => true,
        'text'            => $result['text'],
        'suggested_title' => $result['suggested_title'],
        'file_type'       => $result['file_type'],
    ], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Unexpected file extraction error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Something went wrong while reading your file. Please try again.']);
}
