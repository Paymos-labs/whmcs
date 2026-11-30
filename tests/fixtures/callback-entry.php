<?php

declare(strict_types=1);

// Isolated subprocess integration fixture exercising the REAL
// modules/gateways/callback/paymosgateway.php entrypoint for Bugs #4 & #14.

$scenario = $argv[1] ?? '';
$pluginRoot = dirname(__DIR__, 2);
$sdkSrc = getenv('PAYMOS_SDK_SRC')
    ? rtrim((string) getenv('PAYMOS_SDK_SRC'), '/\\')
    : dirname($pluginRoot) . '/php-sdk/src';

$tempRoot = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'paymos-whmcs-cb-' . bin2hex(random_bytes(6));
$dirs = array(
    $tempRoot,
    $tempRoot . '/includes',
    $tempRoot . '/modules/gateways/callback',
    $tempRoot . '/modules/gateways/paymosgateway/src',
);
foreach ($dirs as $dir) {
    if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
        fwrite(STDERR, "Failed to create temp dir: {$dir}\n");
        exit(1);
    }
}

$cleanup = static function () use ($tempRoot) {
    if (!is_dir($tempRoot)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tempRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        if ($entry->isDir()) {
            @rmdir($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($tempRoot);
};

// Copy the REAL callback entrypoint unchanged into the simulated WHMCS root.
copy(
    $pluginRoot . '/modules/gateways/callback/paymosgateway.php',
    $tempRoot . '/modules/gateways/callback/paymosgateway.php'
);

// Stub WHMCS init.php, gatewayfunctions.php, invoicefunctions.php and bridge Autoloader.php.
file_put_contents($tempRoot . '/init.php', <<<'PHP'
<?php
$GLOBALS['cb_init_loaded'] = true;
if (!defined('WHMCS')) {
    define('WHMCS', true);
}
if (($GLOBALS['cb_scenario'] ?? '') === 'db_error_init') {
    throw new \PDOException('Simulated DB outage in init.php');
}
PHP
);

file_put_contents($tempRoot . '/includes/gatewayfunctions.php', <<<'PHP'
<?php
function getGatewayVariables($module)
{
    if (($GLOBALS['cb_scenario'] ?? '') === 'inactive') {
        return array();
    }
    return array(
        'type' => 'Invoices',
        'paymentmethod' => 'paymosgateway',
        'mode' => 'sandbox',
    );
}

function logTransaction($gateway, $data, $status)
{
    $GLOBALS['cb_logs'][] = array('gateway' => $gateway, 'data' => $data, 'status' => $status);
}

function checkCbInvoiceID($invoiceId, $gateway)
{
    return (int) $invoiceId;
}

function checkCbTransID($transId)
{
    return true;
}
PHP
);

file_put_contents($tempRoot . '/includes/invoicefunctions.php', <<<'PHP'
<?php
function addInvoicePayment($invoiceId, $transId, $amount, $fee, $gateway)
{
    $GLOBALS['cb_payments'][] = array(
        'invoice_id' => (int) $invoiceId,
        'trans_id' => (string) $transId,
        'amount' => (string) $amount,
        'fee' => (string) $fee,
        'gateway' => (string) $gateway,
    );
}
PHP
);

$autoloaderBridge = "<?php\n"
    . "spl_autoload_register(static function (\$class) {\n"
    . "    \$sdkPrefix = 'Paymos\\\\';\n"
    . "    if (strncmp(\$class, \$sdkPrefix, strlen(\$sdkPrefix)) === 0) {\n"
    . "        \$file = " . var_export($sdkSrc . '/', true) . " . str_replace('\\\\', '/', substr(\$class, strlen(\$sdkPrefix))) . '.php';\n"
    . "        if (is_file(\$file)) { require_once \$file; }\n"
    . "    }\n"
    . "});\n"
    . "require_once " . var_export($pluginRoot . '/modules/gateways/paymosgateway/src/Autoloader.php', true) . ";\n";
file_put_contents($tempRoot . '/modules/gateways/paymosgateway/src/Autoloader.php', $autoloaderBridge);

// Register SDK autoloader BEFORE declaring stub CurlTransport implementing TransportInterface.
spl_autoload_register(static function ($class) use ($sdkSrc) {
    $sdkPrefix = 'Paymos\\';
    if (strncmp($class, $sdkPrefix, strlen($sdkPrefix)) === 0) {
        $file = $sdkSrc . '/' . str_replace('\\', '/', substr($class, strlen($sdkPrefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

// Stub WHMCS\Database\Capsule & localAPI & Paymos\Http\CurlTransport in-process
// so no network or real database runs while testing the REAL callback script.
eval(<<<'PHP'
namespace Paymos\Http {
    final class CurlTransport implements TransportInterface
    {
        public function request($method, $url, array $headers, $body, $timeoutSeconds)
        {
            return new HttpResponse(200, json_encode(array(
                'invoice_id' => 'inv_cb_1',
                'project_id' => 'prj_cb_1',
                'status' => 'paid',
                'is_test' => true,
                'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
            )), array());
        }
    }
}

namespace WHMCS\Database {
    final class Capsule
    {
        public static $tables = array();
        public static $schemaCalls = 0;
        public static $failSchema = false;

        public static function schema()
        {
            self::$schemaCalls++;
            if (self::$failSchema) {
                throw new \PDOException('Simulated MySQL schema failure');
            }
            return new class {
                public function hasTable($t) { return true; }
                public function hasColumn($t, $c) { return true; }
            };
        }

        public static function connection()
        {
            return new class {
                public function getPdo()
                {
                    return new class {
                        public function query($sql)
                        {
                            return new class {
                                public function fetchColumn() { return 'whmcs_cb_db'; }
                            };
                        }
                        public function prepare($sql)
                        {
                            return new class($sql) {
                                private $sql;
                                public function __construct($sql) { $this->sql = $sql; }
                                public function execute(array $v = array()) { return true; }
                                public function fetchColumn() { return 1; }
                            };
                        }
                    };
                }
            };
        }

        public static function table($name)
        {
            return new class($name) {
                private $table;
                private $wheres = array();
                public function __construct($t) { $this->table = $t; }
                public function useWritePdo() { return $this; }
                public function where($c, $o, $v = null)
                {
                    $this->wheres[] = array($c, func_num_args() === 2 ? '=' : $o, func_num_args() === 2 ? $o : $v);
                    return $this;
                }
                private function matchRow(array $row)
                {
                    foreach ($this->wheres as $w) {
                        $actual = $row[$w[0]] ?? null;
                        if ($w[1] === '=' && (string) $actual !== (string) $w[2]) { return false; }
                        if ($w[1] === '<' && !(is_numeric($actual) && (int) $actual < (int) $w[2])) { return false; }
                    }
                    return true;
                }
                public function first()
                {
                    foreach (Capsule::$tables[$this->table] ?? array() as $row) {
                        if ($this->matchRow($row)) { return (object) $row; }
                    }
                    return null;
                }
                public function value($col)
                {
                    $r = $this->first();
                    return ($r !== null && isset($r->{$col})) ? $r->{$col} : null;
                }
                public function exists() { return $this->first() !== null; }
                public function insert(array $data)
                {
                    Capsule::$tables[$this->table][] = $data;
                    return true;
                }
                public function update(array $data)
                {
                    $n = 0;
                    foreach (Capsule::$tables[$this->table] ?? array() as $k => $row) {
                        if ($this->matchRow($row)) {
                            Capsule::$tables[$this->table][$k] = array_merge($row, $data);
                            $n++;
                        }
                    }
                    return $n;
                }
                public function updateOrInsert(array $where, array $values)
                {
                    $q = Capsule::table($this->table);
                    foreach ($where as $k => $v) { $q->where($k, $v); }
                    if ($q->update($values) === 0) {
                        $this->insert(array_merge($where, $values));
                    }
                    return true;
                }
                public function delete()
                {
                    $n = 0;
                    foreach (Capsule::$tables[$this->table] ?? array() as $k => $row) {
                        if ($this->matchRow($row)) {
                            unset(Capsule::$tables[$this->table][$k]);
                            $n++;
                        }
                    }
                    return $n;
                }
            };
        }
    }
}
PHP
);

function localAPI($command, array $values = array())
{
    if ($command === 'GetInvoice') {
        return array('result' => 'success', 'invoiceid' => 42, 'userid' => 77, 'total' => '100.00', 'balance' => '100.00', 'status' => 'Unpaid');
    }
    if ($command === 'GetClientsDetails') {
        return array('result' => 'success', 'client' => array('id' => 77, 'currency_code' => 'USD'));
    }
    return array('result' => 'error', 'message' => 'unexpected');
}

// Register fake php://input stream wrapper so callback/paymosgateway.php reads our body.
final class CallbackInputStream
{
    /** @var resource|null */
    public $context;
    /** @var string */
    public static $payload = '';
    /** @var int */
    private $pos = 0;

    public function stream_open($path, $mode, $options, &$openedPath)
    {
        $this->pos = 0;
        return $path === 'php://input';
    }

    public function stream_read($count)
    {
        $chunk = substr(self::$payload, $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk;
    }

    public function stream_eof()
    {
        return $this->pos >= strlen(self::$payload);
    }

    public function stream_stat()
    {
        return array();
    }
}

$GLOBALS['cb_scenario'] = $scenario;
$GLOBALS['cb_init_loaded'] = false;
$GLOBALS['cb_logs'] = array();
$GLOBALS['cb_payments'] = array();

$payload = json_encode(array(
    'event_id' => 'evt_cb_' . $scenario,
    'event_type' => 'invoice.paid',
    'version' => 1,
    'occurred_at' => time(),
    'data' => array(
        'invoice_id' => 'inv_cb_1',
        'project_id' => 'prj_cb_1',
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
    ),
));
$secret = 'whsec_cb_sandbox';
$now = time();
$validSignature = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $payload, $secret);

\WHMCS\Database\Capsule::$tables['mod_paymos_invoices'] = array(
    array(
        'id' => 1,
        'whmcs_invoice_id' => 42,
        'paymos_invoice_id' => 'inv_cb_1',
        'external_order_id' => 'whmcs_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_cb_1',
        'amount' => '100.00',
        'invoice_total' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_cb_1',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ),
);

require_once $pluginRoot . '/modules/gateways/paymosgateway/src/Autoloader.php';
\PaymosWhmcs\Autoloader::register();
\PaymosWhmcs\Config::useConfigForTests(array(
    'environments' => array(
        'sandbox' => array(
            'base_url' => 'https://api.paymos.test',
            'api_key' => 'pk_test_cb',
            'api_secret' => 'sk_test_cb',
            'project_id' => 'prj_cb_1',
            'webhook_secret' => $secret,
        ),
    ),
));

unset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'], $_SERVER['REDIRECT_HTTP_X_WEBHOOK_SIGNATURE']);
$_SERVER['REQUEST_METHOD'] = ($scenario === 'non_post') ? 'GET' : 'POST';
CallbackInputStream::$payload = $payload;

if ($scenario === 'bad_signature') {
    $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] = 't=' . $now . ',v1=' . str_repeat('0', 64);
} elseif ($scenario === 'redirect_header') {
    $_SERVER['REDIRECT_HTTP_X_WEBHOOK_SIGNATURE'] = $validSignature;
} elseif ($scenario === 'valid') {
    $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] = $validSignature;
} elseif ($scenario === 'db_error_schema') {
    $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] = $validSignature;
    \WHMCS\Database\Capsule::$failSchema = true;
}

stream_wrapper_unregister('php');
stream_wrapper_register('php', 'CallbackInputStream');

ob_start();
register_shutdown_function(static function () use ($scenario, $cleanup) {
    @stream_wrapper_restore('php');
    $body = (string) ob_get_clean();
    $code = http_response_code();
    $cleanup();

    $fail = static function ($msg) use ($code, $body) {
        fwrite(STDERR, $msg . " (HTTP {$code}, body=" . var_export($body, true) . ")\n");
        exit(1);
    };

    if ($scenario === 'non_post') {
        if ($code !== 405 || !empty($GLOBALS['cb_init_loaded'])) {
            $fail('GET must return 405 before loading init.php or touching DB');
        }
    } elseif ($scenario === 'inactive') {
        if ($code !== 403 || $body !== 'Module not activated') {
            $fail('Inactive gateway must return 403');
        }
    } elseif ($scenario === 'bad_signature') {
        if ($code !== 401 || \WHMCS\Database\Capsule::$schemaCalls !== 0) {
            $fail('Bad signature must return 401 without calling Migrations::ensure()');
        }
    } elseif ($scenario === 'redirect_header' || $scenario === 'valid') {
        if ($code !== 200 || $body !== 'OK' || count($GLOBALS['cb_payments']) !== 1 || \WHMCS\Database\Capsule::$schemaCalls < 1) {
            $fail($scenario . ' webhook must return 200 OK, ensure schema, and record 1 payment');
        }
    } elseif ($scenario === 'db_error_schema' || $scenario === 'db_error_init') {
        if ($code !== 500 || $body !== 'Processing failed' || strpos($body, 'Simulated') !== false) {
            $fail($scenario . ' must return masked 500 Processing failed');
        }
    } else {
        $fail('Unknown scenario: ' . $scenario);
    }

    echo 'OK ' . $scenario . PHP_EOL;
});

require $tempRoot . '/modules/gateways/callback/paymosgateway.php';
