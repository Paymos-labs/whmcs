<?php

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$paymosAutoloader = dirname(__DIR__, 2) . '/modules/gateways/paymosgateway/src/Autoloader.php';
if (!is_file($paymosAutoloader)) {
    return;
}

function paymosgateway_reconcile_load_helpers()
{
    $root = defined('ROOTDIR') ? rtrim((string) ROOTDIR, '/\\') : dirname(__DIR__, 2);
    if (!function_exists('getGatewayVariables') || !function_exists('logTransaction')) {
        $gatewayFunctions = $root . '/includes/gatewayfunctions.php';
        if (is_file($gatewayFunctions)) {
            require_once $gatewayFunctions;
        }
    }
    if (!function_exists('addInvoicePayment')) {
        $invoiceFunctions = $root . '/includes/invoicefunctions.php';
        if (is_file($invoiceFunctions)) {
            require_once $invoiceFunctions;
        }
    }
}

if (function_exists('add_hook')) {
    add_hook('AfterCronJob', 1, static function () use ($paymosAutoloader) {
        if (!is_file($paymosAutoloader)) {
            return;
        }
        require_once $paymosAutoloader;
        \PaymosWhmcs\Autoloader::register();

        paymosgateway_reconcile_load_helpers();
        if (!function_exists('getGatewayVariables')) {
            return;
        }

        $params = getGatewayVariables('paymosgateway');
        if (!is_array($params) || empty($params['type'])) {
            return;
        }

        if (!paymosgateway_reconcile_due()) {
            return;
        }

        try {
            \PaymosWhmcs\Migrations::ensure();
            (new \PaymosWhmcs\Reconciler(
                new \PaymosWhmcs\InvoiceStore(),
                new \PaymosWhmcs\WhmcsAdapter()
            ))->run($params);
            paymosgateway_reconcile_mark_ran();
        } catch (\Throwable $error) {
            if (function_exists('logTransaction')) {
                try {
                    logTransaction('paymosgateway', array('reason' => $error->getMessage()), 'Invoice reconciliation did not run (retrying on next cron run)');
                } catch (\Throwable $logError) {
                    // Never allow a logging failure to abort later cron hooks.
                }
            }
        }
    });

    add_hook('AfterCronJob', 2, static function () use ($paymosAutoloader) {
        if (!is_file($paymosAutoloader)) {
            return;
        }
        require_once $paymosAutoloader;
        \PaymosWhmcs\Autoloader::register();

        paymosgateway_reconcile_load_helpers();
        if (!function_exists('getGatewayVariables')) {
            return;
        }
        $params = getGatewayVariables('paymosgateway');
        if (!is_array($params) || empty($params['type'])) {
            return;
        }
        try {
            \PaymosWhmcs\Migrations::ensure();
            $store = new \PaymosWhmcs\RefundIntentStore();
            $store->install();
            (new \PaymosWhmcs\RefundAdapter($params, $store))->run();
        } catch (\Throwable $error) {
            if (function_exists('logTransaction')) {
                try {
                    logTransaction('paymosgateway', array('reason' => $error->getMessage()), 'Refund checks did not run (retrying on next cron run)');
                } catch (\Throwable $logError) {
                    // Never allow a logging failure to abort later cron hooks.
                }
            }
        }
    });
}

function paymosgateway_reconcile_due($now = null)
{
    if (!class_exists('\\WHMCS\\Database\\Capsule')) {
        return true;
    }

    $key = 'paymosgateway_reconcile_last_run';
    $now = $now === null ? time() : (int) $now;
    $row = \WHMCS\Database\Capsule::table('tblconfiguration')->where('setting', $key)->first();
    $lastRun = $row && isset($row->value) ? (int) $row->value : 0;

    if ($lastRun > 0 && ($now - $lastRun) < 600) {
        return false;
    }

    return true;
}

function paymosgateway_reconcile_mark_ran($now = null)
{
    if (!class_exists('\\WHMCS\\Database\\Capsule')) {
        return;
    }

    $key = 'paymosgateway_reconcile_last_run';
    $now = $now === null ? time() : (int) $now;
    $table = \WHMCS\Database\Capsule::table('tblconfiguration');
    try {
        if (method_exists($table, 'updateOrInsert')) {
            $table->updateOrInsert(array('setting' => $key), array('value' => (string) $now));
            return;
        }
        $affected = $table->where('setting', $key)->update(array('value' => (string) $now));
        if ((int) $affected === 0) {
            \WHMCS\Database\Capsule::table('tblconfiguration')->insert(array('setting' => $key, 'value' => (string) $now));
        }
    } catch (\Throwable $e) {
        $errorInfo = isset($e->errorInfo) && is_array($e->errorInfo) ? $e->errorInfo : array();
        if ((int) ($errorInfo[1] ?? 0) === 1062 || (string) $e->getCode() === '23505') {
            \WHMCS\Database\Capsule::table('tblconfiguration')
                ->where('setting', $key)
                ->update(array('value' => (string) $now));
            return;
        }
        throw $e;
    }
}
