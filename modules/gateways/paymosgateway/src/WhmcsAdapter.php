<?php

declare(strict_types=1);

namespace PaymosWhmcs;

final class WhmcsAdapter implements WhmcsAdapterInterface
{
    /** @var array<int, array{pdo: object, name: string}> */
    private $activeLocks = array();

    /**
     * Build a MySQL named lock key (<= 64 chars) namespaced by the current DB
     * name so multiple WHMCS databases sharing one MySQL server never collide.
     *
     * @param object|null $pdo
     * @param int|string  $invoiceId
     */
    public static function invoiceLockName($pdo, $invoiceId): string
    {
        $dbName = '';
        if (is_object($pdo)) {
            try {
                if (method_exists($pdo, 'query')) {
                    $stmt = $pdo->query('SELECT DATABASE()');
                    if ($stmt !== false && $stmt !== null) {
                        $value = $stmt->fetchColumn();
                        if (is_scalar($value)) {
                            $dbName = trim((string) $value);
                        }
                    }
                } elseif (method_exists($pdo, 'prepare')) {
                    $stmt = $pdo->prepare('SELECT DATABASE()');
                    if ($stmt && $stmt->execute(array())) {
                        $value = $stmt->fetchColumn();
                        if (is_scalar($value)) {
                            $dbName = trim((string) $value);
                        }
                    }
                }
            } catch (\Throwable $e) {
                $dbName = '';
            }
        }

        $scope = substr(hash('sha256', $dbName), 0, 16);
        $key = 'paymos-whmcs:' . $scope . ':' . (int) $invoiceId;
        if (strlen($key) > 64) {
            $key = 'paymos-whmcs:' . substr(hash('sha256', $dbName . ':' . (int) $invoiceId), 0, 48);
        }

        return $key;
    }

    public function withInvoiceLock($invoiceId, callable $action)
    {
        if (!class_exists('\\WHMCS\\Database\\Capsule')) {
            throw new InfrastructureException('WHMCS database is unavailable.');
        }
        // Named locks belong to one MySQL session. Always use the same writer
        // PDO, including on WHMCS installations with read replicas configured.
        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        $invoiceId = (int) $invoiceId;
        $name = self::invoiceLockName($pdo, $invoiceId);
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $acquire->execute(array($name));
        $acquired = $acquire->fetchColumn();
        if ($acquired === null || $acquired === false) {
            throw new InfrastructureException('WHMCS invoice lock could not be acquired.');
        }
        if ((int) $acquired !== 1) {
            throw new InvoiceBusyException('WHMCS invoice payment is being processed; retry later.');
        }
        $this->activeLocks[$invoiceId] = array('pdo' => $pdo, 'name' => $name);
        try {
            return $action();
        } finally {
            unset($this->activeLocks[$invoiceId]);
            try {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute(array($name));
            } catch (\Throwable $releaseError) {
                // Preserve the original result or failure when releasing the lock fails.
            }
        }
    }

    public function assertInvoiceLockOwned($invoiceId)
    {
        $invoiceId = (int) $invoiceId;
        if (!isset($this->activeLocks[$invoiceId])) {
            throw new InfrastructureException('WHMCS invoice lock is not held.');
        }
        $entry = $this->activeLocks[$invoiceId];
        $check = $entry['pdo']->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
        if (!$check || !$check->execute(array($entry['name'])) || (int) $check->fetchColumn() !== 1) {
            throw new InfrastructureException('WHMCS invoice lock was lost before payment recording.');
        }
    }

    public function checkInvoiceId($invoiceId, $gatewayModuleName)
    {
        if (!function_exists('checkCbInvoiceID')) {
            throw new InfrastructureException('WHMCS callback invoice helper is unavailable.');
        }

        return checkCbInvoiceID($invoiceId, $gatewayModuleName);
    }

    public function checkTransactionId($transactionId)
    {
        if (!function_exists('checkCbTransID')) {
            throw new InfrastructureException('WHMCS callback transaction helper is unavailable.');
        }

        return checkCbTransID($transactionId);
    }

    public function addInvoicePayment($invoiceId, $transactionId, $paymentAmount, $paymentFee, $gatewayModuleName)
    {
        if (!function_exists('addInvoicePayment')) {
            throw new InfrastructureException('WHMCS add invoice payment helper is unavailable.');
        }

        if ($gatewayModuleName === 'paymosgateway') {
            return RefundWriteGuard::withPayment($invoiceId, static function () use ($invoiceId, $transactionId, $paymentAmount, $paymentFee, $gatewayModuleName) {
                return addInvoicePayment($invoiceId, $transactionId, $paymentAmount, $paymentFee, $gatewayModuleName);
            });
        }
        return addInvoicePayment($invoiceId, $transactionId, $paymentAmount, $paymentFee, $gatewayModuleName);
    }

    public function logTransaction($gatewayModuleName, array $data, $status)
    {
        if (function_exists('logTransaction')) {
            logTransaction($gatewayModuleName, $data, $status);
        }
    }

    public function getInvoice($invoiceId)
    {
        if (!function_exists('localAPI')) {
            throw new InfrastructureException('WHMCS local API is unavailable.');
        }

        $response = localAPI('GetInvoice', array('invoiceid' => (int) $invoiceId));
        if (!is_array($response)) {
            throw new InfrastructureException('WHMCS GetInvoice returned no response.');
        }
        if (!isset($response['result']) || $response['result'] === 'success') {
            return $response;
        }

        // developers.whmcs.com/api-reference/getinvoice/ documents one error
        // response, "Invoice ID Not Found" — the only answer that says the
        // invoice is gone. A database or API failure says nothing about it.
        $message = isset($response['message']) && is_scalar($response['message']) ? trim((string) $response['message']) : '';
        if (strcasecmp($message, 'Invoice ID Not Found') === 0) {
            return array();
        }

        throw new InfrastructureException('WHMCS GetInvoice failed: ' . ($message !== '' ? $message : 'no message'));
    }

    public function invoiceCurrency($invoiceId)
    {
        // GetInvoice names the client (userid); GetClientsDetails names the
        // client's currency (client.currency_code). The invoice is kept in it.
        $invoice = $this->getInvoice($invoiceId);
        $clientId = isset($invoice['userid']) && is_scalar($invoice['userid']) ? (int) $invoice['userid'] : 0;
        if ($clientId <= 0) {
            throw new InfrastructureException('WHMCS invoice ' . (int) $invoiceId . ' could not be read to find its currency.');
        }
        if (!function_exists('localAPI')) {
            throw new InfrastructureException('WHMCS local API is unavailable.');
        }

        $response = localAPI('GetClientsDetails', array('clientid' => $clientId));
        if (!is_array($response) || !isset($response['result']) || $response['result'] !== 'success') {
            $message = is_array($response) && isset($response['message']) && is_scalar($response['message'])
                ? (string) $response['message']
                : 'no response';
            throw new InfrastructureException('WHMCS GetClientsDetails failed: ' . $message);
        }

        $sources = array(
            isset($response['client']) && is_array($response['client']) ? $response['client'] : array(),
            $response,
        );
        foreach ($sources as $source) {
            if (isset($source['currency_code']) && is_scalar($source['currency_code']) && trim((string) $source['currency_code']) !== '') {
                return strtoupper(trim((string) $source['currency_code']));
            }
        }

        throw new InfrastructureException('WHMCS did not report the currency of client ' . $clientId . '.');
    }

    public function transactionExists($transactionId)
    {
        if (!class_exists('\\WHMCS\\Database\\Capsule')) {
            throw new InfrastructureException('WHMCS database is unavailable.');
        }

        // tblaccounts is where addInvoicePayment() books the transaction and
        // where checkCbTransID() looks for it.
        return \WHMCS\Database\Capsule::table('tblaccounts')
            ->where('transid', (string) $transactionId)
            ->exists();
    }
}
