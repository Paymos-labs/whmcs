<?php

declare(strict_types=1);

namespace PaymosWhmcs;

use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\StatusMapper;

final class InMemoryInvoiceStore implements InvoiceStoreInterface
{
    /** @var array<string, array<string, mixed>> */
    private $rowsByExternalOrderId = array();

    /** @var array<int, string> */
    private $externalOrderIdByWhmcsInvoiceId = array();

    public function findByWhmcsInvoiceId($invoiceId)
    {
        $invoiceId = (int) $invoiceId;
        if (!isset($this->externalOrderIdByWhmcsInvoiceId[$invoiceId])) {
            return null;
        }

        $externalOrderId = $this->externalOrderIdByWhmcsInvoiceId[$invoiceId];
        return isset($this->rowsByExternalOrderId[$externalOrderId]) ? $this->rowsByExternalOrderId[$externalOrderId] : null;
    }

    public function findPaidLateByWhmcsInvoiceId($invoiceId, ?string $environment = null)
    {
        $normalizedEnvironment = null;
        if ($environment !== null) {
            $normalizedEnvironment = EnvironmentGuard::normalize($environment);
            if ($normalizedEnvironment === '') {
                return null;
            }
        }

        $found = null;
        foreach ($this->rowsByExternalOrderId as $row) {
            if ((int) $row['whmcs_invoice_id'] !== (int) $invoiceId || empty($row['paid_late_noted'])) {
                continue;
            }
            if ($normalizedEnvironment !== null
                && EnvironmentGuard::normalize(isset($row['environment']) ? (string) $row['environment'] : '') !== $normalizedEnvironment) {
                continue;
            }
            $found = $row;
        }

        return $found;
    }

    public function findByExternalOrderId($externalOrderId)
    {
        $externalOrderId = (string) $externalOrderId;
        return isset($this->rowsByExternalOrderId[$externalOrderId]) ? $this->rowsByExternalOrderId[$externalOrderId] : null;
    }

    public function save(array $row)
    {
        $row = $this->normalize($row);
        $key = $row['external_order_id'];
        if (isset($this->rowsByExternalOrderId[$key])) {
            $existing = $this->rowsByExternalOrderId[$key];
            $existingStatus = isset($existing['status']) ? (string) $existing['status'] : '';
            if ((string) $row['status'] === GatewayLink::STATUS_CREATING && $existingStatus !== GatewayLink::STATUS_CREATING) {
                return;
            }
            if (StatusMapper::isFinalStatus($existingStatus) && !StatusMapper::isFinalStatus((string) $row['status'])) {
                if (array_key_exists('paid_late_noted', $row)) {
                    $existing['paid_late_noted'] = $row['paid_late_noted'];
                    $this->rowsByExternalOrderId[$key] = $existing;
                }
                return;
            }
        }
        $this->rowsByExternalOrderId[$key] = $row;
        $this->externalOrderIdByWhmcsInvoiceId[(int) $row['whmcs_invoice_id']] = $key;
    }

    public function updateStatus($paymosInvoiceId, $status)
    {
        foreach ($this->rowsByExternalOrderId as $externalOrderId => $row) {
            if ((string) $row['paymos_invoice_id'] === (string) $paymosInvoiceId) {
                $row['status'] = (string) $status;
                $this->rowsByExternalOrderId[$externalOrderId] = $row;
                return;
            }
        }
    }

    public function findUnpaidRecent($limit, $sinceTimestamp)
    {
        $rows = array_values($this->rowsByExternalOrderId);
        $result = array();
        foreach ($rows as $row) {
            if (in_array((string) $row['status'], InvoiceStore::nonReconcilableStatuses(), true)) {
                continue;
            }

            $result[] = $row;
            if (count($result) >= (int) $limit) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalize(array $row)
    {
        $defaults = array(
            'whmcs_invoice_id' => 0,
            'paymos_invoice_id' => '',
            'external_order_id' => '',
            'environment' => '',
            'project_id' => '',
            'amount' => '',
            'invoice_total' => '',
            'currency' => '',
            'payment_url' => '',
            'status' => '',
            'renew_count' => 0,
        );

        return array_merge($defaults, $row);
    }
}
