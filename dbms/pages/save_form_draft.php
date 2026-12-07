<?php
// Saves or discards a draft belonging only to the currently authenticated user.
require_once __DIR__ . '/../includes/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'POST required']);
    exit;
}

$token = $_POST['csrf_token'] ?? '';
if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], $token)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Security check failed']);
    exit;
}

$formType = $_POST['form_type'] ?? '';
$recordKey = $_POST['record_key'] ?? '';
$action = $_POST['action'] ?? 'save';
if (!is_string($formType) || !in_array($formType, ['add_resident', 'edit_resident'], true) || !is_string($recordKey)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Invalid draft']);
    exit;
}
if ($formType === 'add_resident') {
    if ($recordKey !== 'new') { http_response_code(400); echo json_encode(['ok'=>false]); exit; }
} elseif (!ctype_digit($recordKey) || (int)$recordKey < 1) {
    http_response_code(400); echo json_encode(['ok'=>false]); exit;
}

$userId = (int) $_SESSION['user_id'];
try {
    if ($action === 'delete') {
        $stmt = $conn->prepare('DELETE FROM form_drafts WHERE user_id = ? AND form_type = ? AND record_key = ?');
        $stmt->bind_param('iss', $userId, $formType, $recordKey);
        $stmt->execute();
        $stmt->close();
        echo json_encode(['ok' => true, 'deleted' => true]);
        exit;
    }

    $raw = $_POST['draft_data'] ?? '';
    if (!is_string($raw) || strlen($raw) > 60000) {
        http_response_code(413);
        echo json_encode(['ok' => false, 'message' => 'Draft is too large']);
        exit;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Invalid draft data']);
        exit;
    }
    // Only simple text values are accepted. File uploads are intentionally not included.
    foreach ($data as $key => $value) {
        if (!is_string($key) || !is_scalar($value)) unset($data[$key]);
        else $data[$key] = (string) $value;
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $stmt = $conn->prepare(
        'INSERT INTO form_drafts (user_id, form_type, record_key, draft_data) VALUES (?, ?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE draft_data = VALUES(draft_data), updated_at = CURRENT_TIMESTAMP'
    );
    $stmt->bind_param('isss', $userId, $formType, $recordKey, $json);
    $stmt->execute();
    $stmt->close();
    echo json_encode(['ok' => true, 'saved_at' => date('c')]);
} catch (Throwable $e) {
    error_log('Form draft operation failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Draft could not be saved']);
}
