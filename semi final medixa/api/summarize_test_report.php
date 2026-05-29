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
$singleTestId = isset($data['test_record_id']) ? intval($data['test_record_id']) : 0;
$multipleTestIds = isset($data['test_record_ids']) && is_array($data['test_record_ids'])
    ? array_filter(array_map('intval', $data['test_record_ids']))
    : [];

$testIds = [];
if ($singleTestId > 0) {
    $testIds[] = $singleTestId;
}
$testIds = array_unique(array_merge($testIds, $multipleTestIds));

if (empty($patient_id) || empty($testIds)) {
    echo json_encode(['success' => false, 'message' => 'Patient ID and at least one test record ID are required']);
    exit;
}

$conn = getDBConnection();
if (!$conn) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

$summarySegments = [];
$completedCount = 0;
$errors = [];

$query = "
    SELECT tr.id, tr.test_name, tr.status, tr.uploaded_at, tr.report_file_path, td.department_name
    FROM test_records tr
    JOIN test_departments td ON tr.test_department_id = td.id
    WHERE tr.patient_id = ? AND tr.id = ?
    LIMIT 1
";

$stmt = $conn->prepare($query);

foreach ($testIds as $testId) {
    $stmt->bind_param('ii', $patient_id, $testId);
    $stmt->execute();
    $result = $stmt->get_result();
    $record = $result->fetch_assoc();
    
    if (!$record) {
        $errors[] = "Test record #{$testId} not found for this patient.";
        continue;
    }
    
    if (strtolower($record['status']) !== 'completed') {
        $errors[] = "{$record['test_name']} is not completed yet.";
        continue;
    }
    
    $completedCount++;
    
    $uploadedAt = $record['uploaded_at']
        ? date('d M Y, h:i A', strtotime($record['uploaded_at']))
        : 'Not provided';
    
    // Try to extract report content if file exists
    $reportContent = '';
    if ($record['report_file_path']) {
        $filePath = __DIR__ . '/../' . $record['report_file_path'];
        if (file_exists($filePath)) {
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            if (in_array($ext, ['txt', 'pdf'])) {
                // For text files, read directly
                if ($ext === 'txt') {
                    $reportContent = file_get_contents($filePath);
                    $reportContent = trim($reportContent);
                } else {
                    // For PDF, we'd need a PDF parser library
                    // For now, indicate it's a PDF
                    $reportContent = "[PDF Report - Content extraction requires PDF parser library]";
                }
            } else {
                // For images, indicate OCR would be needed
                $reportContent = "[Image Report - Content extraction requires OCR capabilities]";
            }
        }
    }
    
    $summaryText = "Test: {$record['test_name']} ({$record['department_name']} dept.)\n";
    $summaryText .= "Status: Completed on {$uploadedAt}\n\n";
    
    if (!empty($reportContent)) {
        // Extract key findings from report content
        $summaryText .= "Report Summary:\n";
        $summaryText .= "---------------\n";
        
        // Try to extract meaningful content (look for common medical report patterns)
        $lines = explode("\n", $reportContent);
        $keyFindings = [];
        $inFindings = false;
        
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) continue;
            
            // Look for sections like "Findings", "Result", "Conclusion", "Diagnosis"
            if (preg_match('/\b(findings?|result|conclusion|diagnosis|impression|summary)\b/i', $line)) {
                $inFindings = true;
                $keyFindings[] = $line;
                continue;
            }
            
            if ($inFindings && strlen($line) > 10) {
                $keyFindings[] = $line;
                if (count($keyFindings) >= 5) break; // Limit to first 5 relevant lines
            }
        }
        
        if (!empty($keyFindings)) {
            $summaryText .= implode("\n", $keyFindings) . "\n";
        } else {
            // If no structured findings, take first 200 chars
            $summaryText .= substr($reportContent, 0, 200);
            if (strlen($reportContent) > 200) {
                $summaryText .= "...";
            }
            $summaryText .= "\n";
        }
    } else {
        $summaryText .= "Report file not available for content extraction.\n";
    }
    
    $summarySegments[] = $summaryText;
}

$stmt->close();
$conn->close();

if ($completedCount === 0) {
    $message = !empty($errors) ? implode(' ', $errors) : 'No completed tests available for summary.';
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

$response = [
    'success' => true,
    'tests_summarized' => $completedCount,
    'summary' => implode("\n\n", $summarySegments)
];

if (!empty($errors)) {
    $response['warnings'] = $errors;
}

echo json_encode($response);
?>

