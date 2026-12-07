<?php

// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// OPEN / DOWNLOAD AN UPLOADED DOCUMENT
// ============================================================
//
// Used by the View, Download and Open File buttons on the Documents page.
// Only signed-in users can open files, and only files that this system
// saved in uploads/documents/ can be opened.
//
//   document_file.php?id=5            -> shows the file in the browser
//   document_file.php?id=5&download=1 -> downloads the file
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';


function bms_file_problem(int $httpCode, string $message): void
{
    http_response_code($httpCode);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $message;
    exit;
}


$idText = $_GET['id'] ?? '';

if (!is_string($idText) || !ctype_digit($idText) || (int) $idText < 1) {
    bms_file_problem(400, 'The document link is not valid.');
}

$download = ($_GET['download'] ?? '') === '1';
$document = null;

try {
    $documentId = (int) $idText;
    $stmt = $conn->prepare('SELECT document_id, original_file_name, file_path FROM documents WHERE document_id = ? LIMIT 1');
    $stmt->bind_param('i', $documentId);
    $stmt->execute();
    $document = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
} catch (Throwable $e) {
    error_log('Document file could not be looked up: ' . $e->getMessage());
    bms_file_problem(503, 'The document could not be loaded right now. Please try again.');
}

if (!$document) {
    bms_file_problem(404, 'This document could not be found.');
}

$diskPath = bms_document_disk_path((string) $document['file_path']);

if ($diskPath === null) {
    bms_file_problem(404, 'The file for this document is missing on the server.');
}

// The type is taken from the stored file name (which this system created), never from user input.
$mimeTypes = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];
$extension = strtolower(pathinfo($diskPath, PATHINFO_EXTENSION));
$mime = $mimeTypes[$extension] ?? 'application/octet-stream';

$shownName = bms_clean_file_name((string) $document['original_file_name']);
$asciiName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $shownName);
if ($asciiName === null || $asciiName === '' || $asciiName === '_') {
    $asciiName = 'document.' . $extension;
}

// Let other pages of this user load while a big file is being sent.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($diskPath));
header(
    'Content-Disposition: ' . ($download ? 'attachment' : 'inline')
    . '; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($shownName)
);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($diskPath);
exit;
