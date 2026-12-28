<?php

declare(strict_types=1);

namespace PaymosWhmcs;

use Paymos\Client;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\StatusMapper;

final class Reconciler
{
    /** @var InvoiceStoreInterface */
    private $store;

    /** @var WhmcsAdapterInterface */
    private $whmcs;

    /** @var callable|null */
    private $clientFactory;

    public function __construct(InvoiceStoreInterface $store, WhmcsAdapterInterface $whmcs, ?callable $clientFactory = null)
    {
        $this->store = $store;
        $this->whmcs = $whmcs;
        $this->clientFactory = $clientFactory;
    }

    /**
     * @param array<string, mixed> $gatewayParams
     */
    public function run(array $gatewayParams, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $count = 0;
        $activeMode = $this->activeMode($gatewayParams);
        $gatewayName = $this->gatewayName($gatewayParams);

        foreach ($this->store->findUnpaidRecent(50, $now - 86400) as $row) {
            if (GatewayLink::isPendingIntent($row)) {
                // A create intent has no Paymos invoice id to read yet; the next
                // render of the WHMCS invoice replays and binds it.
                continue;
            }
            $rowEnvironment = isset($row['environment']) && is_scalar($row['environment']) ? (string) $row['environment'] : '';
            if (!EnvironmentGuard::isSettlementAllowed($rowEnvironment, $activeMode)) {
                $invoiceId = isset($row['paymos_invoice_id']) && is_scalar($row['paymos_invoice_id'])
                    ? (string) $row['paymos_invoice_id']
                    : '';
                $this->whmcs->logTransaction(
                    $gatewayName,
                    array(
                        'reason' => 'environment_mismatch',
                        'paymos_invoice_id' => $invoiceId,
                        'attempt_environment' => EnvironmentGuard::normalize($rowEnvironment),
                        'active_environment' => EnvironmentGuard::normalize($activeMode),
                        'row' => $row,
                    ),
                    'Reconcile: Manual review (environment_mismatch): ' . EnvironmentGuard::mismatchNote(
                        $invoiceId,
                        $rowEnvironment,
                        $activeMode
                    )
                );
                continue;
            }
            try {
                $invoice = $this->client($rowEnvironment, $gatewayParams)->invoices()->get((string) $row['paymos_invoice_id']);
                if (!$this->snapshotMatches($row, $invoice, $activeMode)) {
                    $this->whmcs->logTransaction($gatewayName, array('invoice' => $invoice), 'Snapshot mismatch');
                    continue;
                }
                $hasPaidLate = !empty($invoice['paid_late_at']) && empty($row['paid_late_noted']);
                if (!$hasPaidLate && StatusMapper::invoiceAction('', $this->field($invoice, array('status'))) === StatusMapper::ACTION_IGNORE) {
                    continue;
                }

                $applied = (new CallbackProcessor($this->whmcs, $this->store, new InMemoryEventStore(), $this->clientFactory))
                    ->applyTrustedInvoice($invoice, $row, $gatewayParams, $now);
                if ($applied) {
                    $count++;
                }
            } catch (\Throwable $e) {
                // \Throwable, not \Exception: a TypeError on one malformed row must
                // not end the AfterCronJob hook for every row (and hook) after it.
                $this->whmcs->logTransaction($gatewayName, array('error' => $e->getMessage(), 'row' => $row), 'Reconcile error');
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $invoice
     */
    private function snapshotMatches(array $row, array $invoice, ?string $activeMode = null)
    {
        $environment = isset($row['environment']) && is_scalar($row['environment']) ? (string) $row['environment'] : '';
        $isTest = array_key_exists('is_test', $invoice) ? $invoice['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($isTest, $environment)) {
            return false;
        }
        if ($activeMode !== null && !EnvironmentGuard::isSettlementAllowed($environment, $activeMode)) {
            return false;
        }

        return $this->matches(isset($row['paymos_invoice_id']) ? (string) $row['paymos_invoice_id'] : '', $this->field($invoice, array('invoice_id')))
            && $this->matches(isset($row['project_id']) ? (string) $row['project_id'] : '', $this->field($invoice, array('project_id')))
            && $this->matches(isset($row['external_order_id']) ? (string) $row['external_order_id'] : '', $this->field($invoice, array('order', 'external_id')))
            && $this->amountMatches(isset($row['amount']) ? (string) $row['amount'] : '', $this->field($invoice, array('order', 'amount')))
            && $this->matches(strtoupper(isset($row['currency']) ? (string) $row['currency'] : ''), strtoupper($this->field($invoice, array('order', 'currency'))));
    }

    /**
     * @param array<string, mixed> $gatewayParams
     */
    private function activeMode(array $gatewayParams): string
    {
        $mode = isset($gatewayParams['mode']) && is_scalar($gatewayParams['mode'])
            ? trim((string) $gatewayParams['mode'])
            : '';
        if ($mode === '') {
            return EnvironmentGuard::SANDBOX;
        }

        return EnvironmentGuard::normalize($mode);
    }

    /**
     * @param array<string, mixed> $gatewayParams
     */
    private function gatewayName(array $gatewayParams): string
    {
        if (isset($gatewayParams['paymentmethod']) && is_scalar($gatewayParams['paymentmethod'])) {
            $name = trim((string) $gatewayParams['paymentmethod']);
            if ($name !== '') {
                return $name;
            }
        }

        return 'paymosgateway';
    }

    private function matches($expected, $actual)
    {
        $expected = trim((string) $expected);
        $actual = trim((string) $actual);

        return $expected !== '' && $actual !== '' && $expected === $actual;
    }

    /**
     * Amount equality must be decimal-safe: the server trims trailing zeros, so a
     * stored snapshot "100.00" and the API's "100" are the same amount. A raw
     * string === would treat them as different and silently skip every paid invoice
     * during reconciliation — route the comparison through the SDK guard instead.
     */
    private function amountMatches($expected, $actual)
    {
        $expected = trim((string) $expected);
        $actual = trim((string) $actual);

        return $expected !== '' && $actual !== '' && AmountGuard::amountsEqual($expected, $actual);
    }

    /**
     * @param array<string, mixed> $gatewayParams
     */
    private function client($environment, array $gatewayParams)
    {
        if ($this->clientFactory !== null) {
            return call_user_func($this->clientFactory, $environment);
        }

        $env = strtolower(trim((string) $environment));
        return new Client(
            Config::fromParams(array_merge($gatewayParams, array('mode' => $env)))
                ->clientConfigForEnvironment($env)
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $path
     */
    private function field(array $payload, array $path)
    {
        $current = $payload;
        foreach ($path as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return '';
            }

            $current = $current[$segment];
        }

        return is_scalar($current) ? (string) $current : '';
    }
}
