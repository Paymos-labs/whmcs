<?php

declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo 'Method Not Allowed';
    exit;
}

try {
    require_once __DIR__ . '/../../../init.php';
    require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
    require_once __DIR__ . '/../../../includes/invoicefunctions.php';
    require_once __DIR__ . '/../paymosgateway/src/Autoloader.php';

    \PaymosWhmcs\Autoloader::register();

    $gatewayModuleName = basename(__FILE__, '.php');
    $gatewayParams = getGatewayVariables($gatewayModuleName);

    if (!is_array($gatewayParams) || empty($gatewayParams['type'])) {
        http_response_code(403);
        echo 'Module not activated';
        exit;
    }

    $rawBody = file_get_contents('php://input');
    $signature = \PaymosWhmcs\CallbackProcessor::extractSignatureHeader();
    $result = (new \PaymosWhmcs\CallbackProcessor(
        new \PaymosWhmcs\WhmcsAdapter(),
        new \PaymosWhmcs\InvoiceStore(),
        new \PaymosWhmcs\EventStore()
    ))->handle($rawBody === false ? '' : $rawBody, $signature, $gatewayParams);

    http_response_code($result->statusCode());
    echo $result->body();
} catch (\Throwable $e) {
    if (function_exists('logTransaction')) {
        try {
            logTransaction('paymosgateway', array('error' => $e->getMessage()), 'Internal error');
        } catch (\Throwable $logError) {
            // Preserve controlled 500 response even when logging fails.
        }
    }
    http_response_code(500);
    echo 'Processing failed';
}
