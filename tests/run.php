<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Compile every plugin source file, not just the ones the tests touch: the
// platform loads all of them, so a defect in an untested file must fail HERE.
$_srcRoot = PAYMOS_WHMCS_PLUGIN_DIR;
$_iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $_srcRoot,
    FilesystemIterator::SKIP_DOTS
));
$_lintFiles = array();
$_files = array();
foreach ($_iter as $_f) {
    if (!$_f->isFile() || $_f->getExtension() !== 'php') {
        continue;
    }
    $_rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($_f->getPathname(), strlen($_srcRoot)));
    if (preg_match('!(^|/)(vendor|node_modules|\.github)(/|$)!', $_rel)) {
        continue;
    }
    // Syntax-lint EVERY PHP file in the plugin (including callback/paymosgateway.php and tests).
    $_lintFiles[] = $_f->getPathname();
    // uninstall.php is executed by WordPress alone, guarded by an exit.
    if (preg_match('!(^|/)(tests?)(/|$)!', $_rel)
        || basename($_rel) === 'uninstall.php'
        // The WHMCS callback entry requires WHMCS's own init.php, which exists
        // only inside a running platform; it is syntax-linted above and exercised
        // end-to-end in its own isolated subprocess fixture.
        || $_rel === 'modules/gateways/callback/paymosgateway.php') {
        continue;
    }
    $_files[] = $_f->getPathname();
}
sort($_lintFiles);
sort($_files);

foreach ($_lintFiles as $_lintFile) {
    $_lintOut = array();
    $_lintCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($_lintFile) . ' 2>&1', $_lintOut, $_lintCode);
    if ($_lintCode !== 0) {
        fwrite(STDERR, "PHP lint failed for {$_lintFile}:\n" . implode(PHP_EOL, $_lintOut) . PHP_EOL);
        exit(1);
    }
}
unset($_lintFiles, $_lintFile, $_lintOut, $_lintCode);

// Constants the harness itself pre-defined may be re-defined by the plugin's
// entry file (the platform loads that file FIRST in production). Tolerate
// exactly those collisions; anything else — including a real duplicate between
// two plugin files — still fails the run.
$_predefined = get_defined_constants(true);
$_predefined = isset($_predefined['user']) ? $_predefined['user'] : array();
foreach ($_files as $_file) {
    set_error_handler(static function ($severity, $message, $file, $line) use ($_predefined) {
        if (preg_match('/Constant (\\w+) already defined/', $message, $_m)
            && array_key_exists($_m[1], $_predefined)) {
            return true;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        require_once $_file;
    } finally {
        restore_error_handler();
    }
}
unset($_srcRoot, $_iter, $_files, $_file, $_rel, $_f, $_predefined);
require __DIR__ . '/ConfigTest.php';
require __DIR__ . '/TranslationTest.php';
require __DIR__ . '/GatewayLinkTest.php';
require __DIR__ . '/EventStoreTest.php';
require __DIR__ . '/CallbackProcessorTest.php';
require __DIR__ . '/PaidLateCallbackTest.php';
require __DIR__ . '/CrashRecoveryTest.php';
require __DIR__ . '/ReconcilerTest.php';
require __DIR__ . '/RefundAdapterTest.php';
require __DIR__ . '/RefundWriteGuardTest.php';
require __DIR__ . '/CallbackEntryTest.php';

$count = 0;

foreach (get_defined_functions()['user'] as $function) {
    if (strpos($function, 'test_') !== 0) {
        continue;
    }

    paymos_whmcs_reset_test_state();
    $function();
    paymos_whmcs_reset_test_state();
    $count++;
    echo "PASS {$function}\n";
}

paymos_whmcs_reset_test_state();

echo "OK {$count} tests\n";
