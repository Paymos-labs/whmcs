<?php

declare(strict_types=1);

// Bug #15: paymosgateway_refunds.php POST handler must require ADMINAREA,
// return 403 for refund_admin_access_denied, allowlist known refund_* codes (409),
// and mask unexpected Throwables as refund_internal_error (500) while logging server-side.

$scenario = $argv[1] ?? '';
$pluginRoot = dirname(__DIR__, 2);
$sdkSrc = getenv('PAYMOS_SDK_SRC')
    ? rtrim((string) getenv('PAYMOS_SDK_SRC'), '/\\')
    : dirname($pluginRoot) . '/php-sdk/src';

spl_autoload_register(static function ($class) use ($sdkSrc) {
    if (strncmp($class, 'Paymos\\', 7) === 0) {
        $file = $sdkSrc . '/' . str_replace('\\', '/', substr($class, 7)) . '.php';
        if (is_file($file)) { require_once $file; }
    }
});

define('WHMCS', true);
if ($scenario !== 'no_adminarea') {
    define('ADMINAREA', true);
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['paymos_refund_action'] = ($scenario === 'invalid_action') ? 'partial' : 'full';
$_SESSION['adminid'] = 1;

$GLOBALS['rh_logs'] = array();
function logTransaction($gateway, $data, $status)
{
    $GLOBALS['rh_logs'][] = array('gateway' => $gateway, 'data' => $data, 'status' => $status);
}
function checkPermission($permission, $return = false)
{
    global $scenario;
    return $scenario !== 'denied';
}
function check_token($name = 'token', $form = '')
{
    return true;
}
function getGatewayVariables($module)
{
    global $scenario;
    if ($scenario === 'internal_error') {
        throw new \PDOException('SQLSTATE[HY000]: secret_db_password_leak');
    }
    return array('type' => 'Invoices', 'mode' => 'sandbox');
}

ob_start();
register_shutdown_function(static function () use ($scenario) {
    $body = (string) ob_get_clean();
    $code = http_response_code();
    $decoded = json_decode($body, true);

    if ($scenario === 'no_adminarea') {
        if ($body !== '') {
            fwrite(STDERR, "Without ADMINAREA, refund POST must not be intercepted: {$body}\n");
            exit(1);
        }
        echo "OK no_adminarea\n";
        return;
    }

    if (!is_array($decoded)) {
        fwrite(STDERR, "Expected JSON response for {$scenario}, got: {$body}\n");
        exit(1);
    }

    if ($scenario === 'denied') {
        if ($code !== 403 || ($decoded['reason'] ?? '') !== 'refund_admin_access_denied') {
            fwrite(STDERR, "Expected 403 refund_admin_access_denied, got HTTP {$code} {$body}\n");
            exit(1);
        }
    } elseif ($scenario === 'invalid_action') {
        if ($code !== 409 || ($decoded['reason'] ?? '') !== 'refund_action_invalid') {
            fwrite(STDERR, "Expected 409 refund_action_invalid, got HTTP {$code} {$body}\n");
            exit(1);
        }
    } elseif ($scenario === 'internal_error') {
        if ($code !== 500 || ($decoded['reason'] ?? '') !== 'refund_internal_error'
            || strpos($body, 'secret_db_password_leak') !== false
            || count($GLOBALS['rh_logs']) !== 1
            || strpos((string) ($GLOBALS['rh_logs'][0]['data']['error'] ?? ''), 'secret_db_password_leak') === false) {
            fwrite(STDERR, "Expected masked 500 refund_internal_error + server log, got HTTP {$code} {$body}\n");
            exit(1);
        }
    } else {
        fwrite(STDERR, "Unknown scenario: {$scenario}\n");
        exit(1);
    }

    echo 'OK ' . $scenario . PHP_EOL;
});

require $pluginRoot . '/includes/hooks/paymosgateway_refunds.php';
