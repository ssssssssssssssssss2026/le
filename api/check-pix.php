<?php
header('Content-Type: application/json');

$VORKPAY_SECRET = 'vps_live_5186732483a93fab3d01177eb453b81ec8d6e24d0f7e5c5975c4ba587c5ade0a';
$VORKPAY_API = 'https://app.vorkpay.com/api/v1';

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || !isset($input['transaction_id'])) {
    echo json_encode(['error' => 'Invalid JSON or missing transaction_id']);
    exit;
}

$transactionId = $input['transaction_id'];

$ch = curl_init("$VORKPAY_API/payments/status?transactionId=" . urlencode($transactionId));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    "Authorization: Bearer $VORKPAY_SECRET",
    "Content-Type: application/json"
]);
$res = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$data = json_decode($res, true);
if ($httpCode === 200 && $data) {
    if ($data['status'] === 'paid') {
        $lockFile = sys_get_temp_dir() . '/vorkpay_paid_' . md5($transactionId) . '.lock';
        if (!file_exists($lockFile)) {
            file_put_contents($lockFile, '1');
            include_once dirname(__DIR__) . '/tracking.php';
            $amount = isset($data['amount']) ? (float)$data['amount'] : 9.90;
            $method = isset($data['paymentMethod']) ? $data['paymentMethod'] : 'mbway';
            
            sendUtmifyEvent($transactionId, 'paid', $method, $amount);
            sendFacebookConversion('Purchase', $amount);
        }
    }
    echo json_encode(['status' => $data['status']]);
} else {
    echo json_encode(['error' => 'Failed to check status']);
}
