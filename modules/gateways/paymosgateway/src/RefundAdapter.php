<?php

declare(strict_types=1);

namespace PaymosWhmcs;

use Paymos\Client;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\NativeProjectionResult;
use Paymos\Plugin\NativeRefundProjectorInterface;
use Paymos\Plugin\RefundCoordinator;
use Paymos\Plugin\RefundIntent;
use Paymos\Plugin\RefundStates;
use Paymos\Plugin\VerifiedRefund;
use Paymos\Webhook\WebhookEvent;

final class RefundAdapter implements NativeRefundProjectorInterface
{
    public const MAX_INTENTS_PER_RUN = 100;
    private const MAX_SCAN_PAGES = 10;

    /** @var array<int, string> */
    private const PUBLIC_REASONS = array(
        'refund_action_invalid',
        'refund_admin_access_denied',
        'refund_binding_conflict',
        'refund_callback_scope_conflict',
        'refund_callback_scope_missing',
        'refund_candidate_invalid',
        'refund_cash_only_input',
        'refund_commit_unknown',
        'refund_completion_required',
        'refund_denied',
        'refund_durable_token_required',
        'refund_environment_invalid',
        'refund_failed',
        'refund_identity_ambiguous',
        'refund_installation_missing',
        'refund_intent_missing',
        'refund_invoice_scope_conflict',
        'refund_lock_scope_conflict',
        'refund_managed_input_only',
        'refund_mode_unavailable',
        'refund_module_inactive',
        'refund_native_api_unavailable',
        'refund_native_draft_changed',
        'refund_native_marker_ambiguous',
        'refund_native_marker_conflict',
        'refund_native_precision_invalid',
        'refund_native_projection_failed',
        'refund_native_response_unknown',
        'refund_native_status_not_refunded',
        'refund_native_status_unknown',
        'refund_not_eligible',
        'refund_observation_conflict',
        'refund_original_full_paid_required',
        'refund_original_payment_ambiguous',
        'refund_partial_or_changed_payment',
        'refund_payment_busy',
        'refund_payment_has_unresolved_intent',
        'refund_payment_key_invalid',
        'refund_payment_lock_lost',
        'refund_payment_mapping_conflict',
        'refund_payment_mapping_missing',
        'refund_preflight_unavailable',
        'refund_projection_conflict',
        'refund_read_unavailable',
        'refund_reconnect_capability_unavailable',
        'refund_reconnect_required',
        'refund_request_conflict',
        'refund_schema_transaction_conflict',
        'refund_transactional_table_required',
        'refund_unbound_pending',
        'refund_unbound_review',
        'refund_unresolved_over_24h',
    );

    private $store;
    private $params;
    private $clientFactory;
    private $native;
    private $configProvider;
    private $authorize;
    /** @var WhmcsAdapterInterface|null */
    private $whmcs;
    /** @var InvoiceStoreInterface|null */
    private $invoiceStore;
    /** @var array<string, bool> */
    private $recordedDashboardRefunds = array();

    public static function publicReason(\Throwable $error): string
    {
        $reason = trim($error->getMessage());
        if (in_array($reason, self::PUBLIC_REASONS, true)) {
            return $reason;
        }
        return 'refund_internal_error';
    }

    public function __construct(array $params, ?RefundIntentStore $store = null, ?callable $clientFactory = null,
        ?callable $native = null, ?callable $configProvider = null, ?callable $authorize = null,
        ?WhmcsAdapterInterface $whmcs = null, ?InvoiceStoreInterface $invoiceStore = null)
    {
        $this->params = $params;
        $this->store = $store ?: new RefundIntentStore();
        $this->clientFactory = $clientFactory;
        $this->native = $native;
        $this->configProvider = $configProvider ?: static function ($environment) {
            if (!method_exists(CredentialStore::class, 'refundConfig')) {
                throw new \RuntimeException('refund_reconnect_capability_unavailable');
            }
            return CredentialStore::refundConfig($environment);
        };
        $this->authorize = $authorize ?: array(self::class, 'authorizeAdmin');
        $this->whmcs = $whmcs;
        $this->invoiceStore = $invoiceStore;
    }

    public static function authorizeAdmin()
    {
        $adminId = class_exists('WHMCS\\Session') ? \WHMCS\Session::get('adminid') : ($_SESSION['adminid'] ?? null);
        if (!$adminId || !function_exists('checkPermission') || checkPermission('Refund Invoice Payments', true) !== true
            || !function_exists('check_token') || check_token('WHMCS.admin.default') === false) {
            throw new \RuntimeException('refund_admin_access_denied');
        }
    }

    public function submit(array $input): RefundIntent
    {
        call_user_func($this->authorize);
        $paymentKey = isset($input['invoiceid']) && is_scalar($input['invoiceid']) ? (string) $input['invoiceid'] : '';
        $token = isset($input['request_token']) && is_string($input['request_token']) ? $input['request_token'] : '';
        $mode = isset($input['mode']) && is_string($input['mode']) ? $input['mode'] : '';
        if (!preg_match('/^[a-f0-9-]{36}$/D', $token) || !in_array($mode, array('full', 'overpayment'), true)) {
            throw new \RuntimeException('refund_durable_token_required');
        }
        foreach (array('address', 'destination_address', 'network', 'parts', 'crypto_amount') as $field) {
            if (array_key_exists($field, $input)) { throw new \RuntimeException('refund_managed_input_only'); }
        }
        return $this->store->withPaymentLock($paymentKey, function () use ($input, $paymentKey, $token, $mode) {
            $installation = $this->store->installationId();
            $existing = $this->store->findByRequestToken($installation, $token);
            if ($existing !== null) {
                if ($existing->paymentKey() !== $paymentKey || $existing->mode() !== $mode) { throw new \RuntimeException('refund_request_conflict'); }
                $this->assertRequest($input, $existing->fullDraft());
                $intent = $existing;
            } else {
                $snapshot = $this->native('snapshot', array('invoiceid' => (int) $paymentKey));
                $this->assertOriginalPaid($snapshot);
                $draft = $mode === RefundStates::FULL ? $this->draft($snapshot) : null;
                $this->assertRequest($input, $draft);
                $mapping = $snapshot['mapping'];
                $intent = new RefundIntent(array('operation_id' => RefundIntentStore::uuid(), 'request_token' => $token,
                    'installation_id' => $installation, 'platform' => 'whmcs', 'native_payment_key' => $paymentKey,
                    'invoice_id' => $mapping['paymos_invoice_id'], 'project_id' => $mapping['project_id'],
                    'environment' => $mapping['environment'], 'mode' => $mode, 'full_draft' => $draft));
                $reason = $this->preflight($intent);
                if ($reason !== null) {
                    throw new \RuntimeException(
                        $reason === NativeRefundProjectorInterface::PREFLIGHT_RETRY
                            ? 'refund_preflight_unavailable'
                            : $reason
                    );
                }
                $intent = $this->store->createIntent($intent);
            }
            $this->coordinator($intent)->submit($intent->operationId());
            $this->store->assertOwned();
            $this->reconcile($intent->operationId());
            return $this->store->getIntent($intent->operationId());
        });
    }

    public function nativeRefund(array $params): array
    {
        $lang = Translation::adminLanguageParams();
        try {
            $input = array('invoiceid' => $params['invoiceid'] ?? '', 'mode' => RefundStates::FULL,
                'request_token' => $params['request_token'] ?? ($_POST['paymos_refund_token'] ?? ''),
                'amount' => $params['amount'] ?? '', 'currency' => $params['currency'] ?? '', 'transid' => $params['transid'] ?? '');
            $intent = $this->submit($input);
            if (in_array($intent->cashState(), array(RefundStates::FAILED, RefundStates::CANCELLED, RefundStates::REVIEW), true)) {
                return array('status' => 'error', 'rawdata' => array(
                    'message' => Translation::text('refund_native_failed', $lang),
                    'reason' => $intent->toArray()['review_reason'],
                    'operation_id' => $intent->operationId(),
                    'cash_state' => $intent->cashState(),
                    'projection_state' => $intent->projectionState(),
                ));
            }
            // WHMCS would book another amountout after a gateway success.
            return array('status' => 'error', 'rawdata' => array(
                'message' => Translation::text('refund_native_in_progress', $lang),
                'operation_id' => $intent->operationId(),
                'cash_state' => $intent->cashState(),
                'projection_state' => $intent->projectionState(),
            ));
        } catch (\Throwable $error) {
            $reason = $error->getMessage();
            $message = Translation::text('refund_failed', $lang);
            if ($reason === 'refund_reconnect_required') {
                $message .= ' ' . Translation::text('refund_reconnect_hint', $lang);
            }
            return array('status' => 'error', 'rawdata' => array('message' => $message, 'reason' => $reason));
        }
    }

    public function preflight(RefundIntent $intent): ?string
    {
        try {
            $snapshot = $this->native('snapshot', array('invoiceid' => (int) $intent->paymentKey()));
            $this->assertMapping($snapshot, $intent);
            $this->assertOriginalPaid($snapshot);
            if ($intent->mode() === RefundStates::FULL && $this->draft($snapshot) !== $intent->fullDraft()) {
                throw new \RuntimeException('refund_native_draft_changed');
            }
            $config = call_user_func($this->configProvider, $intent->environment());
            if (!isset($config['capabilities'], $config['refund_contract_version'])
                || !is_array($config['capabilities']) || !in_array('invoice_refunds_v1', $config['capabilities'], true)
                || $config['refund_contract_version'] !== 1) {
                throw new \RuntimeException('refund_reconnect_required');
            }
            // refunds_enabled in Connect is a historical snapshot; fresh summary/create owns enablement.
            try {
                $invoice = $this->client($intent->environment())->invoices()->get($intent->invoiceId());
            } catch (\Paymos\Exception\ApiException $error) {
                if ($error->statusCode() === 429 || $error->statusCode() >= 500) {
                    return NativeRefundProjectorInterface::PREFLIGHT_RETRY;
                }
                return $error->errorCode() !== '' ? $error->errorCode() : $error->getMessage();
            } catch (\RuntimeException $error) {
                return NativeRefundProjectorInterface::PREFLIGHT_RETRY;
            }
            $this->store->assertOwned();
            $this->assertInvoice($invoice, $snapshot, $intent);
            $summary = $this->invoiceSummary($invoice, $intent);
            $field = $intent->mode() === RefundStates::FULL ? 'can_refund_full' : 'can_refund_overpayment';
            $amount = $intent->mode() === RefundStates::FULL ? 'full_refund_amount' : 'overpayment_refund_amount';
            if (($summary[$field] ?? false) !== true) {
                throw new \RuntimeException('refund_mode_unavailable');
            }
            if (array_key_exists('refund_summary', $invoice)) {
                if (!isset($summary[$amount]) || !is_string($summary[$amount])
                    || !preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $summary[$amount])
                    || AmountGuard::normalizeDecimal($summary[$amount]) === '0') {
                    throw new \RuntimeException('refund_mode_unavailable');
                }
            }
            return null;
        } catch (\Throwable $error) {
            return $error->getMessage();
        }
    }

    private function invoiceSummary(array $invoice, RefundIntent $intent): array
    {
        if (array_key_exists('refund_summary', $invoice)) {
            return is_array($invoice['refund_summary']) ? $invoice['refund_summary'] : array();
        }
        $status = isset($invoice['status']) && is_string($invoice['status']) ? $invoice['status'] : '';
        $payment = isset($invoice['payment']) && is_array($invoice['payment']) ? $invoice['payment'] : array();
        $completedOverpayment = false;
        foreach ($this->store->forPayment($intent->paymentKey()) as $prior) {
            if ($prior->invoiceId() === $intent->invoiceId()
                && $prior->mode() === RefundStates::OVERPAYMENT
                && $prior->cashState() === RefundStates::COMPLETED) {
                $completedOverpayment = true;
                break;
            }
        }
        return array(
            'can_refund_full' => in_array($status, array('paid', 'paid_over'), true),
            'can_refund_overpayment' => $status === 'paid_over' && !$completedOverpayment,
            // Gross does not establish the remaining cash after earlier refunds.
            'full_refund_amount' => null,
            'overpayment_refund_amount' => null,
            'refund_asset' => isset($payment['currency'], $payment['network'])
                ? array('currency' => $payment['currency'], 'network' => $payment['network'])
                : null,
        );
    }

    public function inspect(string $operationId): NativeProjectionResult
    {
        $intent = $this->store->getIntent($operationId);
        $snapshot = $this->native('snapshot', array('invoiceid' => (int) $intent->paymentKey()));
        try { $this->assertMapping($snapshot, $intent); } catch (\RuntimeException $error) {
            return $this->ambiguous($intent, $error->getMessage());
        }
        if ($intent->mode() === RefundStates::OVERPAYMENT) {
            $projection = $intent->toArray()['projection'];
            return $projection === null ? new NativeProjectionResult(NativeProjectionResult::ABSENT, $intent->mode())
                : NativeProjectionResult::fromStorage($projection);
        }
        $rows = $intent->withdrawalId() === null ? array()
            : $this->native('marker', array('transid' => 'paymos_refund_' . $intent->withdrawalId()));
        if (count($rows) > 1) { return $this->ambiguous($intent, 'refund_native_marker_ambiguous'); }
        if (!$rows) {
            try {
                $this->assertOriginalPaid($snapshot);
                if ($this->draft($snapshot) !== $intent->fullDraft()) { throw new \RuntimeException('refund_native_draft_changed'); }
            } catch (\RuntimeException $error) { return $this->ambiguous($intent, $error->getMessage()); }
            return new NativeProjectionResult(NativeProjectionResult::ABSENT, $intent->mode());
        }
        $row = $rows[0];
        $draft = $intent->fullDraft();
        $accountCount = count($snapshot['accounts']);
        if ((string) $row['invoiceid'] !== $intent->paymentKey() || (string) $row['userid'] !== $draft['client_id']
            || $row['gateway'] !== 'paymosgateway' || !AmountGuard::amountsEqual((string) $row['amountin'], '0')
            || !AmountGuard::amountsEqual((string) $row['amountout'], $draft['amount_decimal'])
            || strtoupper(trim((string) $snapshot['currency'])) !== strtoupper(trim((string) $draft['currency']))
            || (string) $snapshot['invoice']['userid'] !== $draft['client_id']
            || !AmountGuard::amountsEqual((string) $snapshot['invoice']['total'], $draft['amount_decimal'])
            || !AmountGuard::amountsEqual((string) $snapshot['invoice']['credit'], '0')
            || ($accountCount !== 2 && $accountCount !== 3)
            || !in_array($snapshot['invoice']['status'], array('Paid', 'Unpaid', 'Refunded'), true)
            || count(array_filter($snapshot['accounts'], static function ($account) use ($row) {
                return (string) $account['id'] === (string) $row['id'] && $account === $row;
            })) !== 1
            || !$this->hasOriginalTransaction($snapshot, $draft)) {
            return $this->ambiguous($intent, 'refund_native_marker_conflict');
        }
        if ($accountCount === 3) {
            $extra = array();
            foreach ($snapshot['accounts'] as $account) {
                $accountId = (string) ($account['id'] ?? '');
                if ($accountId === (string) $row['id'] || $accountId === $draft['original_transaction_id']) {
                    continue;
                }
                $extra[] = $account;
            }
            if (count($extra) !== 1 || !$this->isWhmcsCreditNoteAdjustment($extra[0], $draft, $intent->paymentKey())) {
                return $this->ambiguous($intent, 'refund_native_marker_conflict');
            }
            if (($snapshot['invoice']['status'] ?? '') !== 'Refunded') {
                return $this->ambiguous($intent, 'refund_native_status_not_refunded');
            }
        }
        return new NativeProjectionResult(NativeProjectionResult::EXACT_MATCH, RefundStates::FULL,
            (string) $row['id'], $draft['amount_minor'], $draft['currency']);
    }

    public function applyCompleted(RefundIntent $intent, VerifiedRefund $refund): NativeProjectionResult
    {
        $this->store->assertOwned();
        if ($refund->status() !== 'completed' || $refund->withdrawalId() !== $intent->withdrawalId()
            || $refund->invoiceId() !== $intent->invoiceId() || $refund->mode() !== $intent->mode()) {
            return $this->ambiguous($intent, 'refund_completion_required');
        }
        $inspection = $this->inspect($intent->operationId());
        if ($inspection->kind() !== NativeProjectionResult::ABSENT) { return $inspection; }
        if ($intent->mode() === RefundStates::OVERPAYMENT) {
            return new NativeProjectionResult(NativeProjectionResult::EXACT_MATCH, RefundStates::OVERPAYMENT,
                'paymos_overpayment_' . $intent->operationId(), null, null,
                $refund->principalDecimal(), $refund->currency() . '/' . $refund->network());
        }
        $draft = $intent->fullDraft();
        $useNativeRefund = $this->canUseNativeRefundInvoicePayment();
        $expectedRefundFees = $useNativeRefund ? $this->expectedRefundFees($intent, $draft) : '0';
        $this->store->outsideTransaction(function () use ($intent, $draft, $useNativeRefund, $expectedRefundFees) {
            if ($useNativeRefund) {
                $this->native('RefundInvoicePayment', array(
                    'invoiceid' => (int) $intent->paymentKey(),
                    'userid' => (int) $draft['client_id'],
                    'paymentmethod' => 'paymosgateway',
                    'transid' => 'paymos_refund_' . $intent->withdrawalId(),
                    'original_transaction_id' => (int) $draft['original_transaction_id'],
                    'amountin' => '0',
                    'amountout' => $draft['amount_decimal'],
                    'fees' => $expectedRefundFees,
                ));
                return;
            }
            $this->native('AddTransaction', array('invoiceid' => (int) $intent->paymentKey(), 'userid' => (int) $draft['client_id'],
                'paymentmethod' => 'paymosgateway', 'transid' => 'paymos_refund_' . $intent->withdrawalId(),
                'amountout' => $draft['amount_decimal'], 'amountin' => '0', 'fees' => '0', 'credit' => false,
                'allowduplicatetransid' => false, 'description' => 'Full refund through Paymos'));
        });
        // A success response alone cannot prove a native row was committed.
        $result = $this->inspect($intent->operationId());
        if ($useNativeRefund && $result->kind() === NativeProjectionResult::EXACT_MATCH) {
            $snapshot = $this->native('snapshot', array('invoiceid' => (int) $intent->paymentKey()));
            if (($snapshot['invoice']['status'] ?? '') !== 'Refunded') {
                return $this->ambiguous($intent, 'refund_native_status_not_refunded');
            }
        }
        return $result;
    }

    public function reconcile(string $operationId): string
    {
        $intent = $this->store->getIntent($operationId);
        return $this->store->withPaymentLock($intent->paymentKey(), function () use ($operationId) {
            $intent = $this->store->getIntent($operationId);
            $action = $this->coordinator($intent)->reconcile($operationId);
            $this->store->assertOwned();
            $intent = $this->store->getIntent($operationId);
            if ($intent->mode() === RefundStates::FULL && $intent->cashState() === RefundStates::COMPLETED
                && $intent->projectionState() === RefundStates::PROJECTION_APPLIED) {
                $this->finishNative($intent);
            }
            return $action;
        });
    }

    private function finishNative(RefundIntent $intent)
    {
        if ($this->inspect($intent->operationId())->kind() !== NativeProjectionResult::EXACT_MATCH) {
            $this->store->recordState($intent->operationId(), RefundStates::REVIEW, RefundStates::NATIVE_REVIEW, 'refund_native_marker_conflict');
            return;
        }
        $snapshot = $this->native('snapshot', array('invoiceid' => (int) $intent->paymentKey()));
        if ($snapshot['invoice']['status'] !== 'Refunded') {
            try {
                $this->store->outsideTransaction(function () use ($intent) {
                    $response = $this->native('UpdateInvoice', array('invoiceid' => (int) $intent->paymentKey(), 'status' => 'Refunded'));
                    if (($response['result'] ?? '') !== 'success') { throw new \RuntimeException('refund_native_status_unknown'); }
                });
            } catch (\Throwable $error) {
                $this->store->recordState($intent->operationId(), RefundStates::REVIEW, RefundStates::NATIVE_REVIEW, 'native_projection_unknown');
                throw new \RuntimeException('refund_native_status_unknown', 0, $error);
            }
        }
        // Customer confirmation is disabled until its native template/copy is supplied.
        if ($this->store->claimEffect($intent->operationId(), 'confirmation', 1)->kind() === 'claimed') {
            $this->store->recordEffectOutcome($intent->operationId(), 'confirmation', 1, RefundStates::EFFECT_SKIPPED);
        }
    }

    public function callback(WebhookEvent $event, string $environment): void
    {
        $wire = $event->toArray()['data'] ?? array();
        if (($wire['type'] ?? '') !== 'refund' || !isset($wire['withdrawal_id'], $wire['invoice_id'], $wire['project_id'], $wire['is_test'])) {
            throw new \RuntimeException('refund_callback_scope_missing');
        }
        $intent = is_string($wire['withdrawal_id']) ? $this->store->findByWithdrawalId($wire['withdrawal_id']) : null;
        if ($intent === null && isset($wire['external_order_id']) && is_string($wire['external_order_id'])) {
            $intent = $this->store->findByExternalId($wire['external_order_id']);
        }
        if ($intent === null) {
            $this->handleDashboardRefundCallback($event, $wire, $environment);
            return;
        }
        if ($intent->environment() !== $environment || !EnvironmentGuard::matchesIsTest($wire['is_test'], $environment)
            || $wire['invoice_id'] !== $intent->invoiceId() || $wire['project_id'] !== $intent->projectId()
            || (isset($wire['mode']) && $wire['mode'] !== $intent->mode())
            || (isset($wire['refund_mode']) && $wire['refund_mode'] !== $intent->mode())
            || ($intent->withdrawalId() !== null && $intent->withdrawalId() !== $wire['withdrawal_id'])) {
            throw new \RuntimeException('refund_callback_scope_conflict');
        }
        // Binding and money come exclusively from the coordinator's signed GETs.
        $this->reconcile($intent->operationId());
    }

    /**
     * D8-08: Refunds initiated directly in Paymos Dashboard have no local
     * RefundIntent. Verify strict environment/ID/project scope, record one
     * idempotent audit note without moving money, and return cleanly so the
     * webhook commits with HTTP 200 OK.
     *
     * @param array<string, mixed> $wire
     */
    private function handleDashboardRefundCallback(WebhookEvent $event, array $wire, string $environment): void
    {
        $normalizedEnv = EnvironmentGuard::normalize($environment);
        if ($normalizedEnv === ''
            || !EnvironmentGuard::matchesIsTest($wire['is_test'], $normalizedEnv)
            || !self::isValidIdentifier($wire['withdrawal_id'])
            || !self::isValidIdentifier($wire['invoice_id'])
            || !self::isValidIdentifier($wire['project_id'])) {
            throw new \RuntimeException('refund_callback_scope_conflict');
        }

        $withdrawalId = (string) $wire['withdrawal_id'];
        $invoiceId = (string) $wire['invoice_id'];
        $projectId = (string) $wire['project_id'];

        $configuredProjectId = $this->configuredProjectIdForDashboardRefund($normalizedEnv);
        if ($configuredProjectId !== '' && $configuredProjectId !== $projectId) {
            throw new \RuntimeException('refund_callback_scope_conflict');
        }

        $invoiceRow = $this->findLocalInvoiceRowForDashboardRefund($invoiceId, $normalizedEnv, $projectId, $wire);
        $whmcsInvoiceId = null;
        if ($invoiceRow !== null && isset($invoiceRow['whmcs_invoice_id']) && (int) $invoiceRow['whmcs_invoice_id'] > 0) {
            $candidateId = (int) $invoiceRow['whmcs_invoice_id'];
            $latest = $this->invoiceStore !== null ? $this->invoiceStore->findByWhmcsInvoiceId($candidateId) : null;
            if ($latest === null || EnvironmentGuard::normalize($latest['environment'] ?? '') === $normalizedEnv) {
                $whmcsInvoiceId = $candidateId;
            }
        }

        $auditKey = $normalizedEnv . ':' . $projectId . ':' . $withdrawalId;
        if (isset($this->recordedDashboardRefunds[$auditKey])) {
            return;
        }

        $marker = '[paymos-dashboard-refund:' . $withdrawalId . ']';
        $gatewayName = $this->gatewayName();
        $auditStatus = $whmcsInvoiceId !== null
            ? 'Paymos Dashboard refund recorded for WHMCS invoice #' . $whmcsInvoiceId
                . ' (Paymos invoice ' . $invoiceId . ', ' . $normalizedEnv . '; manual review if needed) ' . $marker
            : 'Paymos Dashboard refund recorded (Paymos invoice ' . $invoiceId . ', ' . $normalizedEnv
                . '; no local refund intent) ' . $marker;

        if ($this->hasGatewayAuditNote($gatewayName, $auditStatus)) {
            $this->recordedDashboardRefunds[$auditKey] = true;
            return;
        }

        $auditData = array(
            'event_id' => $event->id(),
            'event_type' => $event->type(),
            'withdrawal_id' => $withdrawalId,
            'invoice_id' => $invoiceId,
            'project_id' => $projectId,
            'environment' => $normalizedEnv,
            'whmcs_invoice_id' => $whmcsInvoiceId,
            'status' => isset($wire['status']) && is_scalar($wire['status']) ? (string) $wire['status'] : '',
            'marker' => $marker,
        );

        if ($this->whmcs !== null) {
            $this->whmcs->logTransaction($gatewayName, $auditData, $auditStatus);
        } elseif (function_exists('logTransaction')) {
            logTransaction($gatewayName, $auditData, $auditStatus);
        }
        $this->recordedDashboardRefunds[$auditKey] = true;
    }

    /**
     * @param mixed $value
     */
    private static function isValidIdentifier($value): bool
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $value) === 1;
    }

    private function configuredProjectIdForDashboardRefund(string $environment): string
    {
        try {
            $refundCfg = call_user_func($this->configProvider, $environment);
            if (is_array($refundCfg) && isset($refundCfg['project_id']) && is_string($refundCfg['project_id'])) {
                $trimmed = trim($refundCfg['project_id']);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        } catch (\Throwable $error) {
            // Fall through to gateway config lookup.
        }

        try {
            $projectId = trim((string) Config::fromParamsForAnyEnvironment($this->params)->projectIdForEnvironment($environment));
            if ($projectId !== '') {
                return $projectId;
            }
        } catch (\Throwable $error) {
            // No configured project id available in this context.
        }

        return '';
    }

    private function gatewayName(): string
    {
        if (isset($this->params['paymentmethod']) && is_scalar($this->params['paymentmethod'])) {
            $trimmed = trim((string) $this->params['paymentmethod']);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }
        return 'paymosgateway';
    }

    private function hasGatewayAuditNote(string $gatewayName, string $auditStatus): bool
    {
        if (!class_exists('\\WHMCS\\Database\\Capsule')) {
            return false;
        }
        try {
            $row = \WHMCS\Database\Capsule::table('tblgatewaylog')
                ->where('gateway', $gatewayName)
                ->where('result', $auditStatus)
                ->first();
            return $row !== null;
        } catch (\Throwable $error) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function invoiceRowMatchesDashboardRefund(array $row, string $invoiceId, string $environment, string $projectId): bool
    {
        return (string) ($row['paymos_invoice_id'] ?? '') === $invoiceId
            && EnvironmentGuard::normalize($row['environment'] ?? '') === $environment
            && (string) ($row['project_id'] ?? '') === $projectId;
    }

    /**
     * @param array<string, mixed> $wire
     * @return array<string, mixed>|null
     */
    private function findLocalInvoiceRowForDashboardRefund(string $invoiceId, string $environment, string $projectId, array $wire): ?array
    {
        if ($this->invoiceStore === null) {
            return null;
        }

        if (isset($wire['external_order_id']) && is_string($wire['external_order_id']) && $wire['external_order_id'] !== '') {
            $candidate = $this->invoiceStore->findByExternalOrderId($wire['external_order_id']);
            if (is_array($candidate) && $this->invoiceRowMatchesDashboardRefund($candidate, $invoiceId, $environment, $projectId)) {
                return $candidate;
            }
        }

        if ($this->invoiceStore instanceof InMemoryInvoiceStore) {
            $prop = new \ReflectionProperty(InMemoryInvoiceStore::class, 'rowsByExternalOrderId');
            if (\PHP_VERSION_ID < 80100) {
                $prop->setAccessible(true);
            }
            $rows = $prop->getValue($this->invoiceStore);
            if (is_array($rows)) {
                $values = array_values($rows);
                for ($i = count($values) - 1; $i >= 0; $i--) {
                    if (is_array($values[$i]) && $this->invoiceRowMatchesDashboardRefund($values[$i], $invoiceId, $environment, $projectId)) {
                        return $values[$i];
                    }
                }
            }
            return null;
        }

        if ($this->invoiceStore instanceof InvoiceStore && class_exists('\\WHMCS\\Database\\Capsule')) {
            try {
                $query = \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
                    ->where('paymos_invoice_id', $invoiceId)
                    ->where('environment', $environment)
                    ->where('project_id', $projectId)
                    ->orderBy('id', 'desc');
                if (method_exists($query, 'useWritePdo')) {
                    $query->useWritePdo();
                }
                $row = $query->first();
                if (is_array($row)) {
                    return $row;
                }
                if (is_object($row)) {
                    return get_object_vars($row);
                }
            } catch (\Throwable $error) {
                return null;
            }
        }

        return null;
    }

    public function run(?int $now = null, int $budget = self::MAX_INTENTS_PER_RUN): int
    {
        $now = $now === null ? time() : $now;
        $budget = max(1, $budget);
        $at = new \DateTimeImmutable('@' . $now);

        $active = array();
        $historical = array();
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->store->listDue($at, 100, $cursor);
            $items = $page->items();
            foreach ($items as $intent) {
                $isActive = !in_array($intent->cashState(), array(
                    RefundStates::COMPLETED,
                    RefundStates::FAILED,
                    RefundStates::CANCELLED,
                    RefundStates::REVIEW,
                ), true) || ($intent->cashState() === RefundStates::COMPLETED
                    && $intent->projectionState() !== RefundStates::PROJECTION_APPLIED);
                if ($isActive) {
                    $active[] = $intent;
                } else {
                    $historical[] = $intent;
                }
            }
            $cursor = $page->nextCursor();
            $pages++;
        } while ($cursor !== null && $pages < self::MAX_SCAN_PAGES && count($active) < $budget);

        $batch = array_slice(array_merge($active, $historical), 0, $budget);
        $count = 0;
        foreach ($batch as $intent) {
            try {
                if (in_array($intent->cashState(), array(RefundStates::FAILED, RefundStates::CANCELLED), true)
                    && $intent->projectionState() !== RefundStates::NATIVE_REVIEW) {
                    // Legacy terminal failed/cancelled rows only need next_check retired in finally.
                    continue;
                }
                if ($intent->cashState() === RefundStates::NOT_SUBMITTED && $intent->projectionState() !== RefundStates::NATIVE_REVIEW) {
                    $this->store->withPaymentLock($intent->paymentKey(), function () use ($intent) {
                        $this->coordinator($intent)->submit($intent->operationId());
                    });
                }
                $this->reconcile($intent->operationId());
                $count++;
            } catch (\Throwable $error) {
                if (function_exists('logTransaction')) { logTransaction('paymosgateway', array('operation_id' => $intent->operationId(), 'reason' => $error->getMessage()), 'Refund check failed (retrying later)'); }
            } finally {
                try {
                    $this->store->withPaymentLock($intent->paymentKey(), function () use ($intent, $now) { $this->store->defer($intent->operationId(), $now); });
                } catch (\Throwable $error) {
                    if (function_exists('logTransaction')) { logTransaction('paymosgateway', array('operation_id' => $intent->operationId(), 'reason' => $error->getMessage()), 'Refund check not rescheduled (checked again on next cron run)'); }
                }
            }
        }
        return $count;
    }

    public function panel(int $invoiceId, string $csrfToken = ''): string
    {
        call_user_func($this->authorize);
        $lang = Translation::adminLanguageParams();
        $title = htmlspecialchars(Translation::text('refund_panel_title', $lang), ENT_QUOTES, 'UTF-8');
        $html = '<div id="paymos-refunds"><strong>' . $title . '</strong>';
        $tokens = array('full' => RefundIntentStore::uuid(), 'overpayment' => RefundIntentStore::uuid());
        $hasCompletedFull = false;
        $hasCompletedOver = false;
        $labels = array(
            htmlspecialchars(Translation::text('refund_label_operation', $lang), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars(Translation::text('refund_label_type', $lang), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars(Translation::text('refund_label_cash_status', $lang), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars(Translation::text('refund_label_whmcs_record', $lang), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars(Translation::text('refund_label_review_reason', $lang), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars(Translation::text('refund_label_amount', $lang), ENT_QUOTES, 'UTF-8'),
        );
        foreach ($this->store->forPaymentIfInstalled((string) $invoiceId) as $intent) {
            if ($this->store->blocksNewIntent($intent)) {
                $tokens[$intent->mode()] = $intent->toArray()['request_token'];
            }
            $observation = $intent->observation();
            // A full refund whose cash completed, or whose WHMCS record went
            // to review, is not offered again: the invoice can still read
            // Paid while the WHMCS write awaits manual review.
            if ($intent->mode() === RefundStates::FULL && ($intent->cashState() === RefundStates::COMPLETED
                || ($observation !== null && $observation->status() === 'completed')
                || $intent->projectionState() === RefundStates::NATIVE_REVIEW)) {
                $hasCompletedFull = true;
            }
            if ($intent->mode() === RefundStates::OVERPAYMENT && $intent->cashState() === RefundStates::COMPLETED) {
                $hasCompletedOver = true;
            }
            $values = array($intent->operationId(), $intent->mode(), $intent->cashState(), $intent->projectionState(),
                $intent->toArray()['review_reason'], $observation === null ? '' : $observation->principalDecimal() . ' ' . $observation->currency() . '/' . $observation->network());
            foreach ($values as $i => $value) {
                $html .= '<p>' . $labels[$i] . ': <code>' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '</code></p>';
            }
        }
        $snapshot = null;
        try {
            $snapshot = $this->nativeCall('snapshot', array('invoiceid' => $invoiceId));
        } catch (\Throwable $error) {
            $snapshot = null;
        }
        $visibleModes = array();
        if (is_array($snapshot) && (($snapshot['invoice']['status'] ?? '') === 'Paid') && !$hasCompletedFull) {
            $visibleModes[] = RefundStates::FULL;
            if (!$hasCompletedOver && (($snapshot['mapping']['status'] ?? '') === 'paid_over')) {
                $visibleModes[] = RefundStates::OVERPAYMENT;
            }
        }
        foreach ($visibleModes as $mode) {
            $labelText = $mode === RefundStates::FULL
                ? Translation::text('refund_button_full', $lang)
                : Translation::text('refund_button_overpayment', $lang);
            $label = htmlspecialchars($labelText, ENT_QUOTES, 'UTF-8');
            $escapedMode = htmlspecialchars((string) $mode, ENT_QUOTES, 'UTF-8');
            $escapedToken = htmlspecialchars((string) $tokens[$mode], ENT_QUOTES, 'UTF-8');
            $html .= '<button type="button" class="btn btn-default paymos-refund" data-mode="' . $escapedMode . '" data-token="' . $escapedToken . '">' . $label . '</button>';
        }
        $csrfToken = trim($csrfToken);
        if ($csrfToken === '' && function_exists('generate_token')) {
            $generated = generate_token('plain');
            if (is_scalar($generated)) {
                $csrfToken = trim((string) $generated);
            }
        }
        $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
        $fallbackError = json_encode(Translation::text('refund_failed', $lang), $jsonFlags);
        if ($fallbackError === false) {
            $fallbackError = '"Refund request failed."';
        }
        $encodedToken = json_encode($csrfToken, $jsonFlags);
        if ($encodedToken === false) {
            $encodedToken = '""';
        }
        return $html . '</div><script>jQuery(function($){var fallback=' . $fallbackError . ',injectedToken=' . $encodedToken . ';'
            . '$(".paymos-refund").on("click",function(){var b=$(this);b.prop("disabled",true);'
            . '$("#paymos-refunds .paymos-refund-error").remove();'
            . 'var csrfToken=$("form[method=post] input[name=token],form[method=POST] input[name=token],input[name=token]").first().val()||injectedToken;'
            . '$.post(location.href,{paymos_refund_action:b.data("mode"),request_token:b.data("token"),invoiceid:' . $invoiceId . ',token:csrfToken}'
            . ').done(function(){location.reload();}).fail(function(xhr){'
            . 'var data=xhr&&xhr.responseJSON?xhr.responseJSON:null;'
            . 'if(!data&&xhr&&xhr.responseText){try{data=JSON.parse(xhr.responseText);}catch(e){data=null;}}'
            . 'var msg=data&&data.message?String(data.message):fallback;'
            . 'if(data&&data.reason){msg+=" ("+String(data.reason)+")";}'
            . '$(\'<div class="alert alert-danger paymos-refund-error"></div>\').text(msg).appendTo("#paymos-refunds");'
            . 'b.prop("disabled",false);});});});</script>';
    }

    private function assertRequest(array $input, ?array $draft)
    {
        if ($draft === null) {
            if (isset($input['amount']) || isset($input['currency']) || isset($input['transid'])) { throw new \RuntimeException('refund_cash_only_input'); }
            return;
        }
        foreach (array('amount' => 'amount_decimal', 'currency' => 'currency', 'transid' => 'original_transid') as $inputKey => $draftKey) {
            if (!array_key_exists($inputKey, $input)) {
                continue;
            }
            $value = $input[$inputKey];
            if ($inputKey === 'amount') {
                if (is_int($value)) {
                    $normalized = (string) $value;
                } elseif (is_float($value)) {
                    if (!is_finite($value)) {
                        throw new \RuntimeException('refund_partial_or_changed_payment');
                    }
                    $normalized = rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');
                    if ($normalized === '' || $normalized === '-0') {
                        $normalized = '0';
                    }
                } elseif (is_string($value)) {
                    $normalized = $value;
                } else {
                    throw new \RuntimeException('refund_partial_or_changed_payment');
                }
                if (!AmountGuard::amountsEqual($normalized, $draft[$draftKey])) {
                    throw new \RuntimeException('refund_partial_or_changed_payment');
                }
                continue;
            }
            if ($inputKey === 'currency') {
                if (!is_string($value) || strtoupper(trim($value)) !== strtoupper(trim((string) $draft[$draftKey]))) {
                    throw new \RuntimeException('refund_partial_or_changed_payment');
                }
                continue;
            }
            if (!is_string($value) || $value !== $draft[$draftKey]) {
                throw new \RuntimeException('refund_partial_or_changed_payment');
            }
        }
    }

    private function assertMapping(array $snapshot, RefundIntent $intent)
    {
        $mapping = $snapshot['mapping'] ?? array();
        $config = call_user_func($this->configProvider, $intent->environment());
        if (($snapshot['invoice']['paymentmethod'] ?? '') !== 'paymosgateway'
            || (string) ($snapshot['invoice']['id'] ?? '') !== $intent->paymentKey()
            || ($mapping['paymos_invoice_id'] ?? '') !== $intent->invoiceId()
            || ($mapping['project_id'] ?? '') !== $intent->projectId() || ($config['project_id'] ?? '') !== $intent->projectId()
            || ($mapping['environment'] ?? '') !== $intent->environment() || empty($mapping['external_order_id'])) {
            throw new \RuntimeException('refund_payment_mapping_conflict');
        }
    }

    private function assertOriginalPaid(array $snapshot)
    {
        $invoice = $snapshot['invoice'] ?? array();
        $mapping = $snapshot['mapping'] ?? array();
        $accounts = $snapshot['accounts'] ?? array();
        if (($invoice['status'] ?? '') !== 'Paid' || ($invoice['paymentmethod'] ?? '') !== 'paymosgateway'
            || !isset($invoice['total'], $invoice['credit'], $snapshot['currency'], $mapping['amount'], $mapping['currency'])
            || !AmountGuard::amountsEqual((string) $invoice['credit'], '0') || count($accounts) !== 1
            || !in_array($mapping['status'] ?? '', array('paid', 'paid_over'), true)
            || !AmountGuard::amountsEqual((string) $invoice['total'], (string) $mapping['amount'])
            || strtoupper(trim((string) $snapshot['currency'])) !== strtoupper(trim((string) $mapping['currency']))) {
            throw new \RuntimeException('refund_original_full_paid_required');
        }
        $draft = $this->draft($snapshot);
        if (!$this->hasOriginalTransaction($snapshot, $draft)) { throw new \RuntimeException('refund_original_payment_ambiguous'); }
    }

    private function hasOriginalTransaction(array $snapshot, array $draft): bool
    {
        $matches = 0;
        foreach ($snapshot['accounts'] as $row) {
            if ((string) $row['id'] === $draft['original_transaction_id'] && $row['transid'] === $draft['original_transid']
                && $row['gateway'] === 'paymosgateway' && (string) $row['invoiceid'] === (string) $snapshot['invoice']['id']
                && (string) $row['userid'] === $draft['client_id'] && strpos($row['transid'], 'paymos_' . $snapshot['mapping']['paymos_invoice_id'] . '_') === 0
                && AmountGuard::amountsEqual((string) $row['amountin'], $draft['amount_decimal'])
                && AmountGuard::amountsEqual((string) $row['amountout'], '0')) { $matches++; }
        }
        return $matches === 1;
    }

    private function draft(array $snapshot): array
    {
        $total = AmountGuard::normalizeDecimal((string) $snapshot['invoice']['total']);
        if ($total === null || $total === '0' || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $total)
            || empty($snapshot['invoice']['userid']) || empty($snapshot['accounts'][0]['transid'])) { throw new \RuntimeException('refund_native_precision_invalid'); }
        $parts = explode('.', $total, 2);
        $minor = ltrim($parts[0] . str_pad($parts[1] ?? '', 2, '0'), '0');
        $row = $snapshot['accounts'][0];
        return array('amount_decimal' => $total, 'amount_minor' => $minor, 'currency' => strtoupper(trim((string) $snapshot['currency'])),
            'client_id' => (string) $snapshot['invoice']['userid'], 'original_transaction_id' => (string) $row['id'],
            'original_transid' => $row['transid'], 'send_email' => false);
    }

    private function assertInvoice(array $invoice, array $snapshot, RefundIntent $intent)
    {
        $orderCurrency = strtoupper(trim((string) ($invoice['order']['currency'] ?? '')));
        $mappingCurrency = strtoupper(trim((string) ($snapshot['mapping']['currency'] ?? '')));
        if (($invoice['invoice_id'] ?? '') !== $intent->invoiceId() || ($invoice['project_id'] ?? '') !== $intent->projectId()
            || ($invoice['is_test'] ?? null) !== ($intent->environment() === 'sandbox')
            || ($invoice['order']['external_id'] ?? '') !== $snapshot['mapping']['external_order_id']
            || !AmountGuard::amountsEqual($invoice['order']['amount'] ?? '', $snapshot['mapping']['amount'])
            || $orderCurrency === '' || $orderCurrency !== $mappingCurrency) {
            throw new \RuntimeException('refund_invoice_scope_conflict');
        }
    }

    private function ambiguous(RefundIntent $intent, string $reason): NativeProjectionResult
    {
        return new NativeProjectionResult(NativeProjectionResult::AMBIGUOUS, $intent->mode(), null, null, null, null, null, $reason);
    }

    private function coordinator(RefundIntent $intent): RefundCoordinator
    {
        return new RefundCoordinator($this->client($intent->environment()), $this->store, $this);
    }

    private function client(string $environment): Client
    {
        if ($this->clientFactory !== null) { return call_user_func($this->clientFactory, $environment); }
        return new Client(Config::fromParams(array_merge($this->params, array('mode' => $environment)))->clientConfigForEnvironment($environment));
    }

    private function isWhmcsCreditNoteAdjustment(array $account, array $draft, string $paymentKey): bool
    {
        return (string) ($account['type'] ?? '') === 'invoice_billing_adjustment_credit'
            && (int) ($account['billingnoteid'] ?? 0) > 0
            && (string) ($account['gateway'] ?? '') === ''
            && (string) ($account['transid'] ?? '') === ''
            && (string) ($account['invoiceid'] ?? '') === $paymentKey
            && (string) ($account['userid'] ?? '') === $draft['client_id']
            && AmountGuard::amountsEqual((string) ($account['amountin'] ?? '0'), $draft['amount_decimal'])
            && AmountGuard::amountsEqual((string) ($account['amountout'] ?? '0'), '0')
            && AmountGuard::amountsEqual((string) ($account['fees'] ?? '0'), '0');
    }

    private function expectedRefundFees(RefundIntent $intent, array $draft): string
    {
        $snapshot = $this->native('snapshot', array('invoiceid' => (int) $intent->paymentKey()));
        foreach ($snapshot['accounts'] ?? array() as $account) {
            if ((string) ($account['id'] ?? '') !== $draft['original_transaction_id']) {
                continue;
            }
            $normalized = AmountGuard::normalizeDecimal((string) ($account['fees'] ?? '0'));
            if ($normalized === null || $normalized === '0') {
                return '0';
            }
            return $normalized[0] === '-' ? substr($normalized, 1) : '-' . $normalized;
        }
        return '0';
    }

    private function canUseNativeRefundInvoicePayment(): bool
    {
        if ($this->native !== null) {
            return false;
        }
        if (!function_exists('refundInvoicePayment') || !function_exists('getCCVariables')) {
            $root = defined('ROOTDIR') ? rtrim((string) ROOTDIR, '/\\') : dirname(__DIR__, 4);
            foreach (array(
                '/includes/gatewayfunctions.php',
                '/includes/clientfunctions.php',
                '/includes/ccfunctions.php',
                '/includes/invoicefunctions.php',
            ) as $relative) {
                $path = $root . $relative;
                if (is_file($path)) {
                    require_once $path;
                }
            }
        }
        return function_exists('refundInvoicePayment');
    }

    private function native(string $command, array $input): array
    {
        $this->store->assertOwned();
        if (in_array($command, array('AddTransaction', 'UpdateInvoice', 'RefundInvoicePayment'), true)) {
            return RefundWriteGuard::withProjection($command, $input, function () use ($command, $input) {
                return $this->nativeCall($command, $input);
            });
        }
        return $this->nativeCall($command, $input);
    }

    private function nativeCall(string $command, array $input): array
    {
        if ($this->native !== null) { return call_user_func($this->native, $command, $input); }
        if ($command === 'snapshot') {
            $id = $input['invoiceid'];
            $invoices = $this->store->rows('SELECT i.*, c.code AS currency FROM tblinvoices i
                JOIN tblclients u ON u.id = i.userid JOIN tblcurrencies c ON c.id = u.currency WHERE i.id = ?', array($id));
            $mappings = $this->store->rows('SELECT * FROM mod_paymos_invoices WHERE whmcs_invoice_id = ? ORDER BY id DESC', array($id));
            if (!$invoices || !$mappings) { throw new \RuntimeException('refund_payment_mapping_missing'); }
            $accounts = $this->store->rows('SELECT * FROM tblaccounts WHERE invoiceid = ? ORDER BY id', array($id));
            $selected = $this->selectPaidMapping($mappings, $accounts);
            return array(
                'invoice' => $invoices[0],
                'currency' => strtoupper(trim((string) ($invoices[0]['currency'] ?? ''))),
                'mapping' => $selected,
                'accounts' => $accounts,
            );
        }
        if ($command === 'marker') { return $this->store->rows('SELECT * FROM tblaccounts WHERE transid = ?', array($input['transid'])); }
        if ($command === 'RefundInvoicePayment') {
            if (!function_exists('refundInvoicePayment')) {
                throw new \RuntimeException('refund_native_api_unavailable');
            }
            $result = refundInvoicePayment(
                (int) $input['original_transaction_id'],
                (string) $input['amountout'],
                false,
                false,
                false,
                (string) $input['transid'],
                false
            );
            if (!in_array($result, array('manual', 'success'), true)) {
                throw new \RuntimeException('refund_native_projection_failed');
            }
            return array('result' => 'success', 'status' => $result);
        }
        if (!function_exists('localAPI')) { throw new \RuntimeException('refund_native_api_unavailable'); }
        $response = localAPI($command, $input);
        if (!is_array($response)) { throw new \RuntimeException('refund_native_response_unknown'); }
        return $response;
    }

    /**
     * Prefer the mapping row whose paymos_invoice_id matches the paid tblaccounts
     * transaction, then any paid/paid_over row, instead of blindly selecting a
     * newer creating/create_failed attempt row.
     *
     * @param array<int, array<string, mixed>> $mappings
     * @param array<int, array<string, mixed>> $accounts
     * @return array<string, mixed>
     */
    private function selectPaidMapping(array $mappings, array $accounts): array
    {
        $paidTransIds = array();
        foreach ($accounts as $account) {
            if ((string) ($account['gateway'] ?? '') !== 'paymosgateway') {
                continue;
            }
            $amountIn = AmountGuard::normalizeDecimal((string) ($account['amountin'] ?? '0'));
            $transId = isset($account['transid']) && is_string($account['transid']) ? $account['transid'] : '';
            if ($amountIn !== null && $amountIn !== '0' && $amountIn[0] !== '-' && $transId !== '') {
                $paidTransIds[] = $transId;
            }
        }

        if (count($paidTransIds) > 0) {
            $fallbackTxMatch = null;
            foreach ($mappings as $row) {
                $paymosId = isset($row['paymos_invoice_id']) ? (string) $row['paymos_invoice_id'] : '';
                if ($paymosId === '' || strpos($paymosId, 'pending:') === 0) {
                    continue;
                }
                $prefix = 'paymos_' . $paymosId . '_';
                foreach ($paidTransIds as $transId) {
                    if (strpos($transId, $prefix) === 0) {
                        if (in_array((string) ($row['status'] ?? ''), array('paid', 'paid_over'), true)) {
                            return $row;
                        }
                        if ($fallbackTxMatch === null) {
                            $fallbackTxMatch = $row;
                        }
                    }
                }
            }
            if ($fallbackTxMatch !== null) {
                return $fallbackTxMatch;
            }
        }

        foreach ($mappings as $row) {
            if (in_array((string) ($row['status'] ?? ''), array('paid', 'paid_over'), true)) {
                return $row;
            }
        }

        return $mappings[0];
    }
}
