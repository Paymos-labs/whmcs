<?php

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$paymosAutoloader = dirname(__DIR__, 2) . '/modules/gateways/paymosgateway/src/Autoloader.php';
if (!is_file($paymosAutoloader)) {
    return;
}
require_once $paymosAutoloader;
\PaymosWhmcs\Autoloader::register();
\PaymosWhmcs\RefundWriteGuard::register();

function paymosgateway_load_gateway_functions()
{
    if (function_exists('getGatewayVariables')) {
        return;
    }
    $root = defined('ROOTDIR') ? rtrim((string) ROOTDIR, '/\\') : dirname(__DIR__, 2);
    $path = $root . '/includes/gatewayfunctions.php';
    if (is_file($path)) {
        require_once $path;
    }
}

function paymosgateway_refund_action(array $input)
{
    \PaymosWhmcs\RefundAdapter::authorizeAdmin();
    $mode = $input['paymos_refund_action'] ?? '';
    if (!is_string($mode) || !in_array($mode, array('full', 'overpayment'), true)) {
        throw new \RuntimeException('refund_action_invalid');
    }
    paymosgateway_load_gateway_functions();
    $params = function_exists('getGatewayVariables') ? getGatewayVariables('paymosgateway') : array();
    if (!is_array($params) || empty($params['type'])) {
        throw new \RuntimeException('refund_module_inactive');
    }
    \PaymosWhmcs\Migrations::ensure();
    $store = new \PaymosWhmcs\RefundIntentStore();
    $store->install();
    $input['mode'] = $mode;
    $intent = (new \PaymosWhmcs\RefundAdapter($params, $store))->submit($input);
    return array('operation_id' => $intent->operationId(), 'cash_state' => $intent->cashState(),
        'projection_state' => $intent->projectionState());
}

if (defined('ADMINAREA') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['paymos_refund_action'])) {
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    try {
        echo json_encode(paymosgateway_refund_action($_POST));
    } catch (\Throwable $error) {
        $reason = \PaymosWhmcs\RefundAdapter::publicReason($error);
        if ($reason === 'refund_admin_access_denied') {
            http_response_code(403);
        } elseif ($reason === 'refund_internal_error') {
            http_response_code(500);
            if (function_exists('logTransaction')) {
                try {
                    logTransaction('paymosgateway', array('error' => $error->getMessage()), 'Refund action internal error');
                } catch (\Throwable $logError) {
                    // Never break JSON error response on logging failure.
                }
            }
        } else {
            http_response_code(409);
        }
        $lang = \PaymosWhmcs\Translation::adminLanguageParams();
        $message = \PaymosWhmcs\Translation::text('refund_failed', $lang);
        if ($reason === 'refund_reconnect_required') {
            $message .= ' ' . \PaymosWhmcs\Translation::text('refund_reconnect_hint', $lang);
        }
        echo json_encode(array('message' => $message, 'reason' => $reason));
    }
    exit;
}

if (function_exists('add_hook')) {
    add_hook('AdminInvoicesControlsOutput', 1, static function ($vars) {
        if (($vars['paymentmethod'] ?? '') !== 'paymosgateway' || empty($vars['invoiceid'])) {
            return '';
        }
        $authorize = static function () {
            $adminId = class_exists('WHMCS\Session') ? \WHMCS\Session::get('adminid') : ($_SESSION['adminid'] ?? null);
            if (!$adminId || !function_exists('checkPermission') || checkPermission('Refund Invoice Payments', true) !== true) {
                throw new \RuntimeException('refund_admin_access_denied');
            }
        };
        try {
            $authorize();
            paymosgateway_load_gateway_functions();
            $params = function_exists('getGatewayVariables') ? getGatewayVariables('paymosgateway') : array();
            if (!is_array($params) || empty($params['type'])) {
                return '';
            }
            $csrfToken = '';
            if (is_array($vars)) {
                if (isset($vars['csrfToken']) && is_scalar($vars['csrfToken']) && trim((string) $vars['csrfToken']) !== '') {
                    $csrfToken = trim((string) $vars['csrfToken']);
                } elseif (isset($vars['token']) && is_scalar($vars['token']) && trim((string) $vars['token']) !== '') {
                    $csrfToken = trim((string) $vars['token']);
                }
            }
            if ($csrfToken === '' && function_exists('generate_token')) {
                $generatedToken = generate_token('plain');
                if (is_scalar($generatedToken)) {
                    $csrfToken = trim((string) $generatedToken);
                }
            }
            $store = new \PaymosWhmcs\RefundIntentStore();
            $html = (new \PaymosWhmcs\RefundAdapter($params, $store, null, null, null, $authorize))->panel((int) $vars['invoiceid'], $csrfToken);
            // The native gateway refund POST form needs the same durable full token.
            return $html . '<script>jQuery(function($){var token=$("#paymos-refunds .paymos-refund[data-mode=full]").attr("data-token");'
                . 'if(!token)return;'
                . 'function isRefundForm(form){var f=$(form);if((f.attr("method")||"").toLowerCase()!=="post")return false;'
                . 'var action=(f.attr("action")||"").toLowerCase();'
                . 'return action.indexOf("refund")!==-1||f.find("select[name=transid],input[name=transid],select[name=refundtype],input[name=refundtype],input[name=sub][value=refund]").length>0;}'
                . 'function bind(form){if(!isRefundForm(form))return;var input=$(form).find("input[name=paymos_refund_token]");'
                . 'if(!input.length)input=$("<input>",{type:"hidden",name:"paymos_refund_token"}).appendTo(form);input.val(token);}'
                . '$("form").each(function(){bind(this);});$(document).on("submit","form",function(){bind(this);});});</script>';
        } catch (\Throwable $error) {
            return '';
        }
    });
}
