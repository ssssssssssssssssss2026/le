<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$VORKPAY_SECRET = 'vps_live_5186732483a93fab3d01177eb453b81ec8d6e24d0f7e5c5975c4ba587c5ade0a';
$VORKPAY_API = 'https://vorkpay.com/api/v1';

// ─── Helper: VorkPay API request ────────────────────────────────
function vorkpayRequest($endpoint, $method = 'GET', $body = null) {
    global $VORKPAY_SECRET, $VORKPAY_API;
    $ch = curl_init($VORKPAY_API . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $VORKPAY_SECRET,
            'Content-Type: application/json',
        ],
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_POSTFIELDS     => $body ? json_encode($body) : null,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $response = curl_exec($ch);
    $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    curl_close($ch);

    $data = json_decode($response, true);
    return ['data' => $data, 'status' => $status, 'raw' => $response, 'error' => $error];
}

// ─── STATUS CHECK ───────────────────────────────────────────────
$action = $_GET['action'] ?? '';
if ($action === 'status') {
    $input = json_decode(file_get_contents('php://input'), true);
    $txId = $input['id'] ?? '';
    if (!$txId) {
        echo json_encode(['error' => 'Missing transaction id']);
        exit;
    }

    $res = vorkpayRequest("/payments/status?transactionId=" . urlencode($txId));
    $data = $res['data'];
    $status = $data['status'] ?? $data['paymentStatus'] ?? 'PENDING';

    // If paid, fire tracking
    $statusLower = strtolower($status);
    if (in_array($statusLower, ['paid', 'approved', 'completed', 'confirmed'])) {
        $lockFile = sys_get_temp_dir() . '/paid_' . md5($txId) . '.lock';
        if (!file_exists($lockFile)) {
            file_put_contents($lockFile, date('c'));
            if (file_exists(__DIR__ . '/tracking.php')) {
                include_once __DIR__ . '/tracking.php';
                $amt = $data['amount'] ?? $input['amount'] ?? 0;
                $method = $input['method'] ?? 'payment';
                sendUtmifyEvent($txId, 'paid', $method, $amt);
                sendFacebookConversion('Purchase', $amt, [
                    'email'       => $input['email'] ?? null,
                    'phone'       => $input['phone'] ?? null,
                    'name'        => $input['name'] ?? null,
                    'external_id' => $txId,
                ]);
            }
        }
    }

    echo json_encode([
        'status' => $status,
        'id' => $txId
    ]);
    exit;
}

// ─── CREATE TRANSACTION ─────────────────────────────────────────
$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

// Support both formats
if (isset($input['amountInCents'])) {
    $amount = $input['amountInCents'] / 100;
} elseif (isset($input['amount'])) {
    $amount = floatval($input['amount']);
} else {
    $amount = 9.90;
}
if ($amount <= 0) $amount = 9.90;

$method = $input['method'] ?? 'mbway';
$payer = $input['payer'] ?? [];
$stage = $input['stage'] ?? 'front';

if ($method === 'mbway') {
    $phone = $payer['phone'] ?? '';
    $phone = preg_replace('/\D/', '', $phone);
    if (strlen($phone) > 9) $phone = substr($phone, -9);

    if (!preg_match('/^9\d{8}$/', $phone)) {
        echo json_encode([
            'error' => 'INVALID_PHONE',
            'message' => 'O número inserido não é válido. Insira um telemóvel português (9x...).'
        ]);
        exit;
    }
}

$orderId = strtoupper($stage) . '-' . time() . '-' . rand(1000, 9999);

// Step 1: Init payment
$initRes = vorkpayRequest('/payments/init', 'POST', [
    'orderId' => $orderId,
    'amount'  => $amount
]);

if ($initRes['status'] >= 400 || !isset($initRes['data']['transactionId'])) {
    echo json_encode([
        'error' => 'Failed to init payment',
        'message' => 'Erro ao inicializar pagamento. Tenta novamente.',
        'debug' => $initRes['raw']
    ]);
    exit;
}

$transactionId = $initRes['data']['transactionId'];
$referenceData = null;

// Fire tracking IMMEDIATELY after init, before mbway might fail and exit
if (file_exists(__DIR__ . '/tracking.php')) {
    include_once __DIR__ . '/tracking.php';
    if ($stage === 'front') {
        sendUtmifyEvent($transactionId, 'waiting_payment', $method, $amount);
        // Facebook CAPI — InitiateCheckout with real customer data
        sendFacebookConversion('InitiateCheckout', $amount, [
            'email'       => $payer['email'] ?? null,
            'phone'       => $payer['phone'] ?? null,
            'name'        => $payer['name'] ?? null,
            'external_id' => $transactionId,
        ]);
    }
}

if ($method === 'mbway') {
    $phone = $payer['phone'] ?? '';
    $phone = preg_replace('/\D/', '', $phone);
    if (strlen($phone) > 9) $phone = substr($phone, -9);

    $mbwayRes = vorkpayRequest('/payments/mbway', 'POST', [
        'transactionId' => $transactionId,
        'phoneNumber'   => $phone
    ]);

    if ($mbwayRes['status'] >= 400 || (isset($mbwayRes['data']['error']))) {
        echo json_encode([
            'error' => 'MBWAY_FAILED',
            'message' => 'Erro ao enviar a notificação MB WAY. Por favor, verifica se o número está correto e se o serviço está ativo.',
            'debug' => $mbwayRes['raw']
        ]);
        exit;
    }
} else {
    // Multibanco
    $mbRes = vorkpayRequest('/payments/multibanco', 'POST', [
        'transactionId' => $transactionId
    ]);

    if ($mbRes['status'] < 400 && isset($mbRes['data']['entity'])) {
        $referenceData = [
            'entity'    => $mbRes['data']['entity'],
            'reference' => $mbRes['data']['reference'],
            'amount'    => $mbRes['data']['amount'] ?? $amount
        ];
    }
}

echo json_encode([
    'id'            => $transactionId,
    'transactionId' => $transactionId,
    'statusCode'    => 200,
    'referenceData' => $referenceData,
    'method'        => $method,
    'amount'        => $amount,
    'orderId'       => $orderId
]);
