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

if (!isset($_SESSION['nurse_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please login first']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
if (json_last_error() !== JSON_ERROR_NONE) {
    echo json_encode(['success' => false, 'message' => 'Invalid JSON payload']);
    exit;
}

$prescription_id = intval($data['prescription_id'] ?? 0);
$given_status = filter_var($data['given_status'] ?? false, FILTER_VALIDATE_BOOLEAN);
$nurse_id = $_SESSION['nurse_id'];
$nurse_name = trim($data['nurse_name'] ?? '');
$shift = trim($data['shift'] ?? '');

if ($prescription_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Prescription ID required']);
    exit;
}

if (empty($nurse_name)) {
    // Get nurse name from session if not provided
    $nurse_name = $_SESSION['nurse_name'] ?? '';
}

$conn = getDBConnection();
if (!$conn) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

// Get prescription details to find patient_id and doctor_id
$getStmt = $conn->prepare("SELECT patient_id, doctor_id FROM nurse_prescriptions WHERE id = ?");
if (!$getStmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare query: ' . $conn->error]);
    $conn->close();
    exit;
}
$getStmt->bind_param("i", $prescription_id);
$getStmt->execute();
$prescResult = $getStmt->get_result();
$prescData = $prescResult->fetch_assoc();
$getStmt->close();

if (!$prescData) {
    echo json_encode(['success' => false, 'message' => 'Prescription not found']);
    $conn->close();
    exit;
}

$given_at = $given_status ? date('Y-m-d H:i:s') : null;

// Check if nurse_name and shift columns exist, add them if not
$checkCols = $conn->query("SHOW COLUMNS FROM nurse_prescriptions LIKE 'nurse_name'");
if ($checkCols && $checkCols->num_rows == 0) {
    $conn->query("ALTER TABLE nurse_prescriptions ADD COLUMN nurse_name VARCHAR(255) DEFAULT NULL AFTER nurse_id");
}
if ($checkCols) $checkCols->free();

$checkShift = $conn->query("SHOW COLUMNS FROM nurse_prescriptions LIKE 'shift'");
if ($checkShift && $checkShift->num_rows == 0) {
    $conn->query("ALTER TABLE nurse_prescriptions ADD COLUMN shift ENUM('day', 'night') DEFAULT NULL AFTER nurse_name");
}
if ($checkShift) $checkShift->free();

// Update nurse_prescriptions table
$stmt = $conn->prepare("UPDATE nurse_prescriptions SET given_status = ?, given_at = ?, nurse_id = ?, nurse_name = ?, shift = ? WHERE id = ?");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare update: ' . $conn->error]);
    $conn->close();
    exit;
}
$given_status_int = $given_status ? 1 : 0;
$stmt->bind_param("isiisi", $given_status_int, $given_at, $nurse_id, $nurse_name, $shift, $prescription_id);
$stmt->execute();
$stmt->close();

// Update doctor_pages table nurse_status
$nurseStatus = $given_status ? 'done' : 'pending';
$updateStmt = $conn->prepare("UPDATE doctor_pages SET nurse_status = ? WHERE patient_id = ? AND doctor_id = ?");
if ($updateStmt) {
    $updateStmt->bind_param("sii", $nurseStatus, $prescData['patient_id'], $prescData['doctor_id']);
    $updateStmt->execute();
    $updateStmt->close();
}

$conn->close();

echo json_encode(['success' => true, 'message' => 'Status updated successfully']);
?>

