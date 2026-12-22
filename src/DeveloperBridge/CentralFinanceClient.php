<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\FonitasIntegration\Identifiers;

/**
 * Typed client for M9 Central Fonitas Finance & Settlement APIs:
 * - Revenue listing, refunds, and revenue calculations (/finance/revenue, /finance/refunds, /finance/calculations)
 * - Settlements listing, calculation, statement generation, and payouts (/settlements, /generate-statement, /request-payment, /retry-payment)
 */
final class CentralFinanceClient
{
    /** @var list<string> */
    public const PAYMENT_METHODS = ['BANK_TRANSFER'];

    public function __construct(private readonly CentralApiClient $api)
    {
    }

    /**
     * @return array{items: list<array<string, mixed>>, session: CentralSession}
     */
    public function listRevenue(
        CentralSession $session,
        ?string $applicationId = null,
        ?CentralSessionStore $store = null,
    ): array {
        $endpoint = '/finance/revenue';
        if ($applicationId !== null && trim($applicationId) !== '') {
            $appId = trim($applicationId);
            $this->assertUuid($appId, 'application_id');
            $endpoint .= '?application_id=' . rawurlencode($appId);
        }
        $res = $this->api->authenticatedRequest($session, 'GET', $endpoint, null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : '',
                'application_version_id' => is_string($row['application_version_id'] ?? null) ? $row['application_version_id'] : '',
                'store' => is_string($row['store'] ?? null) ? $row['store'] : '',
                'external_transaction_id' => is_string($row['external_transaction_id'] ?? null) ? $row['external_transaction_id'] : '',
                'transaction_type' => is_string($row['transaction_type'] ?? null) ? $row['transaction_type'] : '',
                'gross_amount' => is_string($row['gross_amount'] ?? null) ? $row['gross_amount'] : '0.00',
                'currency' => is_string($row['currency'] ?? null) ? $row['currency'] : 'EUR',
                'transaction_at' => is_string($row['transaction_at'] ?? null) ? $row['transaction_at'] : '',
                'source_reference' => is_string($row['source_reference'] ?? null) ? $row['source_reference'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{refund: array<string, mixed>, session: CentralSession}
     */
    public function recordRefund(
        CentralSession $session,
        array $input,
        ?CentralSessionStore $store = null,
    ): array {
        $revenueId = is_string($input['revenue_id'] ?? null) ? trim($input['revenue_id']) : '';
        $externalId = is_string($input['external_refund_id'] ?? null) ? trim($input['external_refund_id']) : '';
        $amount = is_string($input['amount'] ?? null) ? trim($input['amount']) : '';
        $currency = strtoupper(trim(is_string($input['currency'] ?? null) ? $input['currency'] : 'EUR'));
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $refundedAt = is_string($input['refunded_at'] ?? null) ? trim($input['refunded_at']) : gmdate('Y-m-d\TH:i:s\Z');

        $this->assertUuid($revenueId, 'revenue_id');
        if ($externalId === '' || !$this->isDecimalAmount($amount)
            || !preg_match('/^[A-Z]{3}$/D', $currency) || $reason === '') {
            throw new CentralBridgeError('validation_failed', 'Please fill in all required refund fields.', 422);
        }

        $res = $this->api->authenticatedRequest($session, 'POST', '/finance/refunds', [
            'revenue_id' => $revenueId,
            'external_refund_id' => substr($externalId, 0, 255),
            'amount' => $amount,
            'currency' => $currency,
            'reason' => substr($reason, 0, 500),
            'refunded_at' => $refundedAt,
        ], $store);

        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid refund response from central API.', 502);
        }
        return [
            'refund' => [
                'id' => (string) $row['id'],
                'revenue_id' => is_string($row['revenue_id'] ?? null) ? $row['revenue_id'] : $revenueId,
                'amount' => is_string($row['amount'] ?? null) ? $row['amount'] : $amount,
                'currency' => is_string($row['currency'] ?? null) ? $row['currency'] : $currency,
            ],
            'session' => $res['session'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{calculation: array<string, mixed>, session: CentralSession}
     */
    public function calculateRevenue(
        CentralSession $session,
        array $input,
        ?CentralSessionStore $store = null,
    ): array {
        $appId = is_string($input['application_id'] ?? null) ? trim($input['application_id']) : '';
        $contractId = is_string($input['contract_id'] ?? null) ? trim($input['contract_id']) : '';
        $periodStart = is_string($input['period_start'] ?? null) ? trim($input['period_start']) : '';
        $periodEnd = is_string($input['period_end'] ?? null) ? trim($input['period_end']) : '';
        $currency = strtoupper(trim(is_string($input['currency'] ?? null) ? $input['currency'] : 'EUR'));

        $this->assertUuid($appId, 'application_id');
        $this->assertUuid($contractId, 'contract_id');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $periodStart)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $periodEnd)
            || $periodEnd < $periodStart
            || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new CentralBridgeError('validation_failed', 'Please provide valid period dates (YYYY-MM-DD) and currency.', 422);
        }

        $res = $this->api->authenticatedRequest($session, 'POST', '/finance/calculations', [
            'application_id' => $appId,
            'contract_id' => $contractId,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'currency' => $currency,
        ], $store);

        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid revenue calculation response.', 502);
        }
        return [
            'calculation' => [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : $appId,
                'gross_revenue' => is_string($row['gross_revenue'] ?? null) ? $row['gross_revenue'] : '0.00',
                'distributable_revenue' => is_string($row['distributable_revenue'] ?? null) ? $row['distributable_revenue'] : '0.00',
                'currency' => is_string($row['currency'] ?? null) ? $row['currency'] : $currency,
            ],
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, session: CentralSession}
     */
    public function listSettlements(
        CentralSession $session,
        ?CentralSessionStore $store = null,
    ): array {
        $res = $this->api->authenticatedRequest($session, 'GET', '/settlements', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $items[] = $this->normalizeSettlement($row);
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @return array{settlement: array<string, mixed>, session: CentralSession}
     */
    public function calculateSettlement(
        CentralSession $session,
        string $calculationId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($calculationId, 'calculation_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/settlements/calculate',
            ['calculation_id' => $calculationId],
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid settlement calculation response.', 502);
        }
        return [
            'settlement' => $this->normalizeSettlement($row),
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{settlement: array<string, mixed>, session: CentralSession}
     */
    public function generateStatement(
        CentralSession $session,
        string $settlementId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($settlementId, 'settlement_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/settlements/' . $settlementId . '/generate-statement',
            null,
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid settlement statement response.', 502);
        }
        return [
            'settlement' => $this->normalizeSettlement($row),
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{settlement: array<string, mixed>, session: CentralSession}
     */
    public function requestPayment(
        CentralSession $session,
        string $settlementId,
        string $paymentMethod = 'BANK_TRANSFER',
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($settlementId, 'settlement_id');
        $method = strtoupper(trim($paymentMethod));
        if (!in_array($method, self::PAYMENT_METHODS, true)) {
            throw new CentralBridgeError('validation_failed', 'Unsupported payout payment method.', 422);
        }
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/settlements/' . $settlementId . '/request-payment',
            ['payment_method' => $method],
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid payout request response.', 502);
        }
        return [
            'settlement' => $this->normalizeSettlement($row),
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{settlement: array<string, mixed>, session: CentralSession}
     */
    public function retryPayment(
        CentralSession $session,
        string $settlementId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($settlementId, 'settlement_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/settlements/' . $settlementId . '/retry-payment',
            null,
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid retry payout response.', 502);
        }
        return [
            'settlement' => $this->normalizeSettlement($row),
            'session' => $res['session'],
        ];
    }

    /**
     * Compute exact integer minor-unit balance summaries grouped by currency.
     *
     * @param list<array<string, mixed>> $settlements
     * @return list<array{currency: string, gross_total: string, owner_share_total: string, paid_total: string, pending_payout_total: string, count: int}>
     */
    public static function summarizeSettlements(array $settlements): array
    {
        $buckets = [];
        foreach ($settlements as $s) {
            $currency = is_string($s['currency'] ?? null) && $s['currency'] !== '' ? $s['currency'] : 'EUR';
            if (!isset($buckets[$currency])) {
                $buckets[$currency] = ['gross' => 0, 'owner' => 0, 'paid' => 0, 'pending' => 0, 'count' => 0];
            }
            $gross = self::toMinorUnits(is_string($s['gross_revenue'] ?? null) ? $s['gross_revenue'] : '0');
            $owner = self::toMinorUnits(is_string($s['owner_share'] ?? null) ? $s['owner_share'] : '0');
            $status = is_string($s['status'] ?? null) ? $s['status'] : '';

            $buckets[$currency]['gross'] += $gross;
            $buckets[$currency]['owner'] += $owner;
            if ($status === 'PAID') {
                $buckets[$currency]['paid'] += $owner;
            } elseif (in_array($status, ['CALCULATED', 'REVIEWED', 'APPROVED', 'PAYMENT_PENDING', 'PAYMENT_FAILED'], true)) {
                $buckets[$currency]['pending'] += $owner;
            }
            $buckets[$currency]['count']++;
        }

        $out = [];
        foreach ($buckets as $currency => $b) {
            $out[] = [
                'currency' => $currency,
                'gross_total' => self::formatMinorUnits($b['gross']),
                'owner_share_total' => self::formatMinorUnits($b['owner']),
                'paid_total' => self::formatMinorUnits($b['paid']),
                'pending_payout_total' => self::formatMinorUnits($b['pending']),
                'count' => $b['count'],
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeSettlement(array $row): array
    {
        $stmt = is_array($row['statement'] ?? null) ? $row['statement'] : null;
        $payments = [];
        if (is_array($row['payments'] ?? null)) {
            foreach ($row['payments'] as $p) {
                if (!is_array($p) || !Identifiers::uuid($p['id'] ?? null)) {
                    continue;
                }
                $payments[] = [
                    'id' => (string) $p['id'],
                    'payment_reference' => is_string($p['payment_reference'] ?? null) ? $p['payment_reference'] : '',
                    'payment_method' => is_string($p['payment_method'] ?? null) ? $p['payment_method'] : 'BANK_TRANSFER',
                    'amount' => is_string($p['amount'] ?? null) ? $p['amount'] : '0.00',
                    'currency' => is_string($p['currency'] ?? null) ? $p['currency'] : 'EUR',
                    'status' => is_string($p['status'] ?? null) ? $p['status'] : 'PENDING',
                    'failure_reason' => is_string($p['failure_reason'] ?? null) ? $p['failure_reason'] : null,
                ];
            }
        }
        return [
            'id' => (string) $row['id'],
            'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : '',
            'organization_id' => is_string($row['organization_id'] ?? null) ? $row['organization_id'] : '',
            'calculation_id' => is_string($row['calculation_id'] ?? null) ? $row['calculation_id'] : '',
            'contract_id' => is_string($row['contract_id'] ?? null) ? $row['contract_id'] : '',
            'period_start' => is_string($row['period_start'] ?? null) ? $row['period_start'] : '',
            'period_end' => is_string($row['period_end'] ?? null) ? $row['period_end'] : '',
            'currency' => is_string($row['currency'] ?? null) ? $row['currency'] : 'EUR',
            'gross_revenue' => is_string($row['gross_revenue'] ?? null) ? $row['gross_revenue'] : '0.00',
            'deductions' => is_string($row['deductions'] ?? null) ? $row['deductions'] : '0.00',
            'distributable_revenue' => is_string($row['distributable_revenue'] ?? null) ? $row['distributable_revenue'] : '0.00',
            'owner_percentage' => is_string($row['owner_percentage'] ?? null) ? $row['owner_percentage'] : '0',
            'owner_share' => is_string($row['owner_share'] ?? null) ? $row['owner_share'] : '0.00',
            'fonitas_percentage' => is_string($row['fonitas_percentage'] ?? null) ? $row['fonitas_percentage'] : '0',
            'fonitas_share' => is_string($row['fonitas_share'] ?? null) ? $row['fonitas_share'] : '0.00',
            'status' => is_string($row['status'] ?? null) ? $row['status'] : 'CALCULATED',
            'statement' => $stmt === null ? null : [
                'id' => is_string($stmt['id'] ?? null) ? $stmt['id'] : '',
                'statement_number' => is_string($stmt['statement_number'] ?? null) ? $stmt['statement_number'] : '',
                'sha256' => is_string($stmt['sha256'] ?? null) ? $stmt['sha256'] : '',
            ],
            'payments' => $payments,
        ];
    }

    private function isDecimalAmount(string $value): bool
    {
        return preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value) === 1;
    }

    private static function toMinorUnits(string $decimal): int
    {
        $trimmed = trim($decimal);
        if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $trimmed, $m)) {
            return 0;
        }
        $sign = $m[1] === '-' ? -1 : 1;
        $whole = (int) $m[2];
        $frac = isset($m[3]) ? (int) str_pad($m[3], 2, '0', STR_PAD_RIGHT) : 0;
        return $sign * ($whole * 100 + $frac);
    }

    private static function formatMinorUnits(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    private function assertUuid(string $value, string $field): void
    {
        if (!Identifiers::uuid($value)) {
            throw new CentralBridgeError('validation_failed', 'Invalid ' . $field . '.', 422);
        }
    }
}
