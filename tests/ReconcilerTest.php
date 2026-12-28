<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use PaymosWhmcs\InMemoryInvoiceStore;
use PaymosWhmcs\Reconciler;

function test_whmcs_reconciler_applies_missed_paid_invoice()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            // Server trims trailing zeros: snapshot stored "100.00", API returns "100".
            // The reconciler must treat these as equal (decimal-safe), not skip the
            // invoice on a raw string mismatch.
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100', 'currency' => 'USD'),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    $count = (new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(whmcs_gateway_params(), 1709000000);

    assertSameValue(1, $count, 'reconciler must apply one missed paid invoice.');
    assertSameValue(1, count($adapter->payments), 'reconciler must add WHMCS payment.');
    assertSameValue('paymos_inv_123_reconcile_inv_123_paid', $adapter->payments[0]['transaction_id'], 'reconcile transaction id must be deterministic.');
    assertSameValue('paid', $store->findByWhmcsInvoiceId(42)['status'], 'reconciler must update stored status.');
}

function test_whmcs_reconciler_skips_snapshot_mismatch()
{
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '80.00', 'currency' => 'USD'),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    $count = (new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(whmcs_gateway_params(), 1709000000);

    assertSameValue(0, $count, 'reconciler must skip invoice when API snapshot mismatches local snapshot.');
    assertSameValue(0, count($adapter->payments), 'snapshot mismatch must not add WHMCS payment.');
}

function test_whmcs_reconciler_never_calls_the_dying_callback_helpers()
{
    // BUG-104: WHMCS invoice #42 was deleted after its Paymos invoice was
    // created. The reconciler runs inside AfterCronJob, where checkCbInvoiceID()
    // would die() and take the whole cron (and every later hook) with it. It
    // must look the invoice up without the callback helpers, close the orphaned
    // row, and go on to the next row.
    $store = new InMemoryInvoiceStore();
    foreach (array(42 => 'inv_deleted', 43 => 'inv_live') as $whmcsId => $paymosId) {
        $store->save(array(
            'whmcs_invoice_id' => $whmcsId,
            'paymos_invoice_id' => $paymosId,
            'external_order_id' => 'whmcs_' . $whmcsId . '_0',
            'environment' => 'sandbox',
            'project_id' => 'prj_123',
            'amount' => '100.00',
            'currency' => 'USD',
            'payment_url' => 'https://checkout.paymos.test/' . $paymosId,
            'status' => 'awaiting_client',
            'renew_count' => 0,
        ));
    }
    $adapter = new FakeWhmcsAdapter();
    unset($adapter->invoices[42]);
    $adapter->invoices[43] = array('invoiceid' => '43', 'total' => '100.00', 'balance' => '100.00', 'status' => 'Unpaid');
    $adapter->callbackHelpersDie = true;

    $apiInvoice = static function ($invoiceId, $whmcsId) {
        return new HttpResponse(200, json_encode(array(
            'invoice_id' => $invoiceId,
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_' . $whmcsId . '_0', 'amount' => '100', 'currency' => 'USD'),
        )), array());
    };
    $transport = new MockTransport(array($apiInvoice('inv_deleted', 42), $apiInvoice('inv_live', 43)));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    $count = (new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(whmcs_gateway_params(), 1709000000);

    assertSameValue(1, $count, 'the live invoice after the orphan must still be reconciled.');
    assertSameValue(1, count($adapter->payments), 'only the live invoice may receive a payment.');
    assertSameValue(43, $adapter->payments[0]['invoice_id'], 'the payment must land on the live invoice.');
    assertSameValue(
        PaymosWhmcs\InvoiceStore::STATUS_WHMCS_INVOICE_MISSING,
        $store->findByWhmcsInvoiceId(42)['status'],
        'the orphaned row must be closed so the next cron run skips it.'
    );
    assertSameValue(0, count($store->findUnpaidRecent(50, 0)), 'closed and paid rows must drop out of the reconcile window.');
}

function test_whmcs_reconciler_skips_a_payment_whmcs_already_booked()
{
    // The transaction id is already in tblaccounts (a webhook booked it). The
    // reconciler must not add it twice — and must learn that without
    // checkCbTransID(), which dies on a known id.
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $adapter->callbackHelpersDie = true;
    $adapter->transactions['paymos_inv_123_reconcile_inv_123_paid'] = true;
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100', 'currency' => 'USD'),
        )), array()),
    )));

    $count = (new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(whmcs_gateway_params(), 1709000000);

    assertSameValue(0, $count, 'an already-booked transaction is not a new reconcile.');
    assertSameValue(0, count($adapter->payments), 'an already-booked transaction must not be added again.');
}

/**
 * BUG-159: run the reconciler against the REAL WhmcsAdapter, with localAPI
 * answering GetInvoice the way $getInvoice says.
 */
function whmcs_reconcile_with_local_api(callable $getInvoice)
{
    $GLOBALS['paymos_whmcs_local_api'] = static function ($command, array $values) use ($getInvoice) {
        return $command === 'GetInvoice'
            ? $getInvoice((int) $values['invoiceid'])
            : array('result' => 'error', 'message' => 'unexpected ' . $command);
    };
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
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100', 'currency' => 'USD'),
        )), array()),
    )));

    (new Reconciler($store, new PaymosWhmcs\WhmcsAdapter(), static function () use ($client) {
        return $client;
    }))->run(whmcs_gateway_params(), 1709000000);

    return $store;
}

function test_whmcs_reconciler_keeps_the_row_when_get_invoice_fails()
{
    // BUG-159: a GetInvoice failure that is not "Invoice ID Not Found" says
    // nothing about the invoice. The row must stay for the next cron run, not be
    // closed for good as a deleted invoice.
    $store = whmcs_reconcile_with_local_api(static function ($invoiceId) {
        return array('result' => 'error', 'message' => 'SQLSTATE[HY000] [2002] Connection refused');
    });

    assertSameValue('awaiting_client', $store->findByWhmcsInvoiceId(42)['status'], 'a transient GetInvoice error must not close the row.');
    assertSameValue(1, count($store->findUnpaidRecent(50, 0)), 'the row must stay in the reconcile window.');
}

function test_whmcs_reconciler_closes_the_row_only_on_invoice_id_not_found()
{
    // The one documented GetInvoice error: the invoice is gone.
    $store = whmcs_reconcile_with_local_api(static function ($invoiceId) {
        return array('result' => 'error', 'message' => 'Invoice ID Not Found');
    });

    assertSameValue(
        PaymosWhmcs\InvoiceStore::STATUS_WHMCS_INVOICE_MISSING,
        $store->findByWhmcsInvoiceId(42)['status'],
        'a deleted WHMCS invoice must still close the row.'
    );
}

function test_whmcs_adapter_get_invoice_tells_not_found_from_a_failure()
{
    $responses = array(
        42 => array('result' => 'success', 'invoiceid' => 42, 'userid' => 77, 'total' => '100.00', 'status' => 'Unpaid'),
        43 => array('result' => 'error', 'message' => 'Invoice ID Not Found'),
        44 => array('result' => 'error', 'message' => 'Unable to connect to database'),
        45 => array('result' => 'error'),
    );
    $GLOBALS['paymos_whmcs_local_api'] = static function ($command, array $values) use ($responses) {
        return $responses[(int) $values['invoiceid']];
    };
    $adapter = new PaymosWhmcs\WhmcsAdapter();

    assertSameValue('100.00', $adapter->getInvoice(42)['total'], 'a found invoice is returned as is.');
    assertSameValue(array(), $adapter->getInvoice(43), '"Invoice ID Not Found" means no such invoice.');
    foreach (array(44, 45) as $invoiceId) {
        $threw = false;
        try {
            $adapter->getInvoice($invoiceId);
        } catch (RuntimeException $e) {
            $threw = true;
        }
        assertTrueValue($threw, 'any other GetInvoice error must throw, never read as a deleted invoice (#' . $invoiceId . ').');
    }
}

function test_whmcs_reconciler_silently_skips_open_awaiting_client_without_snapshot_mismatch_log()
{
    foreach (array('awaiting_client', 'pending', 'created') as $openStatus) {
        $store = whmcs_store_with_invoice();
        $adapter = new FakeWhmcsAdapter();
        $transport = new MockTransport(array(
            new HttpResponse(200, json_encode(array(
                'invoice_id' => 'inv_123',
                'project_id' => 'prj_123',
                'status' => $openStatus,
                'is_test' => true,
                'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100', 'currency' => 'USD'),
            )), array()),
        ));
        $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

        $count = (new Reconciler($store, $adapter, static function () use ($client) {
            return $client;
        }))->run(whmcs_gateway_params(), 1709000000);

        assertSameValue(0, $count, $openStatus . ': open invoice must return 0 reconciled payments.');
        assertSameValue(0, count($adapter->payments), $openStatus . ': open invoice must not add WHMCS payment.');
        assertSameValue(0, count($adapter->logs), $openStatus . ': open invoice must not log Snapshot mismatch in tblgatewaylog.');
    }

    // Real amount/currency mismatches must still log Snapshot mismatch.
    $mismatchCases = array(
        'amount' => array('amount' => '80.00', 'currency' => 'USD'),
        'currency' => array('amount' => '100.00', 'currency' => 'EUR'),
    );
    foreach ($mismatchCases as $label => $orderOverrides) {
        $store = whmcs_store_with_invoice();
        $adapter = new FakeWhmcsAdapter();
        $transport = new MockTransport(array(
            new HttpResponse(200, json_encode(array(
                'invoice_id' => 'inv_123',
                'project_id' => 'prj_123',
                'status' => 'awaiting_client',
                'is_test' => true,
                'order' => array(
                    'external_id' => 'whmcs_42_0',
                    'amount' => $orderOverrides['amount'],
                    'currency' => $orderOverrides['currency'],
                ),
            )), array()),
        ));
        $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

        $count = (new Reconciler($store, $adapter, static function () use ($client) {
            return $client;
        }))->run(whmcs_gateway_params(), 1709000000);

        assertSameValue(0, $count, $label . ' mismatch must skip reconciliation.');
        assertSameValue(1, count($adapter->logs), $label . ' mismatch must still log Snapshot mismatch.');
        assertSameValue('Snapshot mismatch', $adapter->logs[0]['status'], $label . ' mismatch log status must be Snapshot mismatch.');
    }
}

function test_whmcs_reconciler_snapshot_fails_closed_on_missing_fields_invoice_id_or_is_test()
{
    $validApi = array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100', 'currency' => 'USD'),
    );

    $badPayloads = array(
        'missing_invoice_id' => array_diff_key($validApi, array('invoice_id' => true)),
        'wrong_invoice_id' => array_merge($validApi, array('invoice_id' => 'inv_other')),
        'empty_project_id' => array_merge($validApi, array('project_id' => '')),
        'missing_external_id' => array_merge($validApi, array('order' => array('amount' => '100', 'currency' => 'USD'))),
        'empty_amount' => array_merge($validApi, array('order' => array('external_id' => 'whmcs_42_0', 'amount' => '', 'currency' => 'USD'))),
        'empty_currency' => array_merge($validApi, array('order' => array('external_id' => 'whmcs_42_0', 'amount' => '100', 'currency' => ''))),
        'missing_is_test' => array_diff_key($validApi, array('is_test' => true)),
        'string_is_test' => array_merge($validApi, array('is_test' => 'true')),
        'wrong_is_test' => array_merge($validApi, array('is_test' => false)),
    );

    foreach ($badPayloads as $label => $apiPayload) {
        $store = whmcs_store_with_invoice();
        $adapter = new FakeWhmcsAdapter();
        $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
            new HttpResponse(200, json_encode($apiPayload), array()),
        )));

        $count = (new Reconciler($store, $adapter, static function () use ($client) {
            return $client;
        }))->run(whmcs_gateway_params(), 1709000000);

        assertSameValue(0, $count, $label . ': must fail closed without applying payment.');
        assertSameValue(0, count($adapter->payments), $label . ': must not call addInvoicePayment.');
        assertSameValue(1, count($adapter->logs), $label . ': must log Snapshot mismatch.');
        assertSameValue('Snapshot mismatch', $adapter->logs[0]['status'], $label . ': log status must be Snapshot mismatch.');
    }
}

function test_whmcs_reconciler_excludes_creating_rows_from_window_and_synthesizes_paid_late()
{
    // 1. STATUS_CREATING rows are excluded from findUnpaidRecent() in both InMemoryInvoiceStore and InvoiceStore (Capsule).
    foreach (array(new InMemoryInvoiceStore(), new PaymosWhmcs\InvoiceStore()) as $store) {
        FakeWhmcsCapsuleState::reset();
        $store->save(array(
            'whmcs_invoice_id' => 10,
            'paymos_invoice_id' => 'pending:whmcs_10_0',
            'external_order_id' => 'whmcs_10_0',
            'environment' => 'sandbox',
            'project_id' => 'prj_123',
            'amount' => '50.00',
            'currency' => 'USD',
            'payment_url' => '',
            'status' => PaymosWhmcs\GatewayLink::STATUS_CREATING,
            'renew_count' => 0,
        ));
        $store->save(array(
            'whmcs_invoice_id' => 42,
            'paymos_invoice_id' => 'inv_open',
            'external_order_id' => 'whmcs_42_0',
            'environment' => 'sandbox',
            'project_id' => 'prj_123',
            'amount' => '100.00',
            'currency' => 'USD',
            'payment_url' => 'https://checkout.paymos.test/inv_open',
            'status' => 'awaiting_client',
            'renew_count' => 0,
        ));
        $recent = $store->findUnpaidRecent(1, time() - 3600);
        assertSameValue(1, count($recent), 'findUnpaidRecent(1) must return the real open invoice, not be starved by creating rows.');
        assertSameValue('inv_open', $recent[0]['paymos_invoice_id'], 'findUnpaidRecent() must exclude STATUS_CREATING.');
    }

    // 2. Reconciler detects paid_late_at on an expired invoice and synthesizes invoice.paid_late without booking payment.
    $store = whmcs_store_with_invoice();
    $adapter = new FakeWhmcsAdapter();
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'expired',
            'is_test' => true,
            'paid_late_at' => 1777978800,
            'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100', 'currency' => 'USD'),
        )), array()),
    )));

    $count = (new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(whmcs_gateway_params(), 1709000000);

    assertSameValue(0, $count, 'paid_late reconciliation must not book an automatic payment.');
    assertSameValue(0, count($adapter->payments), 'paid_late reconciliation must never call addInvoicePayment.');
    $row = $store->findByWhmcsInvoiceId(42);
    assertSameValue('reconcile_inv_123_paid_late', $row['paid_late_noted'], 'paid_late reconciliation must persist paid_late_noted.');
    assertSameValue('expired', $row['status'], 'paid_late reconciliation must also close the row with its terminal unpaid status.');
    assertContainsValue('Paymos: the customer finished paying for this order after the invoice closed.', $adapter->logs[0]['status'], 'paid_late reconciliation must write the manual-review log note.');
}

function test_whmcs_reconciler_blocks_cross_environment_rows_in_live_and_sandbox_modes()
{
    // 1. Sandbox row must NEVER settle when WHMCS gateway mode is switched to live.
    $sandboxStore = whmcs_store_with_invoice();
    $sandboxAdapter = new FakeWhmcsAdapter();
    $apiCalled = false;
    $countLive = (new Reconciler($sandboxStore, $sandboxAdapter, static function () use (&$apiCalled) {
        $apiCalled = true;
        return new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
            new HttpResponse(200, json_encode(array(
                'invoice_id' => 'inv_123',
                'project_id' => 'prj_123',
                'status' => 'paid',
                'is_test' => true,
                'order' => array('external_id' => 'whmcs_42_0', 'amount' => '100', 'currency' => 'USD'),
            )), array()),
        )));
    }))->run(whmcs_gateway_params(array('mode' => 'live')), 1709000000);

    assertSameValue(0, $countLive, 'Reconciler in live mode must apply 0 sandbox rows.');
    assertFalseValue($apiCalled, 'Reconciler in live mode must skip mismatched sandbox rows before API lookup.');
    assertSameValue(0, count($sandboxAdapter->payments), 'Reconciler in live mode must never call addInvoicePayment for sandbox rows.');
    assertSameValue('created', $sandboxStore->findByWhmcsInvoiceId(42)['status'], 'Sandbox row must remain non-paid.');
    assertSameValue(1, count($sandboxAdapter->logs), 'Reconciler must log environment_mismatch review note.');
    assertContainsValue('environment_mismatch', $sandboxAdapter->logs[0]['status'], 'Log status must record environment_mismatch.');

    // 2. Live row must NEVER auto-settle when WHMCS gateway mode is temporarily switched to sandbox.
    $liveStore = new InMemoryInvoiceStore();
    $liveStore->save(array(
        'whmcs_invoice_id' => 42,
        'paymos_invoice_id' => 'inv_live_42',
        'external_order_id' => 'whmcs_42_0',
        'environment' => 'live',
        'project_id' => 'prj_live_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_live_42',
        'status' => 'created',
        'renew_count' => 0,
    ));
    $liveAdapter = new FakeWhmcsAdapter();
    $countSandbox = (new Reconciler($liveStore, $liveAdapter, static function () {
        throw new RuntimeException('Mismatched live row must be skipped in sandbox mode.');
    }))->run(whmcs_gateway_params(array('mode' => 'sandbox')), 1709000000);

    assertSameValue(0, $countSandbox, 'Reconciler in sandbox mode must apply 0 live rows.');
    assertSameValue(0, count($liveAdapter->payments), 'Reconciler in sandbox mode must never auto-pay live rows.');
    assertSameValue('created', $liveStore->findByWhmcsInvoiceId(42)['status'], 'Live row must stay open in sandbox mode.');
    assertContainsValue('environment_mismatch', $liveAdapter->logs[0]['status'], 'Live-in-sandbox reconcile must log environment_mismatch.');
}
