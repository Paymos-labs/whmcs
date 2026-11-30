<?php

declare(strict_types=1);

use PaymosWhmcs\CallbackProcessor;

function whmcs_run_fixture($fixture, $arg = null)
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/' . $fixture);
    if ($arg !== null) {
        $cmd .= ' ' . escapeshellarg((string) $arg);
    }
    $output = array();
    $status = 0;
    exec($cmd . ' 2>&1', $output, $status);
    $joined = implode(PHP_EOL, $output);
    assertSameValue(0, $status, $fixture . ($arg !== null ? ' ' . $arg : '') . ' failed: ' . $joined);
    return $joined;
}

function test_whmcs_callback_entry_enforces_post_active_signature_redirect_fallback_and_500_masking()
{
    foreach (array('non_post', 'inactive', 'bad_signature', 'redirect_header', 'valid', 'db_error_schema', 'db_error_init') as $scenario) {
        $out = whmcs_run_fixture('callback-entry.php', $scenario);
        assertContainsValue('OK ' . $scenario, $out, 'callback entry scenario ' . $scenario . ' must pass.');
    }
}

function test_whmcs_callback_extract_signature_header_supports_server_redirect_and_case_insensitive_headers()
{
    assertSameValue(
        't=1,v1=aaa',
        CallbackProcessor::extractSignatureHeader(
            array('HTTP_X_WEBHOOK_SIGNATURE' => ' t=1,v1=aaa ', 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE' => 't=2,v1=bbb'),
            array('x-webhook-signature' => 't=3,v1=ccc')
        ),
        'HTTP_X_WEBHOOK_SIGNATURE takes precedence.'
    );
    assertSameValue(
        't=2,v1=bbb',
        CallbackProcessor::extractSignatureHeader(
            array('HTTP_X_WEBHOOK_SIGNATURE' => '   ', 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE' => 't=2,v1=bbb'),
            array('x-webhook-signature' => 't=3,v1=ccc')
        ),
        'Blank HTTP_X_WEBHOOK_SIGNATURE falls back to REDIRECT_HTTP_X_WEBHOOK_SIGNATURE.'
    );
    assertSameValue(
        't=3,v1=ccc',
        CallbackProcessor::extractSignatureHeader(
            array(),
            array('x-webhook-signature' => ' t=3,v1=ccc ')
        ),
        'Case-insensitive headers array provides final fallback.'
    );
    assertSameValue('', CallbackProcessor::extractSignatureHeader(array(), array()), 'Missing header returns empty string.');
}

function test_whmcs_partial_uninstall_hooks_never_wsod()
{
    $out = whmcs_run_fixture('partial-uninstall.php');
    assertContainsValue('OK partial-uninstall', $out, 'hooks must return silently when module directory is absent.');
}

function test_whmcs_reconcile_hook_loads_helpers_isolates_errors_and_persists_last_run_after_success()
{
    $out = whmcs_run_fixture('reconcile-hook.php');
    assertContainsValue('OK reconcile-hook', $out, 'reconcile hook must load helpers, isolate errors, and mark ran after success.');
}

function test_whmcs_refund_action_http_requires_adminarea_403_and_masks_internal_errors()
{
    foreach (array('no_adminarea', 'denied', 'invalid_action', 'internal_error') as $scenario) {
        $out = whmcs_run_fixture('refund-action-http.php', $scenario);
        assertContainsValue('OK ' . $scenario, $out, 'refund HTTP action scenario ' . $scenario . ' must pass.');
    }
}

function test_whmcs_connect_hook_requires_adminarea_post_active_gateway_and_case_insensitive_url_match()
{
    foreach (array('no_adminarea', 'non_post', 'inactive_gateway', 'normalize_only') as $scenario) {
        $out = whmcs_run_fixture('connect-hardening.php', $scenario);
        assertContainsValue('OK ' . $scenario, $out, 'connect hardening scenario ' . $scenario . ' must pass.');
    }
}

function test_whmcs_migrations_memoizes_fast_paths_and_logs_alter_failures()
{
    $out = whmcs_run_fixture('migrations-memoization.php');
    assertContainsValue('OK migrations-memoization', $out, 'Migrations::ensure() must memoize, fast-path, and log ALTER errors.');
}
