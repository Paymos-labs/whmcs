<?php

declare(strict_types=1);

namespace PaymosWhmcs;

use Paymos\Plugin\AmountGuard;

final class RefundWriteGuard
{
    private static $registered = array();
    private static $projection;
    private static $payments = array();

    /** @var bool|null */
    private static $hasInvoicesTable = null;

    /** @var bool|null */
    private static $enforcementActive = null;

    public static function resetCacheForTests()
    {
        self::$hasInvoicesTable = null;
        self::$enforcementActive = null;
    }

    public static function register()
    {
        $guard = new self();
        $models = array(
            'WHMCS\\Billing\\Invoice' => 'invoiceSaving',
            'WHMCS\\Billing\\Payment\\Transaction' => 'transactionSaving',
            'WHMCS\\Billing\\Transaction' => 'transactionSaving',
            'WHMCS\\Order\\Order' => 'orderSaving',
        );
        foreach ($models as $model => $method) {
            if (isset(self::$registered[$model]) || !class_exists($model) || !is_callable(array($model, 'saving'))) {
                continue;
            }
            $model::saving(array($guard, $method));
            if ($method !== 'orderSaving') {
                $model::deleting(array($guard, $method === 'invoiceSaving' ? 'invoiceDeleting' : 'transactionDeleting'));
            }
            self::$registered[$model] = true;
        }
    }

    public static function withProjection(string $command, array $input, callable $action)
    {
        if (self::$projection !== null || !in_array($command, array('AddTransaction', 'UpdateInvoice', 'RefundInvoicePayment'), true)) {
            self::deny();
        }
        // The grant stays in this PHP call; request parameters cannot supply it.
        self::$projection = array('command' => $command, 'input' => $input, 'transaction_used' => false);
        try {
            return $action();
        } finally {
            self::$projection = null;
        }
    }

    public static function withPayment($invoiceId, callable $action)
    {
        $key = (string) $invoiceId;
        $previous = self::$payments[$key] ?? 0;
        self::$payments[$key] = $previous + 1;
        try {
            return $action();
        } finally {
            if ($previous) { self::$payments[$key] = $previous; } else { unset(self::$payments[$key]); }
        }
    }

    public function invoiceSaving($model)
    {
        if (!$this->isEnforcementActive()) { return; }
        $id = $model->getOriginal('id');
        if (!$id || !$this->isPaymosInvoice($id, true)) { return; }
        $attributes = $model->getAttributes();
        foreach (array('paymentmethod', 'credit') as $field) {
            if ($this->changed($model, $field, $attributes)) { self::deny(); }
        }
        if (!$this->changed($model, 'status', $attributes)) { return; }
        if (isset(self::$payments[(string) $id]) && $attributes['status'] === 'Paid'
            && $model->getOriginal('status') !== 'Refunded') { return; }
        $grant = self::$projection;
        if ($grant !== null && (string) ($grant['input']['invoiceid'] ?? '') === (string) $id) {
            if ($grant['command'] === 'UpdateInvoice' && $attributes['status'] === 'Refunded'
                && ($grant['input']['status'] ?? '') === 'Refunded') { return; }
            // WHMCS may recalculate the balance after the outgoing transaction.
            if ($grant['command'] === 'AddTransaction' && in_array($attributes['status'], array('Paid', 'Unpaid'), true)) { return; }
            if ($grant['command'] === 'RefundInvoicePayment' && in_array($attributes['status'], array('Paid', 'Unpaid', 'Refunded'), true)) { return; }
        }
        self::deny();
    }

    public function transactionSaving($model)
    {
        if (!$this->isEnforcementActive()) { return; }
        $attributes = $model->getAttributes();
        $originalInvoice = $model->getOriginal('invoiceid');
        if ($model->getOriginal('id') && $originalInvoice && $this->isPaymosInvoice($originalInvoice, false)) {
            foreach (array('invoiceid', 'userid', 'gateway', 'transid', 'amountin', 'amountout', 'fees') as $field) {
                if ($this->changed($model, $field, $attributes)) { self::deny(); }
            }
            return;
        }
        $invoiceId = $attributes['invoiceid'] ?? null;
        if (!$invoiceId || !$this->isPaymosInvoice($invoiceId, false)) { return; }
        $rawOut = isset($attributes['amountout']) && is_scalar($attributes['amountout']) ? trim((string) $attributes['amountout']) : '';
        $out = $rawOut === '' ? '0' : AmountGuard::normalizeDecimal($rawOut);
        $rawIn = isset($attributes['amountin']) && is_scalar($attributes['amountin']) ? trim((string) $attributes['amountin']) : '';
        $in = $rawIn === '' ? '0' : AmountGuard::normalizeDecimal($rawIn);
        if ($out === '0' && $in !== null && $in[0] !== '-') { return; }
        $grant = self::$projection;
        if (!$model->getOriginal('id') && $grant !== null
            && in_array($grant['command'], array('AddTransaction', 'RefundInvoicePayment'), true)
            && !$grant['transaction_used'] && $this->matchesProjection($attributes, $grant['input'], $grant['command'])) {
            self::$projection['transaction_used'] = true;
            return;
        }
        self::deny();
    }

    public function orderSaving($model)
    {
        if (!$this->isEnforcementActive()) { return; }
        $attributes = $model->getAttributes();
        if (($attributes['status'] ?? '') !== 'Cancelled' || !$this->changed($model, 'status', $attributes)) { return; }
        foreach (array($model->getOriginal('invoiceid'), $attributes['invoiceid'] ?? null) as $id) {
            if ($id && $this->isPaymosInvoice($id, true)) { self::deny(); }
        }
    }

    public function invoiceDeleting($model)
    {
        if (!$this->isEnforcementActive()) { return; }
        if ($this->isPaymosInvoice($model->getOriginal('id'), true)) { self::deny(); }
    }

    public function transactionDeleting($model)
    {
        if (!$this->isEnforcementActive()) { return; }
        if ($this->isPaymosInvoice($model->getOriginal('invoiceid'), false)) { self::deny(); }
    }

    private function isEnforcementActive(): bool
    {
        if (self::$enforcementActive !== null) {
            return self::$enforcementActive;
        }

        if (function_exists('getGatewayVariables')) {
            try {
                $params = getGatewayVariables('paymosgateway');
                if (is_array($params)) {
                    if (!empty($params['type'])) {
                        self::$enforcementActive = true;
                        return true;
                    }
                    self::$enforcementActive = $this->hasOpenRefundIntents();
                    return self::$enforcementActive;
                }
            } catch (\Throwable $e) {
                // Fall through to table check when gateway lookup is unavailable.
            }
        }

        if (!class_exists('\\WHMCS\\Database\\Capsule')) {
            return false;
        }

        try {
            if (method_exists('\\WHMCS\\Database\\Capsule', 'schema')
                && \WHMCS\Database\Capsule::schema()->hasTable('tblpaymentgateways')) {
                $row = \WHMCS\Database\Capsule::table('tblpaymentgateways')
                    ->where('gateway', 'paymosgateway')
                    ->where('setting', 'type')
                    ->first();
                if ($row !== null && isset($row->value) && trim((string) $row->value) !== '') {
                    self::$enforcementActive = true;
                    return true;
                }
                self::$enforcementActive = $this->hasOpenRefundIntents();
                return self::$enforcementActive;
            }
        } catch (\Throwable $e) {
            // Fall through when tblpaymentgateways cannot be inspected.
        }

        // Minimal test harnesses without tblpaymentgateways/getGatewayVariables stay enforced.
        self::$enforcementActive = true;
        return true;
    }

    private function hasOpenRefundIntents(): bool
    {
        if (!class_exists('\\WHMCS\\Database\\Capsule') || !method_exists('\\WHMCS\\Database\\Capsule', 'schema')) {
            return false;
        }
        try {
            if (!\WHMCS\Database\Capsule::schema()->hasTable(RefundIntentStore::TABLE)) {
                return false;
            }
            $query = \WHMCS\Database\Capsule::table(RefundIntentStore::TABLE);
            $rows = array();
            if (is_object($query) && method_exists($query, 'get')) {
                $rows = $query->get();
            } elseif (is_object($query) && method_exists($query, 'first')) {
                $single = $query->first();
                if ($single !== null) {
                    $rows = array($single);
                }
            }
            foreach ($rows as $row) {
                $payload = is_array($row) ? ($row['payload'] ?? null) : (isset($row->payload) ? $row->payload : null);
                if (!is_string($payload)) {
                    return true;
                }
                $data = json_decode($payload, true);
                if (!is_array($data)) {
                    return true;
                }
                $cashState = isset($data['cash_state']) ? (string) $data['cash_state'] : '';
                $projectionState = isset($data['projection_state']) ? (string) $data['projection_state'] : '';
                if ($projectionState === 'native_review'
                    || !in_array($cashState, array('completed', 'failed', 'cancelled'), true)
                    || ($cashState === 'completed' && $projectionState !== 'applied')) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    private function hasInvoicesTable(): bool
    {
        if (self::$hasInvoicesTable !== null) {
            return self::$hasInvoicesTable;
        }
        if (!class_exists('\\WHMCS\\Database\\Capsule') || !method_exists('\\WHMCS\\Database\\Capsule', 'schema')) {
            self::$hasInvoicesTable = false;
            return false;
        }
        self::$hasInvoicesTable = (bool) \WHMCS\Database\Capsule::schema()->hasTable(Migrations::INVOICES_TABLE);
        return self::$hasInvoicesTable;
    }

    private function isPaymosInvoice($id, bool $paidOnly): bool
    {
        if (!$id) { return false; }
        $invoice = \WHMCS\Database\Capsule::table('tblinvoices')->where('id', (int) $id)->first();
        if ($invoice === null) { return false; }
        $invoice = (array) $invoice;
        $isPaidOrRefunded = in_array($invoice['status'] ?? '', array('Paid', 'Refunded'), true);
        if (($invoice['paymentmethod'] ?? '') === 'paymosgateway' && (!$paidOnly || $isPaidOrRefunded)) {
            return true;
        }
        // Payment evidence survives a gateway change on the invoice.
        $paymosTx = \WHMCS\Database\Capsule::table('tblaccounts')->where('invoiceid', (int) $id)
            ->where('gateway', 'paymosgateway')->where('amountin', '>', 0)->first();
        if ($paymosTx !== null) {
            if (!$paidOnly || $isPaidOrRefunded) {
                return true;
            }
            // On an Unpaid invoice, a partial Paymos payment must never block another
            // gateway from settling the remaining balance (Unpaid -> Paid). Only guard
            // when a full Paymos payment already covers the invoice total.
            $total = AmountGuard::normalizeDecimal((string) ($invoice['total'] ?? ''));
            $txIn = AmountGuard::normalizeDecimal((string) ($paymosTx->amountin ?? ''));
            if (($invoice['paymentmethod'] ?? '') === 'paymosgateway'
                && $total !== null && $txIn !== null
                && AmountGuard::amountsEqual($txIn, $total)) {
                return true;
            }
        }
        if ($paidOnly && !$isPaidOrRefunded) {
            return false;
        }
        if (!$this->hasInvoicesTable()) { return false; }
        foreach (array('paid', 'paid_over') as $status) {
            if (\WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)->where('whmcs_invoice_id', (int) $id)
                ->where('status', $status)->first() !== null) { return true; }
        }
        return false;
    }

    private function matchesProjection(array $attributes, array $input, string $command = 'AddTransaction'): bool
    {
        foreach (array('invoiceid' => 'invoiceid', 'userid' => 'userid', 'gateway' => 'paymentmethod', 'transid' => 'transid') as $field => $key) {
            if (!isset($attributes[$field], $input[$key]) || (string) $attributes[$field] !== (string) $input[$key]) { return false; }
        }
        foreach (array('amountin', 'amountout') as $field) {
            $actual = isset($attributes[$field]) && is_scalar($attributes[$field]) && trim((string) $attributes[$field]) !== ''
                ? (string) $attributes[$field] : '0';
            $expected = isset($input[$field]) && is_scalar($input[$field]) && trim((string) $input[$field]) !== ''
                ? (string) $input[$field] : '0';
            if (!AmountGuard::amountsEqual($actual, $expected)) { return false; }
        }
        $actualFees = isset($attributes['fees']) && is_scalar($attributes['fees']) && trim((string) $attributes['fees']) !== ''
            ? (string) $attributes['fees'] : '0';
        $expectedFees = isset($input['fees']) && is_scalar($input['fees']) && trim((string) $input['fees']) !== ''
            ? (string) $input['fees'] : '0';
        if ($command === 'RefundInvoicePayment') {
            return AmountGuard::amountsEqual($actualFees, $expectedFees) || AmountGuard::amountsEqual($actualFees, '0');
        }
        return AmountGuard::amountsEqual($actualFees, $expectedFees);
    }

    private function changed($model, string $field, array $attributes): bool
    {
        if (!array_key_exists($field, $attributes)) { return false; }
        $original = $model->getOriginal($field);
        if (in_array($field, array('total', 'credit', 'amountin', 'amountout', 'fees'), true)
            && $original !== null && AmountGuard::amountsEqual((string) $original, (string) $attributes[$field])) { return false; }
        return (string) $original !== (string) $attributes[$field];
    }

    private static function deny()
    {
        throw new \RuntimeException('refund_partial_or_changed_payment');
    }
}
