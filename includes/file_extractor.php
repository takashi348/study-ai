<?php
/**
 * Safe file upload validation and text extraction for PDF, images, .docx, and .pptx.
 * Uploads are stored temporarily outside the public webroot with random names
 * and always deleted immediately after extraction.
 */

declare(strict_types=1);

require_once __DIR__ . '/gemini.php';

const NOTE_UPLOAD_MAX_BYTES = 10 * 1024 * 1024; // 10 MB
const OOXML_MAX_ENTRY_BYTES = 20 * 1024 * 1024; // 20 MB per XML entry (zip-bomb guard)

/**
 * Validates an uploaded file, extracts its text, and deletes the temp copy.
 *
 * @return array{text: string, suggested_title: string, file_type: string}
 *
 * @throws RuntimeException with a user-friendly error message on failure.
 */
function extract_text_from_upload(array $file, ?string $subject = null): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        throw new RuntimeException(upload_error_message($errorCode));
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('No valid uploaded file was received.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0) {
        throw new RuntimeException('The uploaded file is empty.');
    }

    if ($size > NOTE_UPLOAD_MAX_BYTES) {
        throw new RuntimeException('File is too large. Please upload a file that is 10 MB or smaller.');
    }

    $originalName = (string) ($file['name'] ?? '');
    $extension    = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

    if ($extension === 'doc') {
        throw new RuntimeException('Legacy .doc files are not supported. Please re-save the document as .docx and upload it again.');
    }

    if ($extension === 'ppt') {
        throw new RuntimeException('Legacy .ppt files are not supported. Please re-save the presentation as .pptx and upload it again.');
    }

    $allowedMap = [
        'pdf'  => [
            'mimes'     => ['application/pdf'],
            'canonical' => 'application/pdf',
            'handler'   => 'gemini',
        ],
        'png'  => [
            'mimes'     => ['image/png'],
            'canonical' => 'image/png',
            'handler'   => 'gemini',
        ],
        'jpg'  => [
            'mimes'     => ['image/jpeg'],
            'canonical' => 'image/jpeg',
            'handler'   => 'gemini',
        ],
        'jpeg' => [
            'mimes'     => ['image/jpeg'],
            'canonical' => 'image/jpeg',
            'handler'   => 'gemini',
        ],
        'webp' => [
            'mimes'     => ['image/webp'],
            'canonical' => 'image/webp',
            'handler'   => 'gemini',
        ],
        'gif'  => [
            'mimes'     => ['image/gif'],
            'canonical' => 'image/gif',
            'handler'   => 'gemini',
        ],
        'docx' => [
            'mimes'     => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
                'application/octet-stream',
            ],
            'canonical' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'handler'   => 'docx',
        ],
        'pptx' => [
            'mimes'     => [
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'application/zip',
                'application/octet-stream',
            ],
            'canonical' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'handler'   => 'pptx',
        ],
    ];

    if (!isset($allowedMap[$extension])) {
        throw new RuntimeException('Unsupported file type. Please upload a PDF, image (PNG, JPG, WebP, GIF), .docx, or .pptx file.');
    }

    if (!function_exists('finfo_open')) {
        throw new RuntimeException('The PHP fileinfo extension is required to verify uploaded files.');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo !== false ? (string) finfo_file($finfo, $tmpName) : '';
    if ($finfo !== false) {
        finfo_close($finfo);
    }

    $rule = $allowedMap[$extension];
    if ($detectedMime === '' || !in_array($detectedMime, $rule['mimes'], true)) {
        error_log(sprintf('Upload MIME mismatch for .%s: detected %s', $extension, $detectedMime));
        throw new RuntimeException('The file content does not match its file extension. Please upload a valid file.');
    }

    // Store temporarily outside the public webroot using a random filename.
    $tempDir  = sys_get_temp_dir();
    $safeName = 'studymate_' . bin2hex(random_bytes(16)) . '.' . $extension;
    $tempPath = rtrim($tempDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $safeName;

    if (!move_uploaded_file($tmpName, $tempPath)) {
        throw new RuntimeException('Could not save the uploaded file for processing.');
    }

    try {
        $rawText = match ($rule['handler']) {
            'gemini' => extract_text_with_gemini($tempPath, $rule['canonical'], $originalName, $subject),
            'docx'   => extract_text_from_docx($tempPath),
            'pptx'   => extract_text_from_pptx($tempPath),
        };
    } finally {
        if (is_file($tempPath)) {
            @unlink($tempPath);
        }
    }

    $rawText = normalize_extracted_text($rawText);
    if ($rawText === '') {
        throw new RuntimeException('No readable text could be found in this file.');
    }

    // For .docx and .pptx, have Gemini read the extracted text and turn it into clean study notes.
    if ($rule['handler'] === 'docx' || $rule['handler'] === 'pptx') {
        $text = normalize_extracted_text(
            summarize_note_text_with_gemini($rawText, $originalName, $subject)
        );
    } else {
        $text = $rawText;
    }

    if ($text === '') {
        throw new RuntimeException('No readable text could be found in this file.');
    }

    return [
        'text'            => $text,
        'suggested_title' => build_suggested_title($originalName),
        'file_type'       => strtoupper($extension),
    ];
}

/**
 * Extracts text from a .docx file's word/document.xml, preserving paragraph breaks.
 *
 * @throws RuntimeException on missing zip extension, invalid .docx, or read failure.
 */
function extract_text_from_docx(string $path): string
{
    ensure_zip_extension();

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Could not open the .docx file. Make sure it is a valid Word document.');
    }

    try {
        $stat = $zip->statName('word/document.xml');
        if ($stat === false) {
            throw new RuntimeException('This does not appear to be a valid .docx file (missing word/document.xml).');
        }

        if (($stat['size'] ?? 0) > OOXML_MAX_ENTRY_BYTES) {
            throw new RuntimeException('The document XML is too large to process safely.');
        }

        $xml = $zip->getFromName('word/document.xml');
        if ($xml === false || trim($xml) === '') {
            throw new RuntimeException('Could not read text from the .docx file.');
        }
    } finally {
        $zip->close();
    }

    $dom = load_safe_xml($xml);
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

    $paragraphs = [];
    $nodes = $xpath->query('//w:body//w:p');
    if ($nodes !== false) {
        foreach ($nodes as $pNode) {
            $pText = extract_runs_from_node($xpath, $pNode, 'w:t', 'w:br', 'w:tab');
            $pText = trim($pText);
            if ($pText !== '') {
                $paragraphs[] = $pText;
            }
        }
    }

    return implode("\n\n", $paragraphs);
}

/**
 * Extracts text from each ppt/slides/slideN.xml in numeric slide order,
 * labeling each slide (Slide 1, Slide 2, ...).
 *
 * @throws RuntimeException on missing zip extension, invalid .pptx, or read failure.
 */
function extract_text_from_pptx(string $path): string
{
    ensure_zip_extension();

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Could not open the .pptx file. Make sure it is a valid PowerPoint presentation.');
    }

    $slideEntries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (is_string($name) && preg_match('/^ppt\/slides\/slide(\d+)\.xml$/i', $name, $matches) === 1) {
            $slideEntries[(int) $matches[1]] = $name;
        }
    }

    if (!$slideEntries) {
        $zip->close();
        throw new RuntimeException('This does not appear to be a valid .pptx file (no slides found).');
    }

    ksort($slideEntries, SORT_NUMERIC);

    $sections = [];
    try {
        foreach ($slideEntries as $slideNum => $entryName) {
            $stat = $zip->statName($entryName);
            if ($stat === false || ($stat['size'] ?? 0) > OOXML_MAX_ENTRY_BYTES) {
                continue;
            }

            $xml = $zip->getFromName($entryName);
            if ($xml === false || trim($xml) === '') {
                continue;
            }

            $dom = load_safe_xml($xml);
            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');

            $paragraphs = [];
            $pNodes = $xpath->query('//a:p');
            if ($pNodes !== false) {
                foreach ($pNodes as $pNode) {
                    $pText = extract_runs_from_node($xpath, $pNode, 'a:t', 'a:br', null);
                    $pText = trim($pText);
                    if ($pText !== '') {
                        $paragraphs[] = $pText;
                    }
                }
            }

            if ($paragraphs) {
                $sections[] = "Slide {$slideNum}\n" . implode("\n", $paragraphs);
            }
        }
    } finally {
        $zip->close();
    }

    return implode("\n\n", $sections);
}

/**
 * Ensures PHP's ZipArchive extension is enabled.
 */
function ensure_zip_extension(): void
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException(
            'The PHP zip extension is not enabled. In XAMPP, open php.ini, uncomment ";extension=zip" (remove the semicolon), and restart Apache.'
        );
    }
}

/**
 * Loads XML safely with external entity/network loading disabled.
 */
function load_safe_xml(string $xml): DOMDocument
{
    $dom = new DOMDocument();
    $prevErrors = libxml_use_internal_errors(true);
    try {
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
    } finally {
        libxml_use_internal_errors($prevErrors);
    }

    if (!$loaded) {
        throw new RuntimeException('Could not parse the XML content inside this file.');
    }

    return $dom;
}

/**
 * Collects text runs, line breaks, and optional tabs inside a paragraph node in document order.
 */
function extract_runs_from_node(
    DOMXPath $xpath,
    DOMNode $context,
    string $textTag,
    string $breakTag,
    ?string $tabTag
): string {
    $expr = ".//{$textTag} | .//{$breakTag}" . ($tabTag !== null ? " | .//{$tabTag}" : '');
    $items = $xpath->query($expr, $context);
    if ($items === false) {
        return '';
    }

    $localBreak = substr($breakTag, strpos($breakTag, ':') + 1);
    $localTab   = $tabTag !== null ? substr($tabTag, strpos($tabTag, ':') + 1) : '';
    $buffer     = '';

    foreach ($items as $item) {
        if ($item->localName === $localBreak) {
            $buffer .= "\n";
        } elseif ($localTab !== '' && $item->localName === $localTab) {
            $buffer .= "\t";
        } else {
            $buffer .= $item->textContent;
        }
    }

    return $buffer;
}

/**
 * Normalizes line endings and collapses excessive blank lines.
 */
function normalize_extracted_text(string $text): string
{
    $normalized = str_replace(["\r\n", "\r"], "\n", $text);
    $normalized = preg_replace("/\n{3,}/", "\n\n", $normalized) ?? $normalized;
    return trim($normalized);
}

/**
 * Builds a clean suggested note title from an uploaded filename.
 */
function build_suggested_title(string $originalName): string
{
    $base = pathinfo($originalName, PATHINFO_FILENAME);
    $base = str_replace(['_', '-'], ' ', $base);
    $base = trim(preg_replace('/\s+/', ' ', $base) ?? $base);

    if ($base === '') {
        return 'Uploaded Note';
    }

    return mb_strlen($base) > 200 ? mb_substr($base, 0, 200) : $base;
}

/**
 * Translates PHP upload error codes into friendly messages.
 */
function upload_error_message(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File is too large. Please upload a file that is 10 MB or smaller.',
        UPLOAD_ERR_PARTIAL                        => 'The file upload was interrupted. Please try again.',
        UPLOAD_ERR_NO_FILE                        => 'Please choose a file to upload.',
        default                                   => 'File upload failed. Please try again.',
    };
}
