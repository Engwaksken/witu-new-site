<?php
/**
 * Upload endpoint for the blog post builder: images, video, audio and
 * downloadable files. Returns JSON with the root-relative URL of the saved file.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/helpers.php';
require_once __DIR__ . '/../includes/blog-media.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function blogMediaResponse(bool $success, string $message, array $data = [], int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        array_merge(['success' => $success, 'message' => $message], $data),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

function blogMediaHumanBytes(int $bytes): string
{
    if ($bytes >= 1024 * 1024) {
        return rtrim(rtrim(number_format($bytes / (1024 * 1024), 1), '0'), '.') . ' MB';
    }
    if ($bytes >= 1024) {
        return rtrim(rtrim(number_format($bytes / 1024, 1), '0'), '.') . ' KB';
    }
    return $bytes . ' bytes';
}

if (!isLoggedIn()) {
    blogMediaResponse(false, 'Your session has ended. Please log in again.', [], 401);
}

if (
    function_exists('hasPermission')
    && !hasPermission($conn, 'manage_news_blog')
    && !hasPermission($conn, 'manage_content')
) {
    blogMediaResponse(false, 'You do not have permission to upload blog media.', [], 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    blogMediaResponse(false, 'Invalid request method.', [], 405);
}

// A body larger than post_max_size arrives with $_POST and $_FILES empty.
$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
$postMax = blogMediaIniBytes((string) ini_get('post_max_size'));
if ($contentLength > 0 && $postMax > 0 && $contentLength > $postMax) {
    blogMediaResponse(
        false,
        'This file is larger than the server accepts (' . blogMediaHumanBytes($postMax) . '). '
            . 'Choose a smaller file, or for video paste a YouTube or Vimeo link instead.',
        ['error_code' => 'POST_TOO_LARGE'],
        413
    );
}

if (!validateCSRFToken((string) ($_POST['csrf_token'] ?? ''))) {
    blogMediaResponse(false, 'The editor session expired. Reload the page and try again.', [], 419);
}

$kinds = blogMediaKinds();
$kind = (string) ($_POST['kind'] ?? '');
if (!isset($kinds[$kind])) {
    blogMediaResponse(false, 'Unknown media type.', [], 422);
}

$file = $_FILES['file'] ?? null;
if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
    blogMediaResponse(false, 'No file was received. Please choose the file again.', [], 422);
}

if ((int) $file['error'] === UPLOAD_ERR_INI_SIZE || (int) $file['error'] === UPLOAD_ERR_FORM_SIZE) {
    blogMediaResponse(
        false,
        'This file is larger than the server accepts (' . blogMediaHumanBytes(blogMediaLimit($kind)) . ').',
        ['error_code' => 'FILE_TOO_LARGE'],
        413
    );
}

$extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
if (!in_array($extension, $kinds[$kind]['extensions'], true)) {
    blogMediaResponse(
        false,
        'That file type is not allowed here. Use ' . strtoupper(implode(', ', $kinds[$kind]['extensions'])) . '.',
        ['error_code' => 'INVALID_EXTENSION'],
        422
    );
}

// Check the real content type as well as the extension.
$prefixes = $kinds[$kind]['mime_prefixes'];
if ($prefixes && !empty($file['tmp_name']) && is_file($file['tmp_name']) && function_exists('finfo_open')) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? (string) finfo_file($finfo, $file['tmp_name']) : '';
    if ($finfo) {
        finfo_close($finfo);
    }

    $matches = false;
    foreach ($prefixes as $prefix) {
        if ($mime !== '' && str_starts_with($mime, $prefix)) {
            $matches = true;
            break;
        }
    }

    if ($mime !== '' && !$matches) {
        blogMediaResponse(false, 'The file does not look like a valid ' . $kind . ' file.', ['error_code' => 'INVALID_MIME'], 422);
    }
}

$result = uploadFile($file, 'blog/media', $kinds[$kind]['extensions'], blogMediaLimit($kind));
if (empty($result['success'])) {
    blogMediaResponse(false, (string) ($result['message'] ?? 'The file could not be saved.'), ['error_code' => 'SAVE_FAILED'], 422);
}

blogMediaResponse(true, 'Uploaded.', [
    'url' => '/uploads/blog/media/' . rawurlencode((string) $result['filename']),
    'filename' => (string) $result['filename'],
    'original_name' => basename((string) ($file['name'] ?? '')),
    'size' => (int) $result['size'],
]);
