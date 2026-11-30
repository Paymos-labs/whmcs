<?php

declare(strict_types=1);

// Bug #1: partial uninstall (hooks present, modules/gateways/paymosgateway/ removed)
// must never cause a fatal error / WSOD on any WHMCS request.

error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

define('WHMCS', true);
define('ADMINAREA', true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['paymos_connect_action'] = 'start';
$_POST['paymos_refund_action'] = 'full';

$GLOBALS['partial_hooks'] = array();
function add_hook($name, $priority, $fn)
{
    $GLOBALS['partial_hooks'][$name][] = $fn;
}

$pluginRoot = dirname(__DIR__, 2);
$tempRoot = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'paymos-whmcs-partial-' . bin2hex(random_bytes(6));
mkdir($tempRoot . '/includes/hooks', 0777, true);

try {
    foreach (array('paymosgateway_connect.php', 'paymosgateway_reconcile.php', 'paymosgateway_refunds.php') as $hook) {
        copy($pluginRoot . '/includes/hooks/' . $hook, $tempRoot . '/includes/hooks/' . $hook);
        require $tempRoot . '/includes/hooks/' . $hook;
    }
    if (count($GLOBALS['partial_hooks']) !== 0) {
        fwrite(STDERR, "Hooks must not register callbacks when module files are missing.\n");
        exit(1);
    }
} finally {
    foreach (glob($tempRoot . '/includes/hooks/*') ?: array() as $f) {
        @unlink($f);
    }
    @rmdir($tempRoot . '/includes/hooks');
    @rmdir($tempRoot . '/includes');
    @rmdir($tempRoot);
}

echo "OK partial-uninstall\n";
