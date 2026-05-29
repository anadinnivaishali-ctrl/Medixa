<?php
session_start();
error_reporting(0);
ini_set('display_errors', 0);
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

function respondAndExit(array $payload): void
{
    echo json_encode($payload);
    exit;
}

function validateJson(): array
{
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        respondAndExit(['success' => false, 'message' => 'Invalid JSON payload']);
    }

    return $data;
}

try {
    $data = validateJson();

    $hospital_name = trim($data['hospital_name'] ?? '');
    $receptionist_name = trim($data['receptionist_name'] ?? '');
    $email = trim($data['email'] ?? '');
    $password = $data['password'] ?? '';
    $confirm_password = $data['confirm_password'] ?? '';

    if ($hospital_name === '' || $receptionist_name === '' || $email === '' || $password === '' || $confirm_password === '') {
        respondAndExit(['success' => false, 'message' => 'All fields are required']);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respondAndExit(['success' => false, 'message' => 'Invalid email format']);
    }

    if ($password !== $confirm_password) {
        respondAndExit(['success' => false, 'message' => 'Passwords do not match']);
    }

    $conn = getDBConnection();
    if (!$conn) {
        respondAndExit(['success' => false, 'message' => 'Database connection failed']);
    }

    $stmt = $conn->prepare("SELECT id FROM receptionists WHERE email = ?");
    if (!$stmt) {
        respondAndExit(['success' => false, 'message' => 'Failed to prepare lookup query: ' . $conn->error]);
    }
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $stmt->close();
        $conn->close();
        respondAndExit(['success' => false, 'message' => 'Email already registered']);
    }
    if ($stmt) {
        $stmt->close();
    }

    $hashed_password = password_hash($password, PASSWORD_DEFAULT);

    $insertStmt = $conn->prepare("INSERT INTO receptionists (hospital_name, receptionist_name, email, password) VALUES (?, ?, ?, ?)");
    if (!$insertStmt) {
        $conn->close();
        respondAndExit(['success' => false, 'message' => 'Failed to prepare insert query: ' . $conn->error]);
    }
    $insertStmt->bind_param("ssss", $hospital_name, $receptionist_name, $email, $hashed_password);

    if ($insertStmt->execute()) {
        respondAndExit(['success' => true, 'message' => 'Registration successful']);
    }

    $errorMessage = $conn->error ?: 'Registration failed';
    $insertStmt->close();
    $conn->close();
    respondAndExit(['success' => false, 'message' => $errorMessage]);
} catch (Exception $e) {
    respondAndExit(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
}
?>