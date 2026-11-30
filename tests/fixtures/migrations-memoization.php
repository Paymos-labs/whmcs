<?php

declare(strict_types=1);

// Bugs #20 & #27: Migrations::ensure() memoizes per process, fast-paths via
// tblconfiguration schema version marker, and logs ALTER failures without
// poisoning the schema version so the next call retries.

namespace WHMCS\Database {
    final class Capsule
    {
        public static $config = array();
        public static $schemaCalls = 0;
        public static $hasOwnerToken = false;
        public static $failOwnerTokenAlter = false;

        public static function schema()
        {
            self::$schemaCalls++;
            return new class {
                public function hasTable($table) { return true; }
                public function hasColumn($table, $col)
                {
                    if ($table === 'mod_paymos_events' && $col === 'owner_token') {
                        return Capsule::$hasOwnerToken;
                    }
                    return true;
                }
                public function table($table, callable $fn)
                {
                    if ($table === 'mod_paymos_events' && Capsule::$failOwnerTokenAlter) {
                        throw new \RuntimeException('ALTER TABLE denied by MySQL privilege');
                    }
                    Capsule::$hasOwnerToken = true;
                }
            };
        }

        public static function table($name)
        {
            return new class($name) {
                private $setting;
                public function where($col, $val) { $this->setting = $val; return $this; }
                public function value($col) { return Capsule::$config[$this->setting] ?? null; }
                public function updateOrInsert(array $where, array $values)
                {
                    Capsule::$config[$where['setting']] = $values['value'];
                    return true;
                }
            };
        }
    }
}

namespace {
    $pluginRoot = dirname(__DIR__, 2);
    require_once $pluginRoot . '/modules/gateways/paymosgateway/src/Autoloader.php';
    \PaymosWhmcs\Autoloader::register();

    $GLOBALS['mig_logs'] = array();
    function logTransaction($gateway, $data, $status)
    {
        $GLOBALS['mig_logs'][] = array('gateway' => $gateway, 'data' => $data, 'status' => $status);
    }

    // 1. ALTER failure is logged and does NOT write schema version or memoize ensured.
    \WHMCS\Database\Capsule::$failOwnerTokenAlter = true;
    \PaymosWhmcs\Migrations::ensure();
    if (count($GLOBALS['mig_logs']) !== 1
        || strpos($GLOBALS['mig_logs'][0]['status'], 'owner_token') === false
        || isset(\WHMCS\Database\Capsule::$config[\PaymosWhmcs\Migrations::SCHEMA_VERSION_SETTING])) {
        fwrite(STDERR, "ALTER failure must log warning and avoid marking schema version.\n");
        exit(1);
    }

    // 2. Retry after privilege restored succeeds, writes schema version, and memoizes.
    \WHMCS\Database\Capsule::$failOwnerTokenAlter = false;
    \PaymosWhmcs\Migrations::ensure();
    $callsAfterSuccess = \WHMCS\Database\Capsule::$schemaCalls;
    if (!\WHMCS\Database\Capsule::$hasOwnerToken
        || (\WHMCS\Database\Capsule::$config[\PaymosWhmcs\Migrations::SCHEMA_VERSION_SETTING] ?? '') !== \PaymosWhmcs\Migrations::SCHEMA_VERSION) {
        fwrite(STDERR, "Successful migration must complete ALTER and record schema version.\n");
        exit(1);
    }

    // Second call in same process is memoized (0 additional schema calls).
    \PaymosWhmcs\Migrations::ensure();
    if (\WHMCS\Database\Capsule::$schemaCalls !== $callsAfterSuccess) {
        fwrite(STDERR, "Migrations::ensure() must memoize per process.\n");
        exit(1);
    }

    // 3. New process (after resetForTests) fast-paths via tblconfiguration schema version (0 schema calls).
    \PaymosWhmcs\Migrations::resetForTests();
    \PaymosWhmcs\Migrations::ensure();
    if (\WHMCS\Database\Capsule::$schemaCalls !== $callsAfterSuccess) {
        fwrite(STDERR, "Migrations::ensure() must fast-path via tblconfiguration schema version.\n");
        exit(1);
    }

    echo "OK migrations-memoization\n";
}
