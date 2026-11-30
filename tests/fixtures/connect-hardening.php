<?php

declare(strict_types=1);

// Bug #24: paymosgateway_connect.php must require ADMINAREA + POST, verify
// paymosgateway is active before start/poll/saving credentials, and normalize
// scheme+host case-insensitively when comparing source_url to SystemURL.

namespace WHMCS\Config {
    final class Setting
    {
        public static $url = 'HTTPS://Billing.Example.COM/whmcs/';
        public static function getValue($key)
        {
            return $key === 'SystemURL' ? self::$url : '';
        }
    }
}

namespace {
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
    $_SERVER['REQUEST_METHOD'] = ($scenario === 'non_post') ? 'GET' : 'POST';
    $_SESSION['adminid'] = 7;
    if ($scenario !== 'normalize_only') {
        $_POST['paymos_connect_action'] = 'start';
    }

    function checkPermission($permission, $return = false)
    {
        return $permission === 'Configure Payment Gateways' && $return === true;
    }
    function check_token($name = 'token', $form = '')
    {
        return $name === 'WHMCS.admin.default';
    }
    function getGatewayVariables($module)
    {
        global $scenario;
        return $scenario === 'inactive_gateway' ? array() : array('type' => 'Invoices');
    }

    ob_start();
    register_shutdown_function(static function () use ($scenario) {
        $body = (string) ob_get_clean();
        $code = http_response_code();

        if ($scenario === 'no_adminarea' || $scenario === 'non_post') {
            if ($body !== '') {
                fwrite(STDERR, "{$scenario} must not intercept connect action: {$body}\n");
                exit(1);
            }
            echo 'OK ' . $scenario . PHP_EOL;
            return;
        }

        if ($scenario === 'inactive_gateway') {
            $decoded = json_decode($body, true);
            if ($code !== 400 || !is_array($decoded) || !isset($decoded['error'])) {
                fwrite(STDERR, "Inactive gateway must fail closed with 400 JSON error: HTTP {$code} {$body}\n");
                exit(1);
            }
            echo "OK inactive_gateway\n";
            return;
        }

        if ($scenario === 'normalize_only') {
            $a = paymosgateway_connect_normalize_url('HTTPS://Billing.Example.COM:443/whmcs/');
            $b = paymosgateway_connect_normalize_url('https://billing.example.com/whmcs');
            $c = paymosgateway_connect_normalize_url('https://evil.example.com/whmcs');
            if ($a !== $b || $a === $c) {
                fwrite(STDERR, "URL normalization failed: a={$a} b={$b} c={$c}\n");
                exit(1);
            }
            echo "OK normalize_only\n";
            return;
        }

        fwrite(STDERR, "Unknown scenario: {$scenario}\n");
        exit(1);
    });

    require $pluginRoot . '/includes/hooks/paymosgateway_connect.php';
}
