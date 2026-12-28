<?php

declare(strict_types=1);

namespace PaymosWhmcs;

use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\StatusMapper;

final class InvoiceStore implements InvoiceStoreInterface
{
    /**
     * Row status for a Paymos invoice whose WHMCS invoice no longer exists
     * (deleted by the admin). Not a Paymos status: it only closes the row so the
     * reconciler stops fetching it.
     */
    public const STATUS_WHMCS_INVOICE_MISSING = 'whmcs_invoice_missing';

    /**
     * Row statuses the reconciler never needs to fetch again: the five final
     * Paymos statuses plus the orphan marker above.
     *
     * @return array<int, string>
     */
    public static function closedStatuses()
    {
        return array('paid', 'paid_over', 'underpaid', 'expired', 'cancelled', self::STATUS_WHMCS_INVOICE_MISSING,
            GatewayLink::STATUS_CREATE_FAILED);
    }

    /**
     * Statuses excluded from the reconciliation query, including pending create
     * intents so they cannot starve real open invoices out of the query limit.
     *
     * @return array<int, string>
     */
    public static function nonReconcilableStatuses()
    {
        return array_merge(self::closedStatuses(), array(GatewayLink::STATUS_CREATING));
    }

    /** @var InMemoryInvoiceStore|null */
    private $fallback;

    public function findByWhmcsInvoiceId($invoiceId)
    {
        if (!$this->hasCapsule()) {
            return $this->fallback()->findByWhmcsInvoiceId($invoiceId);
        }

        $query = \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
            ->where('whmcs_invoice_id', (int) $invoiceId)
            ->orderBy('id', 'desc');
        if (method_exists($query, 'useWritePdo')) {
            $query->useWritePdo();
        }
        $row = $query->first();

        return $this->toArray($row);
    }

    public function findPaidLateByWhmcsInvoiceId($invoiceId, ?string $environment = null)
    {
        if (!$this->hasCapsule()) {
            return $this->fallback()->findPaidLateByWhmcsInvoiceId($invoiceId, $environment);
        }

        $normalizedEnvironment = null;
        if ($environment !== null) {
            $normalizedEnvironment = EnvironmentGuard::normalize($environment);
            if ($normalizedEnvironment === '') {
                return null;
            }
        }

        $query = \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
            ->where('whmcs_invoice_id', (int) $invoiceId)
            ->whereNotNull('paid_late_noted')
            ->where('paid_late_noted', '<>', '');
        if ($normalizedEnvironment !== null) {
            $query->where('environment', $normalizedEnvironment);
        }
        $query->orderBy('id', 'desc');
        if (method_exists($query, 'useWritePdo')) {
            $query->useWritePdo();
        }
        $row = $query->first();

        return $this->toArray($row);
    }

    public function findByExternalOrderId($externalOrderId)
    {
        if (!$this->hasCapsule()) {
            return $this->fallback()->findByExternalOrderId($externalOrderId);
        }

        $query = \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
            ->where('external_order_id', (string) $externalOrderId);
        if (method_exists($query, 'useWritePdo')) {
            $query->useWritePdo();
        }
        $row = $query->first();

        return $this->toArray($row);
    }

    public function save(array $row)
    {
        if (!$this->hasCapsule()) {
            $this->fallback()->save($row);
            return;
        }

        $now = date('Y-m-d H:i:s');
        $data = array(
            'whmcs_invoice_id' => (int) $row['whmcs_invoice_id'],
            'paymos_invoice_id' => (string) $row['paymos_invoice_id'],
            'external_order_id' => (string) $row['external_order_id'],
            'environment' => (string) $row['environment'],
            'project_id' => (string) $row['project_id'],
            'amount' => (string) $row['amount'],
            'invoice_total' => isset($row['invoice_total']) ? (string) $row['invoice_total'] : '',
            'currency' => strtoupper((string) $row['currency']),
            'payment_url' => (string) $row['payment_url'],
            'status' => (string) $row['status'],
            'renew_count' => isset($row['renew_count']) ? (int) $row['renew_count'] : 0,
            'updated_at' => $now,
        );
        // Written only by the callback that set it; other saves leave the marker alone.
        if (array_key_exists('paid_late_noted', $row)) {
            $data['paid_late_noted'] = $row['paid_late_noted'] === null ? null : (string) $row['paid_late_noted'];
        }

        $existingQuery = \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
            ->where('external_order_id', $data['external_order_id']);
        if (method_exists($existingQuery, 'useWritePdo')) {
            $existingQuery->useWritePdo();
        }
        $existing = $existingQuery->first();

        if ($existing) {
            $this->updateExisting($existing, $data, $now);
            return;
        }

        $data['created_at'] = $now;
        try {
            \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)->insert($data);
        } catch (\Exception $e) {
            $errorInfo = isset($e->errorInfo) && is_array($e->errorInfo) ? $e->errorInfo : array();
            if ((int) ($errorInfo[1] ?? 0) === 1062 || (string) $e->getCode() === '23505') {
                $retryQuery = \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
                    ->where('external_order_id', $data['external_order_id']);
                if (method_exists($retryQuery, 'useWritePdo')) {
                    $retryQuery->useWritePdo();
                }
                $raced = $retryQuery->first();
                if ($raced) {
                    unset($data['created_at']);
                    $this->updateExisting($raced, $data, $now);
                    return;
                }
            }
            throw $e;
        }
    }

    /**
     * @param object|array<string, mixed> $existing
     * @param array<string, mixed>        $data
     */
    private function updateExisting($existing, array $data, string $now)
    {
        $existingArr = is_array($existing) ? $existing : get_object_vars($existing);
        $existingStatus = isset($existingArr['status']) ? (string) $existingArr['status'] : '';

        // A stale 'creating' intent write must never overwrite an already-bound or non-creating row.
        if ($data['status'] === GatewayLink::STATUS_CREATING && $existingStatus !== GatewayLink::STATUS_CREATING) {
            return;
        }

        // Never downgrade a final status back to a non-final one (e.g. from a late bindCreatedInvoice),
        // while still allowing paid_late_noted updates on final rows.
        if (StatusMapper::isFinalStatus($existingStatus) && !StatusMapper::isFinalStatus($data['status'])) {
            if (array_key_exists('paid_late_noted', $data)) {
                \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
                    ->where('external_order_id', $data['external_order_id'])
                    ->update(array(
                        'paid_late_noted' => $data['paid_late_noted'],
                        'updated_at' => $now,
                    ));
            }
            return;
        }

        \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
            ->where('external_order_id', $data['external_order_id'])
            ->update($data);
    }

    public function updateStatus($paymosInvoiceId, $status)
    {
        if (!$this->hasCapsule()) {
            $this->fallback()->updateStatus($paymosInvoiceId, $status);
            return;
        }

        \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
            ->where('paymos_invoice_id', (string) $paymosInvoiceId)
            ->update(array(
                'status' => (string) $status,
                'updated_at' => date('Y-m-d H:i:s'),
            ));
    }

    public function findUnpaidRecent($limit, $sinceTimestamp)
    {
        if (!$this->hasCapsule()) {
            return $this->fallback()->findUnpaidRecent($limit, $sinceTimestamp);
        }

        $rows = \WHMCS\Database\Capsule::table(Migrations::INVOICES_TABLE)
            ->whereNotIn('status', self::nonReconcilableStatuses())
            ->where('created_at', '>=', date('Y-m-d H:i:s', (int) $sinceTimestamp))
            ->orderBy('id', 'desc')
            ->limit((int) $limit)
            ->get();

        $result = array();
        foreach ($rows as $row) {
            $array = $this->toArray($row);
            if ($array !== null) {
                $result[] = $array;
            }
        }

        return $result;
    }

    private function hasCapsule()
    {
        return class_exists('\\WHMCS\\Database\\Capsule');
    }

    private function fallback()
    {
        if ($this->fallback === null) {
            $this->fallback = new InMemoryInvoiceStore();
        }

        return $this->fallback;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function toArray($row)
    {
        if (!$row) {
            return null;
        }

        return is_array($row) ? $row : get_object_vars($row);
    }
}
