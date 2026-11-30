<?php

declare(strict_types=1);

// Bug #2: AfterCronJob reconcile hook must load gatewayfunctions.php and
// invoicefunctions.php from ROOTDIR, check empty($params['type']), catch
// Priority 1 Throwables with logTransaction, update paymosgateway_reconcile_last_run
// ONLY after Reconciler::run() succeeds, and survive 1062 duplicate insert races.

namespace WHMCS\Database {
    final class Capsule
    {
        public static $config = array();
        public static $failNextInsertWith1062 = false;
        public static $failInvoicesQuery = false;

        public static function schema()
        {
            return new class {
                public function hasTable($t) { return true; }
                public function hasColumn($t, $c) { return true; }
            };
        }

        public static function table($name)
        {
            return new class($name) {
                private $table;
                private $setting;
                public function __construct($t) { $this->table = $t; }
                public function where($col, $op, $val = null)
                {
                    if ($col === 'setting') {
                        $this->setting = func_num_args() === 2 ? $op : $val;
                    }
                    return $this;
                }
                public function whereNotIn($col, array $vals) { return $this; }
                public function orderBy($col, $dir = 'asc') { return $this; }
                public function limit($n) { return $this; }
                public function get()
                {
                    if ($this->table === 'mod_paymos_invoices' && Capsule::$failInvoicesQuery) {
                        throw new \RuntimeException('Simulated DB query failure during Reconciler::run');
                    }
                    return array();
                }
                public function first()
                {
                    if ($this->table === 'tblconfiguration' && isset(Capsule::$config[$this->setting])) {
                        return (object) array('setting' => $this->setting, 'value' => Capsule::$config[$this->setting]);
                    }
                    return null;
                }
                public function value($col)
                {
                    $row = $this->first();
                    return $row !== null ? $row->value : null;
                }
                public function update(array $data)
                {
                    if ($this->table === 'tblconfiguration' && isset(Capsule::$config[$this->setting])) {
                        Capsule::$config[$this->setting] = $data['value'];
                        return 1;
                    }
                    return 0;
                }
                public function insert(array $data)
                {
                    if ($this->table === 'tblconfiguration' && Capsule::$failNextInsertWith1062) {
                        Capsule::$failNextInsertWith1062 = false;
                        Capsule::$config[$data['setting']] = '1';
                        $e = new \PDOException('Duplicate entry');
                        $e->errorInfo = array('23000', '1062', 'Duplicate entry');
                        throw $e;
                    }
                    Capsule::$config[$data['setting']] = $data['value'];
                    return true;
                }
            };
        }
    }
}

namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($severity, $message, $file, $line) {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    define('WHMCS', true);
    $tempRoot = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'paymos-whmcs-rec-' . bin2hex(random_bytes(6));
    mkdir($tempRoot . '/includes', 0777, true);
    define('ROOTDIR', $tempRoot);

    $GLOBALS['rec_hooks'] = array();
    $GLOBALS['rec_logs'] = array();
    $GLOBALS['rec_gateway_params'] = array('type' => '', 'mode' => 'sandbox');
    $GLOBALS['rec_gw_loaded'] = false;
    $GLOBALS['rec_inv_loaded'] = false;

    file_put_contents($tempRoot . '/includes/gatewayfunctions.php', <<<'PHP'
<?php
$GLOBALS['rec_gw_loaded'] = true;
function getGatewayVariables($name)
{
    return $GLOBALS['rec_gateway_params'];
}
function logTransaction($gateway, $data, $status)
{
    $GLOBALS['rec_logs'][] = array('gateway' => $gateway, 'data' => $data, 'status' => $status);
}
PHP
    );
    file_put_contents($tempRoot . '/includes/invoicefunctions.php', <<<'PHP'
<?php
$GLOBALS['rec_inv_loaded'] = true;
function addInvoicePayment($invoiceId, $transId, $amount, $fee, $gateway) {}
PHP
    );

    register_shutdown_function(static function () use ($tempRoot) {
        @unlink($tempRoot . '/includes/gatewayfunctions.php');
        @unlink($tempRoot . '/includes/invoicefunctions.php');
        @rmdir($tempRoot . '/includes');
        @rmdir($tempRoot);
    });

    function add_hook($name, $priority, $fn)
    {
        $GLOBALS['rec_hooks'][$name][$priority] = $fn;
    }

    $pluginRoot = dirname(__DIR__, 2);
    $sdkSrc = getenv('PAYMOS_SDK_SRC')
        ? rtrim((string) getenv('PAYMOS_SDK_SRC'), '/\\')
        : dirname($pluginRoot) . '/php-sdk/src';
    spl_autoload_register(static function ($class) use ($sdkSrc) {
        if (strncmp($class, 'Paymos\\', 7) === 0) {
            $path = $sdkSrc . '/' . str_replace('\\', '/', substr($class, 7)) . '.php';
            if (is_file($path)) { require_once $path; }
        }
    });

    require $pluginRoot . '/includes/hooks/paymosgateway_reconcile.php';

    $p1 = $GLOBALS['rec_hooks']['AfterCronJob'][1];

    // 1. Empty type ('') must load helpers and skip reconciliation without writing last_run.
    $p1();
    if (!$GLOBALS['rec_gw_loaded'] || !$GLOBALS['rec_inv_loaded']) {
        fwrite(STDERR, "Reconcile hook must load both gatewayfunctions.php and invoicefunctions.php.\n");
        exit(1);
    }
    if (isset(\WHMCS\Database\Capsule::$config['paymosgateway_reconcile_last_run'])) {
        fwrite(STDERR, "Inactive gateway (empty type) must not mark reconcile as run.\n");
        exit(1);
    }

    // 2. Failure inside Priority 1 must be isolated, logged, and NOT set last_run.
    $GLOBALS['rec_gateway_params'] = array('type' => 'Invoices', 'mode' => 'sandbox');
    \WHMCS\Database\Capsule::$failInvoicesQuery = true;
    $p1();
    if (count($GLOBALS['rec_logs']) !== 1 || strpos($GLOBALS['rec_logs'][0]['status'], 'Invoice reconciliation did not run') === false) {
        fwrite(STDERR, "Priority 1 Throwable must be caught and logged via logTransaction.\n");
        exit(1);
    }
    if (isset(\WHMCS\Database\Capsule::$config['paymosgateway_reconcile_last_run'])) {
        fwrite(STDERR, "Failed Reconciler::run() must NOT advance paymosgateway_reconcile_last_run.\n");
        exit(1);
    }

    // 3. Recovery on next tick succeeds and advances last_run (surviving 1062 duplicate race).
    \WHMCS\Database\Capsule::$failInvoicesQuery = false;
    \WHMCS\Database\Capsule::$failNextInsertWith1062 = true;
    $p1();
    if (empty(\WHMCS\Database\Capsule::$config['paymosgateway_reconcile_last_run'])) {
        fwrite(STDERR, "Successful Reconciler::run() must persist paymosgateway_reconcile_last_run even on 1062 insert race.\n");
        exit(1);
    }
    if (paymosgateway_reconcile_due() !== false) {
        fwrite(STDERR, "Reconcile must respect 600s cooldown after successful run.\n");
        exit(1);
    }

    echo "OK reconcile-hook\n";
}
