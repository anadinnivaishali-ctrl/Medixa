<?php
session_start();
require_once '../config/database.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

// Check if doctor is logged in
if (!isset($_SESSION['doctor_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please login first']);
    exit;
}

$input = file_get_contents('php://input');
$data = json_decode($input, true);

if (json_last_error() !== JSON_ERROR_NONE) {
    echo json_encode(['success' => false, 'message' => 'Invalid JSON payload']);
    exit;
}

$patient_id = intval($data['patient_id'] ?? 0);
$admission_status = $data['admission_status'] ?? 'not_admitted';

// Validate admission status
if (!in_array($admission_status, ['admitted', 'not_admitted'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid admission status']);
    exit;
}

if ($patient_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Patient ID required']);
    exit;
}

$conn = getDBConnection();

if (!$conn) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

// Ensure admission_status column exists
$checkCol = $conn->query("SHOW COLUMNS FROM patients LIKE 'admission_status'");
if ($checkCol && $checkCol->num_rows == 0) {
    $conn->query("ALTER TABLE patients ADD COLUMN admission_status ENUM('admitted', 'not_admitted') DEFAULT 'not_admitted' AFTER specialization");
}
if ($checkCol) $checkCol->free();

// Update admission status
$stmt = $conn->prepare("UPDATE patients SET admission_status = ? WHERE id = ?");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare query: ' . $conn->error]);
    $conn->close();
    exit;
}

$stmt->bind_param("si", $admission_status, $patient_id);

if ($stmt->execute()) {
    $stmt->close();
    $conn->close();
    
    $statusText = $admission_status === 'admitted' ? 'admitted' : 'discharged';
    echo json_encode([
        'success' => true, 
        'message' => "Patient {$statusText} successfully",
        'admission_status' => $admission_status
    ]);
} else {
    $error = $conn->error;
    $stmt->close();
    $conn->close();
    echo json_encode(['success' => false, 'message' => 'Failed to update admission status: ' . $error]);
}
?>

