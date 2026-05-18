<?php
// tracking.php — Facebook Conversions API + Utmify (BlockCraft / Brickly)
// Adapted from metaeuro.site

// ─── HELPERS ────────────────────────────────────────────────────

function getProductNameByAmount($amount) {
    $map = [
        '9.90'  => 'LEGO Set 9,90€',
        '19.90' => 'LEGO Set Premium',
        '29.90' => 'LEGO Set Deluxe',
        '99.90' => 'Pack F1 + 3 Quadros',
        '169.90'=> 'Pack 3 F1',
    ];
    foreach ($map as $k => $v) {
        if (abs($amount - floatval($k)) < 0.1) return $v;
    }
    return 'Brickly - Produto LEGO';
}

/**
 * Extract _fbc / _fbp cookies from the request.
 * If _fbc is missing but fbclid exists in the query string, build it.
 */
function getFbClickParams() {
    $fbc = $_COOKIE['_fbc'] ?? null;
    $fbp = $_COOKIE['_fbp'] ?? null;

    if (!$fbc) {
        $fbclid = $_GET['fbclid'] ?? null;
        if (!$fbclid && isset($_SERVER['HTTP_REFERER'])) {
            $parsed = parse_url($_SERVER['HTTP_REFERER']);
            if (isset($parsed['query'])) {
                parse_str($parsed['query'], $qs);
                $fbclid = $qs['fbclid'] ?? null;
            }
        }
        if ($fbclid) {
            $fbc = 'fb.1.' . (time() * 1000) . '.' . $fbclid;
        }
    }

    return ['fbc' => $fbc, 'fbp' => $fbp];
}

function getClientIp() {
    $headers = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'];
    foreach ($headers as $h) {
        if (!empty($_SERVER[$h])) {
            $ip = explode(',', $_SERVER[$h])[0];
            return trim($ip);
        }
    }
    return '127.0.0.1';
}

function getClientUserAgent() {
    return $_SERVER['HTTP_USER_AGENT'] ?? '';
}

function getEventSourceUrl() {
    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'blockcrafth.vercel.app';
    $uri = $_SERVER['HTTP_REFERER'] ?? ($proto . '://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'));
    return $uri;
}

// ─── UTMIFY ─────────────────────────────────────────────────────

function sendUtmifyEvent($orderId, $status, $paymentMethod, $amount) {
    $token = "0XLNVwhadplalHWeNX7AJx9nCj30njEu7lp0";
    $url = "https://api.utmify.com.br/api-credentials/orders";

    $productName = getProductNameByAmount($amount);
    $priceInCents = intval(round($amount * 100));

    $customer = [
        "name"     => "Cliente Brickly",
        "email"    => "cliente@brickly.pt",
        "phone"    => "351912345678",
        "document" => "12345678909",
        "country"  => "PT",
        "ip"       => getClientIp()
    ];

    $payload = [
        "orderId"       => $orderId,
        "platform"      => "Brickly",
        "paymentMethod" => $paymentMethod === 'mbway' ? 'pix' : 'boleto',
        "status"        => $status,
        "createdAt"     => gmdate("Y-m-d H:i:s"),
        "approvedDate"  => $status === 'paid' ? gmdate("Y-m-d H:i:s") : null,
        "refundedAt"    => null,
        "customer"      => $customer,
        "products"      => [
            [
                "id"           => "PROD-" . md5($productName),
                "name"         => $productName,
                "planId"       => null,
                "planName"     => null,
                "quantity"     => 1,
                "priceInCents" => $priceInCents
            ]
        ],
        "trackingParameters" => [
            "src"          => null,
            "sck"          => null,
            "utm_source"   => null,
            "utm_campaign" => null,
            "utm_medium"   => null,
            "utm_content"  => null,
            "utm_term"     => null
        ],
        "commission" => [
            "totalPriceInCents"  => $priceInCents,
            "gatewayFeeInCents"  => 0,
            "userCommissionInCents" => $priceInCents,
            "currency" => "EUR"
        ],
        "isTest" => false
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "x-api-token: $token",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $res = curl_exec($ch);
    curl_close($ch);
}

// ─── FACEBOOK CONVERSIONS API (CAPI) ───────────────────────────

function sendFacebookConversion($eventName, $amount, $extraUserData = []) {
    $pixelId = "1685508096026195";
    $token   = "EAALyBCMepIsBRdx0SC8ZCJBk55K1xAncoNjQt5IbnoBChemlKMI0e42zqWkODen1QlwKydplnNv2MUQy8hgEaEUw9SzO9xaVO0ZBAj8UIZBy3crudzBNRMr9Ov5w1gYeqtZAhJV3WZC9bMlvZBbEkTlxH6nedZAEklM3QMvzwcsmkpX3YYIRjDfpE2WZB4tMXZA9PKQZDZD";
    $url     = "https://graph.facebook.com/v19.0/$pixelId/events";

    $fbParams = getFbClickParams();

    $userData = [
        "em" => [hash('sha256', strtolower(trim($extraUserData['email'] ?? 'cliente@brickly.pt')))],
        "ph" => [hash('sha256', preg_replace('/\D/', '', $extraUserData['phone'] ?? '351912345678'))],
        "client_ip_address" => getClientIp(),
        "client_user_agent" => getClientUserAgent(),
        "country" => [hash('sha256', 'pt')],
    ];

    if (!empty($fbParams['fbc'])) {
        $userData['fbc'] = $fbParams['fbc'];
    }
    if (!empty($fbParams['fbp'])) {
        $userData['fbp'] = $fbParams['fbp'];
    }
    if (!empty($extraUserData['external_id'])) {
        $userData['external_id'] = [hash('sha256', $extraUserData['external_id'])];
    }
    if (!empty($extraUserData['name'])) {
        $parts = explode(' ', trim($extraUserData['name']), 2);
        $userData['fn'] = [hash('sha256', strtolower(trim($parts[0])))];
        if (isset($parts[1])) {
            $userData['ln'] = [hash('sha256', strtolower(trim($parts[1])))];
        }
    }

    $event = [
        "event_name"    => $eventName,
        "event_time"    => time(),
        "event_id"      => $eventName . '_' . time() . '_' . bin2hex(random_bytes(4)),
        "action_source" => "website",
        "event_source_url" => getEventSourceUrl(),
        "user_data"     => $userData,
        "custom_data"   => [
            "currency"     => "EUR",
            "value"        => floatval($amount),
            "content_name" => getProductNameByAmount($amount),
            "content_type" => "product",
            "contents"     => [
                [
                    "id"       => "PROD-" . md5(getProductNameByAmount($amount)),
                    "quantity" => 1
                ]
            ]
        ]
    ];

    $payload = [
        "data" => [$event]
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer $token",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $res = curl_exec($ch);
    curl_close($ch);
    
    return $res;
}

// ─── DIRECT POST HANDLER ───────────────────────────────────────
if (basename($_SERVER['SCRIPT_FILENAME']) === 'tracking.php' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if ($input) {
        $status    = $input['status'] ?? 'unknown';
        $amount    = floatval($input['amount'] ?? 0);
        $method    = $input['method'] ?? 'mbway';
        $orderId   = $input['orderId'] ?? ('ORD-' . time());
        $eventName = $input['event_name'] ?? ($status === 'paid' ? 'Purchase' : 'InitiateCheckout');

        if (!empty($input['fbc'])) $_COOKIE['_fbc'] = $input['fbc'];
        if (!empty($input['fbp'])) $_COOKIE['_fbp'] = $input['fbp'];

        $extraUser = [
            'email'       => $input['email'] ?? null,
            'phone'       => $input['phone'] ?? null,
            'name'        => $input['name']  ?? null,
            'external_id' => $orderId,
        ];

        sendFacebookConversion($eventName, $amount, $extraUser);
        sendUtmifyEvent($orderId, $status, $method, $amount);

        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        exit;
    }
}
?>
