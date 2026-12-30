<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use PaymosWhmcs\CallbackProcessor;
use PaymosWhmcs\InMemoryEventStore;
use PaymosWhmcs\InMemoryInvoiceStore;

function test_whmcs_callback_classifies_invoice_lock_and_storage_failures()
{
    foreach (array(new \PaymosWhmcs\InvoiceBusyException('busy'), new \PaymosWhmcs\InfrastructureException('storage'), new \PDOException('database')) as $error) {
        $adapter = new FakeWhmcsAdapter();
        $adapter->lockError = $error;
        $events = new InMemoryEventStore();
        $body = json_encode(whmcs_invoice_event('evt_lock_failure', 'invoice.paid', 'paid'));
        $result = (new CallbackProcessor($adapter, whmcs_store_with_invoice(), $events))->handle(
            $body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());
        assertSameValue($error instanceof \PaymosWhmcs\InvoiceBusyException ? 409 : 500, $result->statusCode(), 'Failures must retain their HTTP classification.');
        assertSameValue(0, count($adapter->payments), 'Lock/storage failure must not credit payment.');
        assertTrueValue($events->remember('evt_lock_failure', 86400), 'A failed delivery must release its own reservation.');
    }
}

function test_whmcs_callback_cleanup_failure_preserves_controlled_http_response()
{
    foreach (array(new \PaymosWhmcs\InvoiceBusyException('busy'), new \PaymosWhmcs\InfrastructureException('storage')) as $failure) {
        $adapter = new FakeWhmcsAdapter();
        $adapter->lockError = $failure;
        $events = new class implements \Paymos\Webhook\EventStoreInterface {
            public $releaseAttempts = 0;
            public function remember($eventId, $ttlSeconds) { return true; }
            public function release() { $this->releaseAttempts++; throw new PDOException('Database remains unavailable during cleanup.'); }
        };
        $body = json_encode(whmcs_invoice_event('evt_cleanup_failure', 'invoice.paid', 'paid'));
        $result = (new CallbackProcessor($adapter, whmcs_store_with_invoice(), $events))->handle(
            $body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());
        assertSameValue($failure instanceof \PaymosWhmcs\InvoiceBusyException ? 409 : 500, $result->statusCode(), 'Cleanup must not throw instead of returning the original retryable HTTP response.');
        assertSameValue(1, $events->releaseAttempts, 'Cleanup is attempted once, never recursively.');
        assertSameValue(0, count($adapter->payments), 'No native payment can be made without the invoice lock.');
    }
}

function test_whmcs_callback_rejects_paid_webhook_when_reverse_api_status_differs()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $eventStore = new InMemoryEventStore();

    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'expired',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $body = json_encode(whmcs_invoice_event('evt_reverse_bad', 'invoice.paid', 'paid'));

    $result = (new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(400, $result->statusCode(), 'reverse status mismatch must reject paid webhook.');
    assertSameValue(0, count($adapter->payments), 'reverse mismatch must not add WHMCS payment.');
}

function test_whmcs_callback_reports_config_errors_without_fatal()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $eventStore = new InMemoryEventStore();
    $body = json_encode(whmcs_invoice_event('evt_bad_config', 'invoice.paid', 'paid'));

    $result = (new CallbackProcessor($adapter, $store, $eventStore))->handle(
        $body,
        whmcs_signed_header('whsec_sandbox', $body, time()),
        whmcs_gateway_params(array('sandboxProjectId' => '', 'projectId' => ''))
    );

    assertSameValue(500, $result->statusCode(), 'callback config errors must return controlled 500 response.');
    assertSameValue(1, count($adapter->logs), 'callback config errors must be logged for the admin.');
}

function test_whmcs_callback_applies_paid_webhook_once()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $eventStore = new InMemoryEventStore();

    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $body = json_encode(whmcs_invoice_event('evt_paid_once', 'invoice.paid', 'paid'));
    $signature = whmcs_signed_header('whsec_sandbox', $body, time());

    $processor = new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    });

    $first = $processor->handle($body, $signature, whmcs_gateway_params());
    $second = $processor->handle($body, $signature, whmcs_gateway_params());

    assertSameValue(200, $first->statusCode(), 'paid webhook must be accepted.');
    assertSameValue(200, $second->statusCode(), 'duplicate webhook must return OK for gateway retry safety.');
    assertSameValue(true, $second->isDuplicate(), 'duplicate webhook must be reported as duplicate.');
    assertSameValue(1, count($adapter->payments), 'paid webhook must add exactly one WHMCS payment.');
    assertSameValue('paymos_inv_123_evt_paid_once', $adapter->payments[0]['transaction_id'], 'transaction id must combine invoice and event id.');
    assertSameValue('100.00', $adapter->payments[0]['amount'], 'paid webhook must credit the original invoice total.');
}

function test_whmcs_callback_does_not_double_pay_on_second_complete_event()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $eventStore = new InMemoryEventStore();

    // Two DISTINCT complete-class events (paid, then paid_over) — different event
    // ids, so EventStore + checkCbTransID both let them through. Once WHMCS marks
    // the invoice Paid, the second must NOT book another payment (overpayment credit).
    $paidResponse = static function ($status) {
        return new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => $status,
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array());
    };
    $transport = new MockTransport(array($paidResponse('paid'), $paidResponse('paid_over')));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $processor = new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    });

    $body1 = json_encode(whmcs_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $first = $processor->handle($body1, whmcs_signed_header('whsec_sandbox', $body1, time()), whmcs_gateway_params());

    // WHMCS auto-marks the invoice Paid once its balance hits zero.
    $adapter->invoices[42]['status'] = 'Paid';

    $body2 = json_encode(whmcs_invoice_event('evt_paid_over', 'invoice.paid_over', 'paid_over'));
    $second = $processor->handle($body2, whmcs_signed_header('whsec_sandbox', $body2, time()), whmcs_gateway_params());

    assertSameValue(200, $first->statusCode(), 'first complete event must be accepted.');
    assertSameValue(200, $second->statusCode(), 'second complete event must acknowledge (200), not error.');
    assertSameValue(1, count($adapter->payments), 'an already-paid invoice must never receive a second payment.');
}

function test_whmcs_callback_does_not_downgrade_paid_invoice_on_late_cancel()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    // The WHMCS invoice is already Paid.
    $adapter->invoices[42]['status'] = 'Paid';
    $eventStore = new InMemoryEventStore();

    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'cancelled',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $body = json_encode(whmcs_invoice_event('evt_late_cancel', 'invoice.cancelled', 'cancelled'));

    $result = (new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(200, $result->statusCode(), 'late cancel on a paid invoice must acknowledge (200).');
    assertSameValue(0, count($adapter->payments), 'late cancel must not touch payments.');
    // The logged status must be the "ignored" note, never a contradicting "cancelled".
    assertSameValue('Ignored (invoice already paid)', $adapter->logs[count($adapter->logs) - 1]['status'], 'a late downgrade on a paid invoice must not log a contradicting status.');
}

function test_whmcs_callback_uses_total_currencycode_and_webhook_fee()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $adapter->invoices[42] = array(
        'invoiceid' => '42',
        'total' => '100.00',
        'balance' => '40.00',
        'currencycode' => 'USD',
        'status' => 'Unpaid',
    );
    $eventStore = new InMemoryEventStore();

    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $body = json_encode(whmcs_invoice_event('evt_paid_fee', 'invoice.paid', 'paid', array(
        'data' => array(
            'payment' => array(
                'currency' => 'USDT',
                'exchange_rate' => '1',
                'fee' => '1.25',
            ),
        ),
    )));
    $signature = whmcs_signed_header('whsec_sandbox', $body, time());

    $result = (new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    }))->handle($body, $signature, whmcs_gateway_params());

    assertSameValue(200, $result->statusCode(), 'paid webhook with partial WHMCS balance must be accepted.');
    assertSameValue(1, count($adapter->payments), 'paid webhook must add one WHMCS payment.');
    assertSameValue('100.00', $adapter->payments[0]['amount'], 'payment amount must use invoice total, not the reduced balance.');
    assertSameValue('1.25', $adapter->payments[0]['fee'], 'payment fee must come from data.payment.fee, converted at the applied rate.');
}

function test_whmcs_callback_does_not_commit_event_id_when_processing_fails()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $eventStore = new InMemoryEventStore();

    $badTransport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'expired',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array()),
    ));
    $goodTransport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array()),
    ));

    $body = json_encode(whmcs_invoice_event('evt_retryable', 'invoice.paid', 'paid'));
    $signature = whmcs_signed_header('whsec_sandbox', $body, time());
    $calls = 0;
    $processor = new CallbackProcessor($adapter, $store, $eventStore, static function () use (&$calls, $badTransport, $goodTransport) {
        $calls++;
        $transport = $calls === 1 ? $badTransport : $goodTransport;
        return new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    });

    $first = $processor->handle($body, $signature, whmcs_gateway_params());
    $second = $processor->handle($body, $signature, whmcs_gateway_params());

    assertSameValue(400, $first->statusCode(), 'first attempt must fail reverse verification.');
    assertSameValue(200, $second->statusCode(), 'second attempt with same event id must be retryable.');
    assertSameValue(1, count($adapter->payments), 'retry must be able to add payment once.');
}

function test_whmcs_callback_logs_confirming_without_payment()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $eventStore = new InMemoryEventStore();
    $body = json_encode(whmcs_invoice_event('evt_confirming', 'invoice.confirming', 'confirming'));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array()));

    $result = (new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(200, $result->statusCode(), 'confirming webhook must be accepted.');
    assertSameValue(0, count($adapter->payments), 'confirming webhook must not add payment.');
    assertSameValue('confirming', $store->findByWhmcsInvoiceId(42)['status'], 'confirming webhook must update stored status.');
}

function whmcs_store_with_invoice()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'whmcs_invoice_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'whmcs_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'created',
        'renew_count' => 0,
    ));

    return $store;
}

function test_whmcs_callback_converts_token_fee_into_invoice_currency()
{
    // BUG-136: data.payment.fee is denominated in the paid token (USDT), while
    // addInvoicePayment books the fee in the WHMCS invoice currency. A 9000 RUB
    // invoice paid with 100 USDT at 90 RUB/USDT and a 1 USDT fee must book ~90 RUB,
    // never "1.00" RUB.
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'whmcs_invoice_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'whmcs_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '9000.00',
        'currency' => 'RUB',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));
    $adapter = new FakeWhmcsAdapter();
    $adapter->invoices[42] = array('invoiceid' => '42', 'total' => '9000.00', 'balance' => '9000.00', 'status' => 'Unpaid');
    $adapter->invoiceCurrencies[42] = 'RUB';

    $payment = array('currency' => 'USDT', 'network' => 'TRC20', 'expected' => '100', 'exchange_rate' => '90', 'fee' => '1');
    $apiInvoice = array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => 'whmcs_42_0', 'amount' => '9000.00', 'currency' => 'RUB'),
        'payment' => $payment,
    );
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode($apiInvoice), array()),
    )));
    $body = json_encode(whmcs_invoice_event('evt_paid_rub', 'invoice.paid', 'paid', array(
        'data' => array(
            'order' => array('amount' => '9000.00', 'currency' => 'RUB'),
            'payment' => $payment,
        ),
    )));

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params(array('currency' => 'RUB')));

    assertSameValue(200, $result->statusCode(), 'paid RUB webhook must be accepted.');
    assertSameValue(1, count($adapter->payments), 'paid RUB webhook must add one payment.');
    assertSameValue('90.00', $adapter->payments[0]['fee'], 'a token-denominated fee must be converted into the invoice currency.');
}

function test_whmcs_callback_books_zero_fee_when_it_cannot_be_converted()
{
    // No exchange rate and a token that differs from the invoice currency: the
    // fee cannot be expressed in the invoice currency, so book 0.00 rather than
    // a token amount labelled as fiat.
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $apiInvoice = array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
    );
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode($apiInvoice), array()),
    )));
    $body = json_encode(whmcs_invoice_event('evt_paid_norate', 'invoice.paid', 'paid', array(
        'data' => array('payment' => array('currency' => 'USDC', 'fee' => '1.25')),
    )));

    (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue('0.00', $adapter->payments[0]['fee'], 'an unconvertible token fee must be booked as 0.00.');
}

function test_whmcs_callback_books_a_paid_balance_after_a_partial_payment()
{
    // BUG-132: total 100.00, 40.00 paid earlier, Paymos invoice cut for the
    // 60.00 balance and paid in full. The invoice total did not change, so this
    // is a clean payment of 60.00 — not "Manual review".
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'whmcs_invoice_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'whmcs_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '60.00',
        'invoice_total' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));
    $adapter = new FakeWhmcsAdapter();
    $adapter->invoices[42]['balance'] = '60.00';
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '60', 'currency' => 'USD'),
        )), array()),
    )));
    $body = json_encode(whmcs_invoice_event('evt_paid_balance', 'invoice.paid', 'paid', array(
        'data' => array('order' => array('amount' => '60')),
    )));

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(200, $result->statusCode(), 'the paid balance must be accepted.');
    assertSameValue(1, count($adapter->payments), 'the paid balance must be booked, not sent to manual review.');
    assertSameValue('60.00', $adapter->payments[0]['amount'], 'WHMCS must be credited with what the Paymos invoice charged.');
}

function test_whmcs_callback_holds_payment_when_the_invoice_total_changed_since_the_snapshot()
{
    // The WHMCS invoice grew from 100.00 to 120.00 after the balance invoice was
    // cut: the payment no longer settles what it was meant to. Manual review.
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'whmcs_invoice_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'whmcs_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '60.00',
        'invoice_total' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));
    $adapter = new FakeWhmcsAdapter();
    $adapter->invoices[42]['total'] = '120.00';
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '60', 'currency' => 'USD'),
        )), array()),
    )));
    $body = json_encode(whmcs_invoice_event('evt_paid_grown', 'invoice.paid', 'paid', array(
        'data' => array('order' => array('amount' => '60')),
    )));

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(400, $result->statusCode(), 'A changed invoice remains retryable until reviewed.');
    assertSameValue(0, count($adapter->payments), 'a changed invoice must not be credited automatically.');
    assertContainsValue('Manual review', $adapter->logs[count($adapter->logs) - 2]['status'], 'a changed invoice must be flagged for manual review.');
}

function test_whmcs_callback_recovers_same_event_after_amount_or_currency_review()
{
    foreach (array('amount', 'currency') as $mismatch) {
        $store = new InMemoryInvoiceStore();
        $store->save(array('whmcs_invoice_id' => 42, 'paymos_invoice_id' => 'inv_123',
            'external_order_id' => 'whmcs_42_0', 'environment' => 'sandbox', 'project_id' => 'prj_123',
            'amount' => '60.00', 'invoice_total' => '100.00', 'currency' => 'USD',
            'payment_url' => 'https://checkout.paymos.test/inv_123', 'status' => 'awaiting_client', 'renew_count' => 0));
        $adapter = new FakeWhmcsAdapter();
        $adapter->invoices[42]['balance'] = '60.00';
        if ($mismatch === 'amount') { $adapter->invoices[42]['total'] = '120.00'; }
        else { $adapter->invoiceCurrencies[42] = 'EUR'; }
        $event = whmcs_invoice_event('evt_review_' . $mismatch, 'invoice.paid', 'paid',
            array('data' => array('order' => array('amount' => '60.00'))));
        $processor = new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($event) {
            return new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'),
                new MockTransport(array(new HttpResponse(200, json_encode($event['data']), array()))));
        });
        $body = json_encode($event);
        $signature = whmcs_signed_header('whsec_sandbox', $body, time());
        assertSameValue(400, $processor->handle($body, $signature, whmcs_gateway_params())->statusCode(), 'Manual review is retryable for ' . $mismatch . '.');
        assertSameValue('awaiting_client', $store->findByExternalOrderId('whmcs_42_0')['status'], 'Unapplied review cannot finalize the snapshot.');
        assertSameValue(0, count($adapter->payments), 'No native credit before correction.');
        $adapter->invoices[42]['total'] = '100.00';
        $adapter->invoiceCurrencies[42] = 'USD';
        assertSameValue(200, $processor->handle($body, $signature, whmcs_gateway_params())->statusCode(), 'Corrected invoice recovers the same event.');
        assertSameValue('paid', $store->findByExternalOrderId('whmcs_42_0')['status'], 'Successful credit finalizes snapshot.');
        assertSameValue(1, count($adapter->payments), 'Recovered charge is credited once.');
        assertSameValue('60.00', $adapter->payments[0]['amount'], 'Recovery credits the partial charge, never the invoice total.');
        assertSameValue(200, $processor->handle($body, $signature, whmcs_gateway_params())->statusCode(), 'Recovered delivery is now a committed duplicate.');
        assertSameValue(1, count($adapter->payments), 'Duplicate after recovery creates no additional credit.');
    }
}

function test_whmcs_callback_ignores_a_stale_event_after_a_final_status()
{
    // BUG-135: the Paymos invoice already ended underpaid. A delayed
    // underpaid_waiting must not reopen the row (which would put it back into
    // the reconciler's window) or log a status the invoice left long ago.
    $store = whmcs_store_with_invoice();
    $store->updateStatus('inv_123', 'underpaid');
    $adapter = new FakeWhmcsAdapter();
    $body = json_encode(whmcs_invoice_event('evt_stale', 'invoice.underpaid_waiting', 'underpaid_waiting'));

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))
        ->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(200, $result->statusCode(), 'a stale event is acknowledged, not retried.');
    assertSameValue('underpaid', $store->findByWhmcsInvoiceId(42)['status'], 'the final status must stay recorded.');
    assertSameValue('Ignored (stale status after a final one)', $adapter->logs[count($adapter->logs) - 1]['status'], 'the stale event must be logged as ignored.');
}

function test_whmcs_callback_answers_409_while_the_event_is_still_being_processed()
{
    // BUG-103: another delivery of this event holds the lock and has not
    // finished. A 200 "duplicate" would mark it delivered — lost if that
    // delivery then fails. Answer 409 and leave the lock alone.
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $events = new InMemoryEventStore();
    assertTrueValue($events->remember('evt_inflight', 604800), 'the first delivery holds the lock.');

    $body = json_encode(whmcs_invoice_event('evt_inflight', 'invoice.paid', 'paid'));
    $result = (new CallbackProcessor($adapter, $store, $events))
        ->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(409, $result->statusCode(), 'an event still in flight must be answered non-2xx so the server retries.');
    assertFalseValue($events->remember('evt_inflight', 604800), 'the retry must not release the lock the first delivery still holds.');
    assertSameValue(0, count($adapter->payments), 'nothing may be applied while the event is in flight.');
}

function test_whmcs_event_store_tells_a_locked_event_from_a_committed_one()
{
    // Runs against the fake Capsule table state EventStoreTest installs (the
    // dedicated stale-owner scenarios live there too).
    $store = new PaymosWhmcs\EventStore();
    assertTrueValue($store->remember('evt_mem', 604800), 'first delivery takes the lock.');
    assertFalseValue($store->isCommitted('evt_mem'), 'locked only: not committed.');
    $store->commit();
    assertTrueValue($store->isCommitted('evt_mem'), 'committed.');
}

/**
 * BUG-158 fixture: a 100.00 EUR WHMCS invoice whose gateway has "Convert To For
 * Processing" set to USD. WHMCS hands _link the converted figure, so the Paymos
 * invoice was cut for 108.00 USD, while GetInvoice still reports the EUR total
 * (and, like the real API, no currency at all).
 *
 * @return array{0: InMemoryInvoiceStore, 1: FakeWhmcsAdapter, 2: array<string, mixed>}
 */
function whmcs_converted_currency_fixture()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'whmcs_invoice_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'whmcs_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '108.00',
        'invoice_total' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));
    $adapter = new FakeWhmcsAdapter();
    $adapter->invoiceCurrencies[42] = 'EUR';
    $apiInvoice = array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => 'whmcs_42_0', 'amount' => '108', 'currency' => 'USD'),
        'payment' => array('currency' => 'USDT', 'network' => 'TRC20', 'exchange_rate' => '1', 'fee' => '1'),
    );

    return array($store, $adapter, $apiInvoice);
}

function test_whmcs_callback_holds_a_payment_processed_in_another_currency()
{
    // BUG-158: 108.00 USD must never be credited to a EUR invoice as 108.00 EUR,
    // nor its fee converted into USD and booked as EUR. Hold for manual review.
    list($store, $adapter, $apiInvoice) = whmcs_converted_currency_fixture();
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode($apiInvoice), array()),
    )));
    $body = json_encode(whmcs_invoice_event('evt_paid_converted', 'invoice.paid', 'paid', array(
        'data' => array('order' => $apiInvoice['order'], 'payment' => $apiInvoice['payment']),
    )));

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params(array('amount' => '108.00')));

    assertSameValue(400, $result->statusCode(), 'A currency mismatch remains retryable until reviewed.');
    assertSameValue(0, count($adapter->payments), 'a USD payment must not be credited to a EUR invoice.');
    $last = $adapter->logs[count($adapter->logs) - 2]['status'];
    assertContainsValue('Manual review', $last, 'a currency mismatch must be flagged for manual review.');
    assertContainsValue('EUR', $last, 'the review note must name the WHMCS invoice currency.');
}

function test_whmcs_reconciler_holds_a_payment_processed_in_another_currency()
{
    // BUG-158, cron path: the reconciler books through the same code and must
    // stop at the same place.
    list($store, $adapter, $apiInvoice) = whmcs_converted_currency_fixture();
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode($apiInvoice), array()),
    )));

    $count = (new PaymosWhmcs\Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(whmcs_gateway_params(), 1709000000);

    assertSameValue(0, $count, 'a currency mismatch is not a reconciled payment.');
    assertSameValue(0, count($adapter->payments), 'the reconciler must not credit a USD payment to a EUR invoice.');
    assertContainsValue('Manual review', $adapter->logs[count($adapter->logs) - 2]['status'], 'the reconciler must flag it for manual review.');
}

function test_whmcs_callback_retries_when_the_invoice_currency_is_unknown()
{
    // Fail closed without losing the payment: when WHMCS cannot say what
    // currency the invoice is in, nothing is booked and the row is left open,
    // so the redelivery (or the next cron run) books it once WHMCS answers.
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    unset($adapter->invoiceCurrencies[42]);
    $apiInvoice = array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100.00', 'currency' => 'USD'),
    );
    $calls = 0;
    $processor = new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use (&$calls, $apiInvoice) {
        $calls++;
        return new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
            new HttpResponse(200, json_encode($apiInvoice), array()),
        )));
    });
    $body = json_encode(whmcs_invoice_event('evt_paid_unknown_currency', 'invoice.paid', 'paid'));
    $signature = whmcs_signed_header('whsec_sandbox', $body, time());

    $first = $processor->handle($body, $signature, whmcs_gateway_params());

    assertSameValue(400, $first->statusCode(), 'an unknown invoice currency must be retried, not acknowledged.');
    assertSameValue(0, count($adapter->payments), 'nothing may be booked while the invoice currency is unknown.');
    assertSameValue('created', $store->findByWhmcsInvoiceId(42)['status'], 'the row must stay open for the retry.');

    $adapter->invoiceCurrencies[42] = 'USD';
    $second = $processor->handle($body, $signature, whmcs_gateway_params());

    assertSameValue(200, $second->statusCode(), 'the retry must go through once WHMCS answers.');
    assertSameValue(1, count($adapter->payments), 'the retry must book the payment exactly once.');
}

function test_whmcs_adapter_reads_the_invoice_currency_from_the_client()
{
    // GetInvoice has no currency field; the invoice is in its client's currency,
    // which GetClientsDetails reports as client.currency_code.
    $calls = array();
    $GLOBALS['paymos_whmcs_local_api'] = static function ($command, array $values) use (&$calls) {
        $calls[] = $command;
        if ($command === 'GetInvoice') {
            return array('result' => 'success', 'invoiceid' => 42, 'userid' => 77, 'total' => '100.00', 'status' => 'Unpaid');
        }
        if ($command === 'GetClientsDetails' && (int) $values['clientid'] === 77) {
            return array('result' => 'success', 'client' => array('id' => 77, 'currency' => 2, 'currency_code' => 'eur'));
        }

        return array('result' => 'error', 'message' => 'unexpected ' . $command);
    };

    assertSameValue('EUR', (new PaymosWhmcs\WhmcsAdapter())->invoiceCurrency(42), 'the invoice currency is the client currency code, upper-cased.');
    assertSameValue(array('GetInvoice', 'GetClientsDetails'), $calls, 'the client is found through the invoice.');
}

function test_whmcs_adapter_refuses_to_guess_the_invoice_currency()
{
    $GLOBALS['paymos_whmcs_local_api'] = static function ($command, array $values) {
        if ($command === 'GetInvoice') {
            return array('result' => 'success', 'invoiceid' => 42, 'userid' => 77, 'total' => '100.00', 'status' => 'Unpaid');
        }

        return array('result' => 'error', 'message' => 'Client Not Found');
    };

    $threw = false;
    try {
        (new PaymosWhmcs\WhmcsAdapter())->invoiceCurrency(42);
    } catch (RuntimeException $e) {
        $threw = true;
        assertContainsValue('Client Not Found', $e->getMessage(), 'the WHMCS error must reach the log.');
    }
    assertTrueValue($threw, 'an unknown client currency must throw, never fall back to the Paymos order currency.');
}

function test_whmcs_callback_holds_non_payable_invoice_statuses_and_allows_payment_pending()
{
    foreach (array('Cancelled', 'Draft', 'Refunded', 'Collections', '') as $blockedStatus) {
        $store = whmcs_store_with_invoice();
        $adapter = new FakeWhmcsAdapter();
        $adapter->invoices[42]['status'] = $blockedStatus;
        $event = whmcs_invoice_event('evt_status_' . ($blockedStatus === '' ? 'empty' : strtolower($blockedStatus)), 'invoice.paid', 'paid');
        $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
            new HttpResponse(200, json_encode($event['data']), array()),
        )));
        $body = json_encode($event);
        $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
            return $client;
        }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

        assertSameValue(400, $result->statusCode(), 'Non-payable status "' . $blockedStatus . '" must hold for review (400).');
        assertSameValue(0, count($adapter->payments), 'Non-payable status "' . $blockedStatus . '" must never call addInvoicePayment.');
        assertSameValue('created', $store->findByWhmcsInvoiceId(42)['status'], 'Held status must not mark snapshot paid.');
        $expectedLabel = 'Manual review: WHMCS invoice status is ' . ($blockedStatus === '' ? 'unknown' : strtolower($blockedStatus));
        assertSameValue($expectedLabel, $adapter->logs[count($adapter->logs) - 2]['status'], 'Review log must record exact WHMCS invoice status.');
    }

    // Payment Pending IS an allowed open payable status.
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $adapter->invoices[42]['status'] = 'Payment Pending';
    $event = whmcs_invoice_event('evt_status_pending', 'invoice.paid', 'paid');
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode($event['data']), array()),
    )));
    $body = json_encode($event);
    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(200, $result->statusCode(), 'Payment Pending invoice must allow automatic payment booking.');
    assertSameValue(1, count($adapter->payments), 'Payment Pending invoice must book payment once.');
}

function test_whmcs_callback_handles_deleted_invoice_without_calling_dying_check_invoice_id()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    unset($adapter->invoices[42]);
    $adapter->callbackHelpersDie = true;
    $events = new InMemoryEventStore();

    $body = json_encode(whmcs_invoice_event('evt_deleted_whmcs', 'invoice.paid', 'paid'));
    $sig = whmcs_signed_header('whsec_sandbox', $body, time());
    $processor = new CallbackProcessor($adapter, $store, $events);

    $first = $processor->handle($body, $sig, whmcs_gateway_params());
    assertSameValue(200, $first->statusCode(), 'Deleted WHMCS invoice webhook must return 200 cleanly without dying.');
    assertSameValue(0, count($adapter->payments), 'Deleted WHMCS invoice must not record payment.');
    assertSameValue(PaymosWhmcs\InvoiceStore::STATUS_WHMCS_INVOICE_MISSING, $store->findByWhmcsInvoiceId(42)['status'], 'Deleted WHMCS invoice row must be marked missing.');
    assertSameValue('Callback: WHMCS invoice not found', $adapter->logs[0]['status'], 'Deleted WHMCS invoice must log event payload.');

    $second = $processor->handle($body, $sig, whmcs_gateway_params());
    assertTrueValue($second->isDuplicate(), 'Deleted invoice event must be committed so redeliveries are deduplicated.');
}

function test_whmcs_cross_mode_webhook_and_reconciler_resolve_row_and_event_environment()
{
    // Admin mode is LIVE with NO live credentials configured, while a SANDBOX webhook arrives.
    PaymosWhmcs\Config::useConfigForTests(array(
        'environments' => array(
            'sandbox' => array(
                'base_url' => 'https://api.paymos.test',
                'api_key' => 'pk_test_only',
                'api_secret' => 'sk_test_only',
                'project_id' => 'prj_123',
                'webhook_secret' => 'whsec_sandbox_only',
            ),
        ),
    ));

    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $event = whmcs_invoice_event('evt_cross_mode', 'invoice.paid', 'paid');
    $client = new Client(new ClientConfig('pk_test_only', 'sk_test_only', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode($event['data']), array()),
    )));
    $body = json_encode($event);
    $params = array('paymentmethod' => 'paymosgateway', 'mode' => 'live');

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function ($env) use ($client) {
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox_only', $body, time()), $params);

    assertSameValue(200, $result->statusCode(), 'Sandbox webhook during live mode must acknowledge non-5xx without retry storm.');
    assertContainsValue('environment_mismatch', $result->body(), 'Sandbox webhook during live mode must report environment_mismatch.');
    assertSameValue(0, count($adapter->payments), 'Sandbox webhook during live mode must never book payment.');
    assertSameValue('created', $store->findByWhmcsInvoiceId(42)['status'], 'Blocked cross-mode webhook must not advance snapshot to paid.');
    assertContainsValue('environment_mismatch', $adapter->logs[0]['status'], 'Blocked cross-mode webhook must log manual review.');

    // Verify Config::fromParamsForAnyEnvironment() + direct client() resolution on both CallbackProcessor & Reconciler.
    $cbClientMethod = new ReflectionMethod(CallbackProcessor::class, 'client');
    if (\PHP_VERSION_ID < 80100) { $cbClientMethod->setAccessible(true); }
    $cbClient = $cbClientMethod->invoke(new CallbackProcessor($adapter, $store, new InMemoryEventStore()), 'sandbox', $params);
    assertTrueValue($cbClient instanceof Client, 'CallbackProcessor::client() must build sandbox Client even when mode=live is unconfigured.');

    $recClientMethod = new ReflectionMethod(PaymosWhmcs\Reconciler::class, 'client');
    if (\PHP_VERSION_ID < 80100) { $recClientMethod->setAccessible(true); }
    $recClient = $recClientMethod->invoke(new PaymosWhmcs\Reconciler($store, $adapter), 'sandbox', $params);
    assertTrueValue($recClient instanceof Client, 'Reconciler::client() must build sandbox Client even when mode=live is unconfigured.');
}

function test_whmcs_callback_rejects_missing_is_test_and_passes_env_and_invoice_id_to_reverse_verifier()
{
    // 1. Missing is_test (null) must be rejected fail-closed.
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $eventMissingTest = whmcs_invoice_event('evt_missing_istest', 'invoice.paid', 'paid');
    unset($eventMissingTest['data']['is_test']);
    $body = json_encode($eventMissingTest);
    $res = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))->handle(
        $body,
        whmcs_signed_header('whsec_sandbox', $body, time()),
        whmcs_gateway_params()
    );
    assertSameValue(400, $res->statusCode(), 'Webhook missing boolean is_test must be rejected.');
    assertSameValue(0, count($adapter->payments), 'Missing is_test must not record payment.');

    // 2. applyTrustedInvoice() must also enforce assertPayloadEnvironment().
    $threwEnv = false;
    try {
        $badInvoice = $eventMissingTest['data'];
        $badInvoice['is_test'] = false; // live flag for sandbox row
        (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))
            ->applyTrustedInvoice($badInvoice, $store->findByExternalOrderId('whmcs_42_0'), whmcs_gateway_params(), time());
    } catch (RuntimeException $e) {
        $threwEnv = true;
    }
    assertTrueValue($threwEnv, 'applyTrustedInvoice() must reject mismatched is_test environment.');

    // 3. Reverse verifier must reject API response whose is_test disagrees with environment.
    $store2 = whmcs_store_with_invoice();
    $adapter2 = new FakeWhmcsAdapter();
    $eventValid = whmcs_invoice_event('evt_reverse_env_mismatch', 'invoice.paid', 'paid');
    $apiWrongEnv = $eventValid['data'];
    $apiWrongEnv['is_test'] = false;
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode($apiWrongEnv), array()),
    )));
    $body2 = json_encode($eventValid);
    $res2 = (new CallbackProcessor($adapter2, $store2, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body2, whmcs_signed_header('whsec_sandbox', $body2, time()), whmcs_gateway_params());
    assertSameValue(400, $res2->statusCode(), 'Reverse verifier must reject API is_test mismatch.');
    assertSameValue(0, count($adapter2->payments), 'Reverse verifier environment mismatch must not credit payment.');
}

function test_whmcs_callback_logs_storage_exception_cause_without_leaking_in_http_body()
{
    $adapter = new FakeWhmcsAdapter();
    $adapter->lockError = new PaymosWhmcs\InfrastructureException(
        'WHMCS storage failed.',
        0,
        new PDOException('SQLSTATE[HY000]: inner cause secret')
    );
    $body = json_encode(whmcs_invoice_event('evt_cause_log', 'invoice.paid', 'paid'));
    $result = (new CallbackProcessor($adapter, whmcs_store_with_invoice(), new InMemoryEventStore()))->handle(
        $body,
        whmcs_signed_header('whsec_sandbox', $body, time()),
        whmcs_gateway_params()
    );

    assertSameValue(500, $result->statusCode(), 'Storage failure returns 500.');
    assertSameValue('Processing failed', $result->body(), 'HTTP body must never leak underlying PDO message.');
    assertSameValue('SQLSTATE[HY000]: inner cause secret', $adapter->logs[0]['data']['cause'], 'Admin gateway log must include previous exception message.');
}

function test_whmcs_callback_aborts_payment_when_invoice_lock_is_lost_during_reverse_verify()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $event = whmcs_invoice_event('evt_lock_lost', 'invoice.paid', 'paid');
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode($event['data']), array()),
    )));
    $body = json_encode($event);
    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client, $adapter) {
        // Simulate losing the MySQL session lock while reverse verification is in flight.
        $adapter->lockOwned = false;
        return $client;
    }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

    assertSameValue(500, $result->statusCode(), 'Lost lock before addInvoicePayment must fail closed with 500 for retry.');
    assertSameValue(0, count($adapter->payments), 'Lost lock must abort before calling addInvoicePayment.');
}

function test_whmcs_callback_rejects_negative_and_non_finite_fee_or_rate()
{
    $cases = array(
        array('currency' => 'USD', 'fee' => '-2.50'),
        array('currency' => 'USDT', 'fee' => '-1.00', 'exchange_rate' => '1'),
        array('currency' => 'USDT', 'fee' => '1.00', 'exchange_rate' => '-1'),
        array('currency' => 'USD', 'fee' => '1e400'),
        array('currency' => 'USDT', 'fee' => '1e308', 'exchange_rate' => '1e308'),
    );
    foreach ($cases as $idx => $paymentData) {
        $store = whmcs_store_with_invoice();
        $adapter = new FakeWhmcsAdapter();
        $event = whmcs_invoice_event('evt_bad_fee_' . $idx, 'invoice.paid', 'paid', array(
            'data' => array('payment' => $paymentData),
        ));
        $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
            new HttpResponse(200, json_encode($event['data']), array()),
        )));
        $body = json_encode($event);
        $res = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
            return $client;
        }))->handle($body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());

        assertSameValue(200, $res->statusCode(), 'Case ' . $idx . ': payment still applies with safe zero fee.');
        assertSameValue('0.00', $adapter->payments[0]['fee'], 'Case ' . $idx . ': negative or non-finite fee/rate must book 0.00.');
    }
}

function test_whmcs_callback_trims_or_defaults_empty_paymentmethod_gateway_name()
{
    foreach (array('   ' => 'paymosgateway', '' => 'paymosgateway', '  paymosgateway  ' => 'paymosgateway') as $raw => $expected) {
        $store = whmcs_store_with_invoice();
        $adapter = new FakeWhmcsAdapter();
        $body = json_encode(whmcs_invoice_event('evt_gw_' . md5($raw), 'invoice.confirming', 'confirming'));
        (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))->handle(
            $body,
            whmcs_signed_header('whsec_sandbox', $body, time()),
            whmcs_gateway_params(array('paymentmethod' => $raw))
        );
        assertSameValue($expected, $adapter->logs[0]['gateway'], 'paymentmethod "' . $raw . '" must normalize to "' . $expected . '".');
    }
}

function test_whmcs_callback_blocks_sandbox_settlement_when_active_mode_is_live()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $events = new InMemoryEventStore();
    $processor = new CallbackProcessor($adapter, $store, $events, static function () {
        throw new RuntimeException('Cross-env mismatch must block before reverse verification.');
    });

    $liveParams = whmcs_gateway_params(array('mode' => 'live'));
    $body = json_encode(whmcs_invoice_event('evt_sbx_in_live', 'invoice.paid', 'paid'));
    $sig = whmcs_signed_header('whsec_sandbox', $body, time());

    $first = $processor->handle($body, $sig, $liveParams);
    assertSameValue(200, $first->statusCode(), 'Sandbox paid in live mode must return non-5xx 200.');
    assertContainsValue('environment_mismatch', $first->body(), 'Response body must flag environment_mismatch.');
    assertSameValue(0, count($adapter->payments), 'Sandbox paid in live mode must NEVER call addInvoicePayment.');
    assertSameValue('Unpaid', $adapter->invoices[42]['status'], 'WHMCS invoice must stay Unpaid.');
    assertSameValue('created', $store->findByWhmcsInvoiceId(42)['status'], 'Snapshot must not be marked paid.');
    assertSameValue(1, count($adapter->logs), 'Mismatch must be logged once.');
    assertContainsValue('Manual review (environment_mismatch)', $adapter->logs[0]['status'], 'Log must mark manual review.');
    assertContainsValue('sandbox', $adapter->logs[0]['status'], 'Log note must identify attempt environment.');
    assertContainsValue('live', $adapter->logs[0]['status'], 'Log note must identify active environment.');

    // Redelivery of the same event is deduplicated (no retry storm or duplicate logs).
    $second = $processor->handle($body, $sig, $liveParams);
    assertSameValue(200, $second->statusCode(), 'Committed mismatch event deduplicates on retry.');
    assertTrueValue($second->isDuplicate(), 'Retry must be reported as duplicate.');
    assertSameValue(0, count($adapter->payments), 'Retry must never book payment.');

    // Non-settlement sandbox event while mode=live is ignored without mutating snapshot.
    $confirmingBody = json_encode(whmcs_invoice_event('evt_sbx_conf_in_live', 'invoice.confirming', 'confirming'));
    $confRes = $processor->handle($confirmingBody, whmcs_signed_header('whsec_sandbox', $confirmingBody, time()), $liveParams);
    assertSameValue(200, $confRes->statusCode(), 'Non-settlement mismatch must return 200.');
    assertSameValue('created', $store->findByWhmcsInvoiceId(42)['status'], 'Non-settlement mismatch must not mutate snapshot status.');

    // Direct applyTrustedInvoice() call also enforces active mode fail-closed.
    $invoice = whmcs_invoice_event('evt_direct', 'invoice.paid', 'paid')['data'];
    $applied = $processor->applyTrustedInvoice($invoice, $store->findByExternalOrderId('whmcs_42_0'), $liveParams, time());
    assertFalseValue($applied, 'applyTrustedInvoice() must block sandbox invoice when active mode is live.');
    assertSameValue(0, count($adapter->payments), 'applyTrustedInvoice() must never call addInvoicePayment on mismatch.');
}

function test_whmcs_callback_holds_live_settlement_when_active_mode_is_sandbox()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'whmcs_invoice_id' => 42,
        'paymos_invoice_id' => 'inv_live_99',
        'external_order_id' => 'whmcs_42_0',
        'environment' => 'live',
        'project_id' => 'prj_live_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_live_99',
        'status' => 'created',
        'renew_count' => 0,
    ));
    $adapter = new FakeWhmcsAdapter();
    $events = new InMemoryEventStore();
    $processor = new CallbackProcessor($adapter, $store, $events);

    $body = json_encode(whmcs_invoice_event('evt_live_in_sbx', 'invoice.paid', 'paid', array(
        'data' => array(
            'invoice_id' => 'inv_live_99',
            'project_id' => 'prj_live_123',
            'is_test' => false,
        ),
    )));
    $result = $processor->handle(
        $body,
        whmcs_signed_header('whsec_live', $body, time()),
        whmcs_gateway_params(array('mode' => 'sandbox'))
    );

    assertSameValue(200, $result->statusCode(), 'Live paid in sandbox mode must return non-5xx 200.');
    assertContainsValue('environment_mismatch', $result->body(), 'Live-in-sandbox response must report environment_mismatch.');
    assertSameValue(0, count($adapter->payments), 'Live payment while mode=sandbox must not auto-settle.');
    assertSameValue('Unpaid', $adapter->invoices[42]['status'], 'WHMCS invoice must remain Unpaid (not failed/cancelled).');
    assertSameValue('created', $store->findByWhmcsInvoiceId(42)['status'], 'Snapshot must remain open for review/recovery.');
    assertContainsValue('Manual review (environment_mismatch)', $adapter->logs[0]['status'], 'Live-in-sandbox must record manual review note.');
    assertContainsValue('inv_live_99', $adapter->logs[0]['status'], 'Review note must name the live Paymos invoice.');
}

function test_whmcs_callback_rejects_non_boolean_is_test_values()
{
    foreach (array('null' => null, 'string_true' => 'true', 'int_one' => 1, 'int_zero' => 0) as $label => $badIsTest) {
        $store = whmcs_store_with_invoice();
        $adapter = new FakeWhmcsAdapter();
        $event = whmcs_invoice_event('evt_bad_bool_' . $label, 'invoice.paid', 'paid');
        $event['data']['is_test'] = $badIsTest;
        $body = json_encode($event);

        $res = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))->handle(
            $body,
            whmcs_signed_header('whsec_sandbox', $body, time()),
            whmcs_gateway_params()
        );

        assertSameValue(400, $res->statusCode(), $label . ': non-boolean is_test must be rejected with 400.');
        assertSameValue(0, count($adapter->payments), $label . ': non-boolean is_test must never book payment.');
    }
}

function test_whmcs_callback_accepts_dashboard_refund_with_200_dedup_and_idempotent_audit_note()
{
    $f = whmcs_refund_fixture();
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $events = new InMemoryEventStore();
    $params = whmcs_gateway_params();
    $refundAdapter = new PaymosWhmcs\RefundAdapter(
        $params,
        $f->store,
        static function () { throw new RuntimeException('Dashboard refund must not make HTTP calls.'); },
        $f->native,
        static function () use ($f) { return (array) $f->config; },
        static function () {},
        $adapter,
        $store
    );
    $processor = new CallbackProcessor($adapter, $store, $events, null, $refundAdapter);

    $payload = array(
        'event_id' => 'evt_whmcs_dash_refund_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1709000000,
        'data' => array(
            'type' => 'refund',
            'withdrawal_id' => 'wd_dash_whmcs_1',
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'is_test' => true,
            'status' => 'completed',
            'external_order_id' => 'dashboard_foreign_whmcs',
        ),
    );
    $body = json_encode($payload);
    $sig = whmcs_signed_header('whsec_sandbox', $body, time());

    $first = $processor->handle($body, $sig, $params);
    assertSameValue(200, $first->statusCode(), 'Dashboard refund without local intent must return HTTP 200 OK instead of 409.');
    assertFalseValue($first->isDuplicate(), 'First Dashboard refund delivery is not a duplicate.');
    assertSameValue(0, count($adapter->payments), 'Dashboard refund must not record invoice payment.');
    assertSameValue(0, count($f->native->commands), 'Dashboard refund must not invoke native money commands.');
    assertSameValue(0, count($f->db->intents), 'Dashboard refund must not create a local refund intent.');
    assertSameValue(1, count($adapter->logs), 'Dashboard refund must log one audit entry.');
    assertContainsValue('[paymos-dashboard-refund:wd_dash_whmcs_1]', $adapter->logs[0]['status'], 'Audit log must include Dashboard refund marker.');
    assertContainsValue('#42', $adapter->logs[0]['status'], 'Audit log must identify WHMCS invoice #42.');

    $second = $processor->handle($body, $sig, $params);
    assertSameValue(200, $second->statusCode(), 'Replayed Dashboard refund must return HTTP 200 OK.');
    assertTrueValue($second->isDuplicate(), 'Replayed Dashboard refund must be deduplicated as committed.');
    assertSameValue(2, count($adapter->logs), 'Only the standard Duplicate log entry is appended on replay.');
    assertSameValue('Duplicate', $adapter->logs[1]['status'], 'Second log is standard duplicate marker.');

    // Distinct event for same withdrawal_id also returns 200 without duplicating the audit note.
    $payload['event_id'] = 'evt_whmcs_dash_refund_2';
    $payload['event_type'] = 'withdrawal.processing';
    $body2 = json_encode($payload);
    $third = $processor->handle($body2, whmcs_signed_header('whsec_sandbox', $body2, time()), $params);
    assertSameValue(200, $third->statusCode(), 'Distinct event for same withdrawal_id returns HTTP 200 OK.');
    assertSameValue(2, count($adapter->logs), 'Audit note must be idempotent per withdrawal_id across event types.');

    // Mismatched is_test fails closed with 400 and does not commit dedup.
    $badEnv = $payload;
    $badEnv['event_id'] = 'evt_whmcs_dash_bad_env';
    $badEnv['data']['is_test'] = false;
    $badEnvBody = json_encode($badEnv);
    $badEnvSig = whmcs_signed_header('whsec_sandbox', $badEnvBody, time());
    assertSameValue(400, $processor->handle($badEnvBody, $badEnvSig, $params)->statusCode(), 'Mismatched is_test must fail closed with 400.');
    assertSameValue(400, $processor->handle($badEnvBody, $badEnvSig, $params)->statusCode(), 'Rejected mismatch must not commit dedup.');
}
