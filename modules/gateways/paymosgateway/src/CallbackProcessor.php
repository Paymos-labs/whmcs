<?php

declare(strict_types=1);

namespace PaymosWhmcs;

use Paymos\Client;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\CommitAwareEventStoreInterface;
use Paymos\Webhook\EventStoreInterface;
use Paymos\Webhook\MultiEnvironmentWebhookVerifier;
use Paymos\Webhook\WebhookEvent;

final class CallbackProcessor
{
    /** @var WhmcsAdapterInterface */
    private $whmcs;

    /** @var InvoiceStoreInterface */
    private $invoiceStore;

    /** @var EventStoreInterface */
    private $eventStore;

    /** @var callable|null */
    private $clientFactory;

    /** @var RefundAdapter|callable|null */
    private $refundAdapter;

    /**
     * @param RefundAdapter|callable|null $refundAdapter
     */
    public function __construct(
        WhmcsAdapterInterface $whmcs,
        InvoiceStoreInterface $invoiceStore,
        EventStoreInterface $eventStore,
        ?callable $clientFactory = null,
        $refundAdapter = null
    ) {
        if ($refundAdapter !== null && !($refundAdapter instanceof RefundAdapter) && !is_callable($refundAdapter)) {
            throw new \InvalidArgumentException('Refund adapter must be a RefundAdapter, callable factory, or null.');
        }
        $this->whmcs = $whmcs;
        $this->invoiceStore = $invoiceStore;
        $this->eventStore = $eventStore;
        $this->clientFactory = $clientFactory;
        $this->refundAdapter = $refundAdapter;
    }

    /**
     * Extract the X-Webhook-Signature header across CGI/FastCGI/Apache/Nginx setups.
     *
     * @param array<string, mixed>|null $server
     * @param array<string, mixed>|null $headers
     */
    public static function extractSignatureHeader(?array $server = null, ?array $headers = null): string
    {
        $server = $server !== null ? $server : $_SERVER;
        foreach (array('HTTP_X_WEBHOOK_SIGNATURE', 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE') as $key) {
            if (isset($server[$key]) && is_scalar($server[$key]) && trim((string) $server[$key]) !== '') {
                return trim((string) $server[$key]);
            }
        }

        if ($headers === null) {
            if (function_exists('getallheaders')) {
                $fetched = getallheaders();
                $headers = is_array($fetched) ? $fetched : array();
            } elseif (function_exists('apache_request_headers')) {
                $fetched = apache_request_headers();
                $headers = is_array($fetched) ? $fetched : array();
            } else {
                $headers = array();
            }
        }

        foreach ($headers as $name => $value) {
            if (is_string($name) && strcasecmp(trim($name), 'X-Webhook-Signature') === 0
                && is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $gatewayParams
     */
    public function handle($rawBody, $signatureHeader, array $gatewayParams, $now = null)
    {
        $refundDelivery = false;
        try {
            $config = Config::fromParamsForAnyEnvironment($gatewayParams);
            // Defer schema checks/DDL until after HMAC verification succeeds so
            // unauthenticated requests never touch DDL or table initialization.
            $eventStore = new class($this->eventStore) implements CommitAwareEventStoreInterface {
                /** @var EventStoreInterface */
                private $inner;

                public function __construct(EventStoreInterface $inner)
                {
                    $this->inner = $inner;
                }

                public function remember($eventId, $ttlSeconds)
                {
                    Migrations::ensure();
                    return $this->inner->remember($eventId, $ttlSeconds);
                }

                public function isCommitted($eventId)
                {
                    if ($this->inner instanceof CommitAwareEventStoreInterface) {
                        return $this->inner->isCommitted($eventId);
                    }

                    return true;
                }
            };
            $verified = (new MultiEnvironmentWebhookVerifier($config->webhookSecrets(), $eventStore))
                ->process($signatureHeader, $rawBody, $now);
            $environment = $verified->environment();
            $event = $verified->event();

            $data = $event->toArray()['data'] ?? array();
            if (strpos(strtolower($event->type()), 'withdrawal.') === 0 && is_array($data)
                && (($data['type'] ?? '') === 'refund' || !empty($data['invoice_id']))) {
                $refundDelivery = true;
                $this->resolveRefundAdapter($gatewayParams)->callback($event, $environment);
                $this->commitEvent();
                return new CallbackResult(200, 'OK');
            }

            if (!$event->isInvoiceEvent()) {
                $this->commitEvent();
                return new CallbackResult(200, 'OK');
            }

            $this->assertPayloadEnvironment($event, $environment);
            $mismatchOutcome = null;
            $this->applyVerifiedEvent($event, $environment, $gatewayParams, true, $mismatchOutcome);
            $this->commitEvent();

            if ($mismatchOutcome === 'manual_review') {
                return new CallbackResult(200, 'Manual review: environment_mismatch');
            }
            if ($mismatchOutcome === 'ignored') {
                return new CallbackResult(200, 'Ignored: environment_mismatch');
            }

            return new CallbackResult(200, 'OK');
        } catch (DuplicateEventException $e) {
            $this->whmcs->logTransaction($this->gatewayName($gatewayParams), array('duplicate' => true), 'Duplicate');
            return new CallbackResult(200, 'OK', true);
        } catch (EventInProgressException $e) {
            if ($refundDelivery) {
                $this->releaseEvent();
            }
            // Another delivery of this event holds the lock and has not finished.
            // Not a duplicate: a 2xx would mark it delivered even if that delivery
            // then fails. 409 makes the server retry; the lock is not ours to drop.
            return new CallbackResult(409, 'In progress');
        } catch (SignatureMismatchException $e) {
            return new CallbackResult(401, 'Bad signature');
        } catch (TimestampSkewException $e) {
            return new CallbackResult(401, 'Bad timestamp');
        } catch (InvoiceBusyException $e) {
            $this->releaseEvent();
            return new CallbackResult(409, 'In progress');
        } catch (InfrastructureException | \PDOException $e) {
            $this->releaseEvent();
            $logData = array('error' => $e->getMessage());
            if ($e->getPrevious() !== null) {
                $logData['cause'] = $e->getPrevious()->getMessage();
            }
            $this->whmcs->logTransaction($this->gatewayName($gatewayParams), $logData, 'Storage error');
            return new CallbackResult(500, 'Processing failed');
        } catch (\InvalidArgumentException $e) {
            $this->releaseEvent();
            $this->whmcs->logTransaction($this->gatewayName($gatewayParams), array('error' => $e->getMessage()), 'Configuration error');
            return new CallbackResult(500, 'Configuration error');
        } catch (\RuntimeException $e) {
            $this->releaseEvent();
            $this->whmcs->logTransaction($this->gatewayName($gatewayParams), array('error' => $e->getMessage()), 'Error');
            return new CallbackResult(400, 'Processing failed');
        } catch (\Throwable $e) {
            $this->releaseEvent();
            $this->whmcs->logTransaction($this->gatewayName($gatewayParams), array('error' => $e->getMessage()), 'Internal error');
            return new CallbackResult(500, 'Processing failed');
        }
    }

    /**
     * @param array<string, mixed> $gatewayParams
     */
    private function resolveRefundAdapter(array $gatewayParams): RefundAdapter
    {
        if ($this->refundAdapter instanceof RefundAdapter) {
            return $this->refundAdapter;
        }
        if (is_callable($this->refundAdapter)) {
            $resolved = call_user_func($this->refundAdapter, $gatewayParams, $this->whmcs, $this->invoiceStore);
            if (!($resolved instanceof RefundAdapter)) {
                throw new \RuntimeException('refund_adapter_unavailable');
            }
            $this->refundAdapter = $resolved;
            return $resolved;
        }

        $store = new RefundIntentStore();
        $store->install();
        return new RefundAdapter(
            $gatewayParams,
            $store,
            $this->clientFactory,
            null,
            null,
            null,
            $this->whmcs,
            $this->invoiceStore
        );
    }

    /**
     * @param array<string, mixed> $gatewayParams
     * @param array<string, mixed> $invoice
     */
    public function applyTrustedInvoice(array $invoice, array $row, array $gatewayParams, $now)
    {
        $invoiceId = $this->field($invoice, array('invoice_id'));
        $status = $this->field($invoice, array('status'));
        $isPaidLate = !empty($invoice['paid_late_at']) && empty($row['paid_late_noted']);
        $event = new WebhookEvent(array(
            'event_id' => $isPaidLate ? ('reconcile_' . $invoiceId . '_paid_late') : ('reconcile_' . $invoiceId . '_' . $status),
            'event_type' => $isPaidLate ? 'invoice.paid_late' : $this->eventTypeForStatus($status),
            'occurred_at' => (int) $now,
            'data' => $invoice,
        ));

        $environment = isset($row['environment']) ? (string) $row['environment'] : '';
        $this->assertPayloadEnvironment($event, $environment);

        return $this->applyEventToWhmcs($event, $environment, $row, $gatewayParams, false, true);
    }

    /**
     * @param array<string, mixed> $gatewayParams
     * @param string|null $mismatchOutcome
     */
    private function applyVerifiedEvent(WebhookEvent $event, $environment, array $gatewayParams, $reverseVerify, &$mismatchOutcome = null)
    {
        $externalOrderId = $event->externalOrderId();
        if ($externalOrderId === '') {
            throw new \RuntimeException('Paymos webhook payload is missing external order id.');
        }

        $row = $this->invoiceStore->findByExternalOrderId($externalOrderId);
        if (!is_array($row)) {
            throw new \RuntimeException('Paymos WHMCS invoice snapshot was not found.');
        }

        return $this->applyEventToWhmcs($event, $environment, $row, $gatewayParams, $reverseVerify, false, $mismatchOutcome);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $gatewayParams
     * @param bool $fromCron True on the reconciler path. checkCbInvoiceID() and
     *                       checkCbTransID() end the process with die() on an
     *                       unknown invoice or a known transaction — right for a
     *                       gateway callback, fatal inside AfterCronJob, where it
     *                       would stop every row and every later hook. The cron
     *                       path uses GetInvoice and a tblaccounts lookup instead.
     * @param string|null $mismatchOutcome
     */
    private function applyEventToWhmcs(WebhookEvent $event, $environment, array $row, array $gatewayParams, $reverseVerify, $fromCron, &$mismatchOutcome = null)
    {
        $this->assertRowMatchesEvent($row, $event, $environment);
        $activeMode = $this->activeMode($gatewayParams);
        if (!EnvironmentGuard::isSettlementAllowed($environment, $activeMode)) {
            $this->recordEnvironmentMismatch($event, $environment, $activeMode, $gatewayParams, $fromCron, $mismatchOutcome);
            return false;
        }
        // Deleted invoices cannot receive money and need no database payment lock.
        // Run the non-dying getInvoice() check on BOTH webhook and cron paths before checkInvoiceId().
        if (count($this->whmcs->getInvoice((int) $row['whmcs_invoice_id'])) === 0) {
            $this->invoiceStore->updateStatus((string) $row['paymos_invoice_id'], InvoiceStore::STATUS_WHMCS_INVOICE_MISSING);
            $this->whmcs->logTransaction(
                $this->gatewayName($gatewayParams),
                $event->toArray(),
                ($fromCron ? 'Reconcile: ' : 'Callback: ') . 'WHMCS invoice not found'
            );
            return false;
        }
        return $this->whmcs->withInvoiceLock((int) $row['whmcs_invoice_id'], function () use ($event, $environment, $row, $gatewayParams, $reverseVerify, $fromCron, &$mismatchOutcome) {
            $fresh = $this->invoiceStore->findByExternalOrderId($event->externalOrderId());
            if (!is_array($fresh) || (int) $fresh['whmcs_invoice_id'] !== (int) $row['whmcs_invoice_id']) {
                throw new \RuntimeException('Paymos invoice snapshot changed while acquiring its lock.');
            }
            return $this->applyLockedEventToWhmcs($event, $environment, $fresh, $gatewayParams, $reverseVerify, $fromCron, $mismatchOutcome);
        });
    }

    private function applyLockedEventToWhmcs(WebhookEvent $event, $environment, array $row, array $gatewayParams, $reverseVerify, $fromCron, &$mismatchOutcome = null)
    {
        $gatewayName = $this->gatewayName($gatewayParams);
        $whmcsInvoiceId = (int) $row['whmcs_invoice_id'];
        $this->assertRowMatchesEvent($row, $event, $environment);

        $activeMode = $this->activeMode($gatewayParams);
        if (!EnvironmentGuard::isSettlementAllowed($environment, $activeMode)) {
            $this->recordEnvironmentMismatch($event, $environment, $activeMode, $gatewayParams, $fromCron, $mismatchOutcome);
            return false;
        }

        // getInvoice() is empty only on "Invoice ID Not Found"; any other
        // failure throws, and the callback/reconciler leaves the row for retry.
        $currentInvoice = $this->whmcs->getInvoice($whmcsInvoiceId);
        if (count($currentInvoice) === 0) {
            // The WHMCS invoice was deleted. Nothing can be booked against it
            // any more; close the row cleanly without invoking dying checkCbInvoiceID().
            $this->invoiceStore->updateStatus((string) $row['paymos_invoice_id'], InvoiceStore::STATUS_WHMCS_INVOICE_MISSING);
            $this->whmcs->logTransaction(
                $gatewayName,
                $event->toArray(),
                ($fromCron ? 'Reconcile: ' : 'Callback: ') . 'WHMCS invoice not found'
            );
            return false;
        }
        if (!$fromCron) {
            $whmcsInvoiceId = $this->whmcs->checkInvoiceId($whmcsInvoiceId, $gatewayName);
        }

        if (StatusMapper::invoiceAction($event->type(), $event->status()) !== StatusMapper::ACTION_NOTE_PAID_LATE
            && StatusMapper::isFinalStatus(isset($row['status']) ? (string) $row['status'] : '')) {
            $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Ignored (stale status after a final one)');
            return false;
        }

        if ($reverseVerify && $this->requiresReverseVerify($event)) {
            $result = (new InvoiceReverseVerifier($this->client($environment, $gatewayParams)))->verify($event, array(
                'invoice_id' => (string) $row['paymos_invoice_id'],
                'project_id' => (string) $row['project_id'],
                'external_order_id' => (string) $row['external_order_id'],
                'amount' => (string) $row['amount'],
                'currency' => (string) $row['currency'],
                'environment' => $environment,
            ));

            if (!$result->isVerified()) {
                throw new \RuntimeException('Paymos reverse verification failed: ' . $result->reason());
            }

            // Re-read WHMCS invoice state after the up-to-30s HTTP reverse verification.
            $currentInvoice = $this->whmcs->getInvoice($whmcsInvoiceId);
            if (count($currentInvoice) === 0) {
                $this->invoiceStore->updateStatus((string) $row['paymos_invoice_id'], InvoiceStore::STATUS_WHMCS_INVOICE_MISSING);
                $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Callback: WHMCS invoice not found');
                return false;
            }
        }

        $action = StatusMapper::invoiceAction($event->type(), $event->status());

        // Roll-back / double-payment guard. WHMCS marks an invoice "Paid" once its
        // balance hits zero; a second PAYMENT_COMPLETE event (paid then paid_over,
        // or a reorg awaiting_payment → re-paid) carries a DISTINCT event id, so the
        // tx id differs and checkCbTransID does NOT dedup it — a second
        // addInvoicePayment would book an overpayment credit on the client. A late
        // downgrade (cancelled/expired/underpaid after paid) must likewise not
        // rewrite the snapshot or log a contradicting transaction. So once the WHMCS
        // invoice is already Paid, ignore any further complete-or-downgrade event.
        $rowIsFinal = StatusMapper::isFinalStatus(isset($row['status']) ? (string) $row['status'] : '');
        if ($this->invoiceIsPaid($currentInvoice) && $this->isCompleteOrDowngrade($action)) {
            if (!$rowIsFinal) {
                $this->invoiceStore->updateStatus($event->invoiceId(), 'paid');
            }
            $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Ignored (invoice already paid)');
            return false;
        }

        // Nothing leaves a final status on the server (Invoice.IsTerminal), so an
        // event that arrives after one is an out-of-order redelivery. Recording it
        // would reopen the row — putting it back into the reconciler's window —
        // and log a status the invoice left long ago.

        // invoice-late-payment: money crossed the invoice's total AFTER it closed. The WHMCS invoice
        // keeps its decision — one gateway log entry plus a per-invoice marker in the row store,
        // decided BEFORE the stale-after-final guard below (a late event arrives after a terminal
        // status by definition). No payment, status or stock action; the marker makes a sequential
        // duplicate or a redelivery silent.
        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
            if (!empty($row['paid_late_noted'])) {
                $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Ignored (paid-late already noted)');
                return false;
            }

            $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Paymos: the customer finished paying for this order after the invoice closed. Check stock, then fulfil the order manually or refund the payment. Invoice: '
                . $event->invoiceId());
            $row['paid_late_noted'] = $event->id() !== '' ? $event->id() : '1';
            if (StatusMapper::isFinalStatus($event->status()) && !$rowIsFinal) {
                $row['status'] = $event->status();
            }
            $this->invoiceStore->save($row);
            return false;
        }

        if ($rowIsFinal) {
            $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Ignored (stale status after a final one)');
            return false;
        }

        if ($action !== StatusMapper::ACTION_PAYMENT_COMPLETE) {
            $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());
            $this->whmcs->logTransaction($gatewayName, $event->toArray(), $event->status() === '' ? $action : $event->status());
            return false;
        }

        // Only allow automatic payment booking on open payable WHMCS invoice statuses.
        // Cancelled, Draft, Refunded, Collections, or unknown statuses must hold for manual review.
        $invoiceStatus = $this->invoiceStatus($currentInvoice);
        if (!in_array($invoiceStatus, array('unpaid', 'payment pending'), true)) {
            $reportedStatus = $invoiceStatus !== '' ? $invoiceStatus : 'unknown';
            $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Manual review: WHMCS invoice status is ' . $reportedStatus);
            throw new \RuntimeException('Paymos payment requires manual review because WHMCS invoice status is ' . $reportedStatus . '.');
        }

        // The currency the WHMCS invoice is kept in. Asked before anything is
        // recorded: when WHMCS cannot answer, the RuntimeException leaves the
        // event for the redelivery (400) or the row for the next cron run —
        // a row already marked paid would make both of them ignore it.
        $invoiceCurrency = strtoupper(trim((string) $this->whmcs->invoiceCurrency($whmcsInvoiceId)));

        $currentAmount = $this->currentInvoiceAmount($currentInvoice, $row);

        // Three questions, three comparisons. The snapshot's `amount` is what the
        // Paymos invoice charged — the amount DUE when it was cut, which after a
        // partial payment is less than the WHMCS total. So: was it charged in the
        // currency the WHMCS invoice is kept in (with "Convert To For Processing"
        // it is not: WHMCS converted the amount before _link saw it, and 108.00
        // USD would be credited as 108.00 EUR), did the payment match the charge
        // (snapshot amount vs webhook order amount), and did the WHMCS invoice
        // stay the same (snapshot total vs current total)? A row written before
        // `invoice_total` existed has no total; it falls back to comparing the
        // charge with the current total, as before.
        $currencyMatches = $invoiceCurrency !== '' && strtoupper(trim((string) $row['currency'])) === $invoiceCurrency;
        $snapshotTotal = isset($row['invoice_total']) ? trim((string) $row['invoice_total']) : '';
        $expectedTotal = $snapshotTotal !== '' ? $snapshotTotal : (string) $row['amount'];
        $chargeMatches = AmountGuard::isSafeToComplete(
            $row['amount'],
            $row['currency'],
            $row['amount'],
            $row['currency'],
            $event->orderAmount(),
            $event->orderCurrency()
        );
        // This compares the local invoice total, not a second payment proof.
        // The complete signed charge evidence is checked separately above.
        $invoiceUnchanged = AmountGuard::amountsEqual($expectedTotal, $currentAmount);

        if (!$currencyMatches || !$chargeMatches || !$invoiceUnchanged) {
            // The remote payment is verified, but has not been applied locally.
            // Keep its snapshot open so correcting the invoice allows the same
            // event or the next reconciliation pass to credit the charge once.
            $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Manual review: ' . AmountGuard::mismatchSummary(
                $currencyMatches && $chargeMatches ? $expectedTotal : $row['amount'],
                $row['currency'],
                $currentAmount,
                $invoiceCurrency,
                $event->orderAmount(),
                $event->orderCurrency()
            ));
            throw new \RuntimeException('Paymos payment amount or currency requires manual review.');
        }

        $transactionId = $this->transactionId($event);
        if ($this->whmcs->transactionExists($transactionId)) {
            $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());
            $this->whmcs->logTransaction($gatewayName, $event->toArray(), 'Ignored (transaction already recorded)');
            return false;
        }
        if (!$fromCron) {
            $this->whmcs->checkTransactionId($transactionId);
        }
        if (method_exists($this->whmcs, 'assertInvoiceLockOwned')) {
            $this->whmcs->assertInvoiceLockOwned($whmcsInvoiceId);
        }
        // Credit what the Paymos invoice charged (reverse-verified above), not the
        // WHMCS total: after a partial payment the total would over-credit.
        $this->whmcs->addInvoicePayment($whmcsInvoiceId, $transactionId, $this->amount($row['amount']), $this->paymentFee($event, $invoiceCurrency), $gatewayName);
        $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());
        $this->whmcs->logTransaction($gatewayName, $event->toArray(), $event->status() === '' ? $action : $event->status());
        return true;
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function invoiceStatus(array $invoice): string
    {
        return isset($invoice['status']) && is_scalar($invoice['status'])
            ? strtolower(trim((string) $invoice['status']))
            : '';
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function invoiceIsPaid(array $invoice)
    {
        return $this->invoiceStatus($invoice) === 'paid';
    }

    private function isCompleteOrDowngrade($action)
    {
        return in_array($action, array(
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_CONFIRMING,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ), true);
    }

    /**
     * The gateway fee WHMCS should record for this payment, in the WHMCS
     * invoice currency. The webhook carries it at data.payment.fee
     * (merchant-only) — but denominated in the PAID TOKEN
     * (data.payment.currency, e.g. USDT), while addInvoicePayment books the fee
     * in the WHMCS invoice currency ($invoiceCurrency, see
     * WhmcsAdapterInterface::invoiceCurrency — not the Paymos order currency,
     * which "Convert To For Processing" makes a different one). So:
     *   - token == invoice currency (a crypto-priced invoice) → the fee as is;
     *   - order currency != invoice currency → '0.00': the rate below converts
     *     into the ORDER currency, and nothing documented converts that back;
     *   - otherwise → fee × data.payment.exchange_rate (order currency per
     *     token, the rate the server applied when the buyer confirmed);
     *   - no usable rate → '0.00'. A token amount labelled as fiat (1 USDT
     *     booked as 1.00 RUB) is worse than no fee at all.
     * Sandbox events omit the payment object and also land on '0.00'.
     */
    private function paymentFee(WebhookEvent $event, $invoiceCurrency)
    {
        $payload = $event->toArray();
        $fee = $this->field($payload, array('data', 'payment', 'fee'));
        $invoiceCurrency = strtoupper(trim((string) $invoiceCurrency));
        if ($fee === '' || !is_numeric($fee) || $invoiceCurrency === '') {
            return '0.00';
        }
        $feeFloat = (float) $fee;
        if (!is_finite($feeFloat) || $feeFloat < 0.0) {
            return '0.00';
        }

        $feeCurrency = strtoupper(trim($this->field($payload, array('data', 'payment', 'currency'))));
        if ($feeCurrency !== '' && $feeCurrency === $invoiceCurrency) {
            return number_format($feeFloat, 2, '.', '');
        }

        if (strtoupper(trim($event->orderCurrency())) !== $invoiceCurrency) {
            return '0.00';
        }

        $rate = $this->field($payload, array('data', 'payment', 'exchange_rate'));
        if ($rate === '' || !is_numeric($rate)) {
            return '0.00';
        }
        $rateFloat = (float) $rate;
        if (!is_finite($rateFloat) || $rateFloat <= 0.0) {
            return '0.00';
        }

        $converted = $feeFloat * $rateFloat;
        if (!is_finite($converted) || $converted < 0.0) {
            return '0.00';
        }

        return number_format($converted, 2, '.', '');
    }

    private function amount($value)
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function transactionId(WebhookEvent $event)
    {
        return 'paymos_' . $event->invoiceId() . '_' . $event->id();
    }

    private function requiresReverseVerify(WebhookEvent $event)
    {
        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        return in_array($action, array(
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ), true);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertRowMatchesEvent(array $row, WebhookEvent $event, $environment)
    {
        if ((string) $row['environment'] !== (string) $environment) {
            throw new \RuntimeException('Paymos event environment does not match WHMCS invoice snapshot.');
        }
        if ((string) $row['project_id'] !== '' && $event->projectId() !== '' && (string) $row['project_id'] !== $event->projectId()) {
            throw new \RuntimeException('Paymos event project does not match WHMCS invoice snapshot.');
        }
        if ((string) $row['external_order_id'] !== '' && $event->externalOrderId() !== '' && (string) $row['external_order_id'] !== $event->externalOrderId()) {
            throw new \RuntimeException('Paymos event external order does not match WHMCS invoice snapshot.');
        }
        if ((string) $row['paymos_invoice_id'] !== '' && $event->invoiceId() !== '' && (string) $row['paymos_invoice_id'] !== $event->invoiceId()) {
            throw new \RuntimeException('Paymos event invoice id does not match WHMCS invoice snapshot.');
        }
    }

    private function assertPayloadEnvironment(WebhookEvent $event, $environment)
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
        $isTest = array_key_exists('is_test', $data) ? $data['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($isTest, $environment)) {
            throw new \RuntimeException('Paymos webhook payload is_test does not match verified environment.');
        }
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
     * @param bool $fromCron
     * @param string|null $mismatchOutcome
     */
    private function recordEnvironmentMismatch(
        WebhookEvent $event,
        $environment,
        string $activeMode,
        array $gatewayParams,
        $fromCron,
        &$mismatchOutcome = null
    ): void {
        $gatewayName = $this->gatewayName($gatewayParams);
        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        $note = EnvironmentGuard::mismatchNote($event->invoiceId(), $environment, $activeMode);
        $isSettlement = ($action === StatusMapper::ACTION_PAYMENT_COMPLETE);
        $mismatchOutcome = $isSettlement ? 'manual_review' : 'ignored';
        $prefix = $isSettlement
            ? 'Manual review (environment_mismatch): '
            : 'Ignored (environment_mismatch): ';
        if ($fromCron) {
            $prefix = 'Reconcile: ' . $prefix;
        }

        $payload = $event->toArray();
        $payload['reason'] = 'environment_mismatch';
        $payload['attempt_environment'] = EnvironmentGuard::normalize($environment);
        $payload['active_environment'] = EnvironmentGuard::normalize($activeMode);
        $this->whmcs->logTransaction($gatewayName, $payload, $prefix . $note);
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
        $config = Config::fromParams(array_merge($gatewayParams, array('mode' => $env)));
        return new Client($config->clientConfigForEnvironment($env));
    }

    /**
     * @param array<string, mixed> $gatewayParams
     */
    private function gatewayName(array $gatewayParams)
    {
        if (isset($gatewayParams['paymentmethod']) && is_scalar($gatewayParams['paymentmethod'])) {
            $name = trim((string) $gatewayParams['paymentmethod']);
            if ($name !== '') {
                return $name;
            }
        }

        return 'paymosgateway';
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $row
     */
    private function currentInvoiceAmount(array $invoice, array $row)
    {
        // The current WHMCS invoice TOTAL — compared with the snapshot's
        // `invoice_total`. Never `balance`: it shrinks as the invoice gets paid,
        // including by this very payment on a redelivery.
        foreach (array('total', 'amount', 'balance') as $key) {
            if (isset($invoice[$key]) && is_scalar($invoice[$key]) && trim((string) $invoice[$key]) !== '') {
                return number_format((float) $invoice[$key], 2, '.', '');
            }
        }

        return (string) $row['amount'];
    }

    private function eventTypeForStatus($status)
    {
        switch (StatusMapper::invoiceAction('', $status)) {
            case StatusMapper::ACTION_CONFIRMING:
                return 'invoice.confirming';
            case StatusMapper::ACTION_AWAITING_PAYMENT:
                return 'invoice.underpaid_waiting';
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return ((string) $status === 'paid_over') ? 'invoice.paid_over' : 'invoice.paid';
            case StatusMapper::ACTION_FAIL_ORDER:
                return 'invoice.underpaid';
            case StatusMapper::ACTION_CANCEL_ORDER:
                return ((string) $status === 'expired') ? 'invoice.expired' : 'invoice.cancelled';
        }

        return 'invoice.updated';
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

    private function commitEvent()
    {
        if (method_exists($this->eventStore, 'commit')) {
            if ($this->eventStore->commit() !== true) {
                throw new InfrastructureException('WHMCS event receipt was not committed.');
            }
        }
    }

    private function releaseEvent()
    {
        if (method_exists($this->eventStore, 'release')) {
            try {
                $this->eventStore->release();
            } catch (\Throwable $releaseError) {
                // Preserve the original classified failure even if the database
                // is still down. The owner-fenced reservation expires for retry.
            }
        }
    }
}
