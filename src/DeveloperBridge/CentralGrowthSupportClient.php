<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\FonitasIntegration\Identifiers;

/**
 * Typed client for M10 Central Fonitas Marketing, Influencer Attributions & Developer-to-Fonitas Support APIs:
 * - /marketing/requests, /marketing/campaigns (+ channels, promotions, discount-codes)
 * - /influencer/attributions
 * - /support/workspaces, /support/workspaces/{id}/tickets, /support/tickets/{id}/messages
 */
final class CentralGrowthSupportClient
{
    /** @var list<string> */
    public const REQUEST_TYPES = ['CAMPAIGN', 'ASO', 'PROMOTION'];

    /** @var list<string> */
    public const CHANNELS = ['APPLE', 'GOOGLE', 'WEB', 'EMAIL', 'SOCIAL'];

    /** @var list<string> */
    public const PROMOTION_TYPES = ['PERCENT', 'FIXED'];

    /** @var list<string> */
    public const TICKET_PRIORITIES = ['LOW', 'NORMAL', 'HIGH', 'URGENT'];

    public function __construct(private readonly CentralApiClient $api)
    {
    }

    /** @return array{items: list<array<string, mixed>>, session: CentralSession} */
    public function listMarketingRequests(CentralSession $session, ?CentralSessionStore $store = null): array
    {
        $res = $this->api->authenticatedRequest($session, 'GET', '/marketing/requests', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : '',
                'organization_id' => is_string($row['organization_id'] ?? null) ? $row['organization_id'] : '',
                'type' => is_string($row['type'] ?? null) ? $row['type'] : 'CAMPAIGN',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'DRAFT',
                'budget' => is_string($row['budget'] ?? null) ? $row['budget'] : '0.00',
                'currency' => is_string($row['currency'] ?? null) ? $row['currency'] : 'EUR',
                'description' => is_string($row['description'] ?? null) ? $row['description'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{request_id: string, session: CentralSession}
     */
    public function createMarketingRequest(CentralSession $session, array $input, ?CentralSessionStore $store = null): array
    {
        $appId = is_string($input['application_id'] ?? null) ? trim($input['application_id']) : '';
        $type = strtoupper(trim(is_string($input['type'] ?? null) ? $input['type'] : 'CAMPAIGN'));
        $budget = is_string($input['budget'] ?? null) ? trim($input['budget']) : '';
        $currency = strtoupper(trim(is_string($input['currency'] ?? null) ? $input['currency'] : 'EUR'));
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';

        $this->assertUuid($appId, 'application_id');
        if (!in_array($type, self::REQUEST_TYPES, true)
            || !$this->isDecimalAmount($budget)
            || !preg_match('/^[A-Z]{3}$/D', $currency)
            || $description === '') {
            throw new CentralBridgeError('validation_failed', 'Please fill in all required marketing request fields.', 422);
        }

        $res = $this->api->authenticatedRequest($session, 'POST', '/marketing/requests', [
            'application_id' => $appId,
            'type' => $type,
            'budget' => $budget,
            'currency' => $currency,
            'description' => substr($description, 0, 2000),
        ], $store);
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid marketing request response.', 502);
        }
        return ['request_id' => (string) $row['id'], 'session' => $res['session']];
    }

    public function submitMarketingRequest(CentralSession $session, string $requestId, ?CentralSessionStore $store = null): CentralSession
    {
        $this->assertUuid($requestId, 'request_id');
        $res = $this->api->authenticatedRequest($session, 'POST', '/marketing/requests/' . $requestId . '/submit', null, $store);
        return $res['session'];
    }

    /** @return array{items: list<array<string, mixed>>, session: CentralSession} */
    public function listMarketingCampaigns(CentralSession $session, ?CentralSessionStore $store = null): array
    {
        $res = $this->api->authenticatedRequest($session, 'GET', '/marketing/campaigns', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : '',
                'organization_id' => is_string($row['organization_id'] ?? null) ? $row['organization_id'] : '',
                'name' => is_string($row['name'] ?? null) ? $row['name'] : 'Campaign',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'DRAFT',
                'objective' => is_string($row['objective'] ?? null) ? $row['objective'] : '',
                'budget' => is_string($row['budget'] ?? null) ? $row['budget'] : '0.00',
                'currency' => is_string($row['currency'] ?? null) ? $row['currency'] : 'EUR',
                'aso_note' => is_string($row['aso_note'] ?? null) ? $row['aso_note'] : null,
                'starts_at' => is_string($row['starts_at'] ?? null) ? $row['starts_at'] : '',
                'ends_at' => is_string($row['ends_at'] ?? null) ? $row['ends_at'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{campaign_id: string, session: CentralSession}
     */
    public function createMarketingCampaign(CentralSession $session, array $input, ?CentralSessionStore $store = null): array
    {
        $appId = is_string($input['application_id'] ?? null) ? trim($input['application_id']) : '';
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $objective = is_string($input['objective'] ?? null) ? trim($input['objective']) : '';
        $budget = is_string($input['budget'] ?? null) ? trim($input['budget']) : '';
        $currency = strtoupper(trim(is_string($input['currency'] ?? null) ? $input['currency'] : 'EUR'));
        $startsAt = is_string($input['starts_at'] ?? null) ? trim($input['starts_at']) : '';
        $endsAt = is_string($input['ends_at'] ?? null) ? trim($input['ends_at']) : '';
        $asoNote = is_string($input['aso_note'] ?? null) ? trim($input['aso_note']) : '';

        $this->assertUuid($appId, 'application_id');
        if ($name === '' || $objective === '' || !$this->isDecimalAmount($budget)
            || !preg_match('/^[A-Z]{3}$/D', $currency)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startsAt)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endsAt)
            || $endsAt < $startsAt) {
            throw new CentralBridgeError('validation_failed', 'Please fill in all required campaign fields and valid dates.', 422);
        }

        $payload = [
            'application_id' => $appId,
            'name' => substr($name, 0, 255),
            'objective' => substr($objective, 0, 500),
            'budget' => $budget,
            'currency' => $currency,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];
        if ($asoNote !== '') {
            $payload['aso_note'] = substr($asoNote, 0, 2000);
        }

        $res = $this->api->authenticatedRequest($session, 'POST', '/marketing/campaigns', $payload, $store);
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid marketing campaign response.', 502);
        }
        return ['campaign_id' => (string) $row['id'], 'session' => $res['session']];
    }

    public function addCampaignChannel(CentralSession $session, string $campaignId, string $channel, ?CentralSessionStore $store = null): CentralSession
    {
        $this->assertUuid($campaignId, 'campaign_id');
        $channel = strtoupper(trim($channel));
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new CentralBridgeError('validation_failed', 'Invalid marketing channel.', 422);
        }
        $res = $this->api->authenticatedRequest($session, 'POST', '/marketing/campaigns/' . $campaignId . '/channels', ['channel' => $channel], $store);
        return $res['session'];
    }

    /** @param array<string, mixed> $input */
    public function addCampaignPromotion(CentralSession $session, string $campaignId, array $input, ?CentralSessionStore $store = null): CentralSession
    {
        $this->assertUuid($campaignId, 'campaign_id');
        $type = strtoupper(trim(is_string($input['type'] ?? null) ? $input['type'] : 'PERCENT'));
        $value = is_string($input['value'] ?? null) ? trim($input['value']) : '';
        $startsAt = is_string($input['starts_at'] ?? null) ? trim($input['starts_at']) : '';
        $endsAt = is_string($input['ends_at'] ?? null) ? trim($input['ends_at']) : '';

        if (!in_array($type, self::PROMOTION_TYPES, true)
            || !$this->isDecimalAmount($value)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startsAt)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endsAt)
            || $endsAt < $startsAt) {
            throw new CentralBridgeError('validation_failed', 'Invalid promotion fields.', 422);
        }
        $res = $this->api->authenticatedRequest($session, 'POST', '/marketing/campaigns/' . $campaignId . '/promotions', [
            'type' => $type,
            'value' => $value,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ], $store);
        return $res['session'];
    }

    /** @param array<string, mixed> $input */
    public function addCampaignDiscountCode(CentralSession $session, string $campaignId, array $input, ?CentralSessionStore $store = null): CentralSession
    {
        $this->assertUuid($campaignId, 'campaign_id');
        $code = strtoupper(trim(is_string($input['code'] ?? null) ? $input['code'] : ''));
        $discountType = strtoupper(trim(is_string($input['discount_type'] ?? null) ? $input['discount_type'] : 'PERCENT'));
        $value = is_string($input['value'] ?? null) ? trim($input['value']) : '';
        $maxRaw = $input['max_redemptions'] ?? 100;
        $startsAt = is_string($input['starts_at'] ?? null) ? trim($input['starts_at']) : '';
        $endsAt = is_string($input['ends_at'] ?? null) ? trim($input['ends_at']) : '';

        if (!preg_match('/^[A-Z0-9_-]{3,32}$/D', $code)
            || !in_array($discountType, self::PROMOTION_TYPES, true)
            || !$this->isDecimalAmount($value)
            || !is_numeric($maxRaw) || (int) $maxRaw < 1
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startsAt)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endsAt)
            || $endsAt < $startsAt) {
            throw new CentralBridgeError('validation_failed', 'Invalid discount code fields.', 422);
        }

        $res = $this->api->authenticatedRequest($session, 'POST', '/marketing/campaigns/' . $campaignId . '/discount-codes', [
            'code' => $code,
            'discount_type' => $discountType,
            'value' => $value,
            'max_redemptions' => (int) $maxRaw,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ], $store);
        return $res['session'];
    }

    /** @return array{items: list<array<string, mixed>>, session: CentralSession} */
    public function listInfluencerAttributions(CentralSession $session, ?CentralSessionStore $store = null): array
    {
        $res = $this->api->authenticatedRequest($session, 'GET', '/influencer/attributions', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['id'],
                'link_id' => is_string($row['link_id'] ?? null) ? $row['link_id'] : '',
                'source' => is_string($row['source'] ?? null) ? $row['source'] : '',
                'external_id' => is_string($row['external_id'] ?? null) ? $row['external_id'] : '',
                'reported_at' => is_string($row['reported_at'] ?? null) ? $row['reported_at'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /** @return array{items: list<array<string, mixed>>, session: CentralSession} */
    public function listSupportWorkspaces(CentralSession $session, ?CentralSessionStore $store = null): array
    {
        $res = $this->api->authenticatedRequest($session, 'GET', '/support/workspaces?page=1&per_page=100', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['public_id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['public_id'],
                'slug' => is_string($row['slug'] ?? null) ? $row['slug'] : '',
                'name' => is_string($row['name'] ?? null) ? $row['name'] : 'Support Workspace',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'ACTIVE',
                'default_locale' => is_string($row['default_locale'] ?? null) ? $row['default_locale'] : 'en',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /** @return array{items: list<array<string, mixed>>, session: CentralSession} */
    public function listSupportTickets(CentralSession $session, string $workspaceId, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($workspaceId, 'workspace_id');
        $res = $this->api->authenticatedRequest($session, 'GET', '/support/workspaces/' . $workspaceId . '/tickets?page=1&per_page=100', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['public_id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['public_id'],
                'workspace_id' => is_string($row['workspace_id'] ?? null) ? $row['workspace_id'] : $workspaceId,
                'subject' => is_string($row['subject'] ?? null) ? $row['subject'] : 'Untitled ticket',
                'category' => is_string($row['category'] ?? null) ? $row['category'] : 'general',
                'priority' => is_string($row['priority'] ?? null) ? $row['priority'] : 'NORMAL',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'OPEN',
                'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '',
                'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ticket_id: string, session: CentralSession}
     */
    public function createSupportTicket(
        CentralSession $session,
        string $workspaceId,
        array $input,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($workspaceId, 'workspace_id');
        $subject = is_string($input['subject'] ?? null) ? trim($input['subject']) : '';
        $category = is_string($input['category'] ?? null) ? trim($input['category']) : 'general';
        $priority = strtoupper(trim(is_string($input['priority'] ?? null) ? $input['priority'] : 'NORMAL'));
        $appId = is_string($input['application_id'] ?? null) ? trim($input['application_id']) : '';

        if ($subject === '' || $category === '' || !in_array($priority, self::TICKET_PRIORITIES, true)) {
            throw new CentralBridgeError('validation_failed', 'Subject, category, and priority are required.', 422);
        }

        $payload = [
            'subject' => substr($subject, 0, 255),
            'category' => substr($category, 0, 64),
            'priority' => $priority,
            'source' => 'PORTAL',
        ];
        if ($session->organizationId !== null) {
            $payload['organization_id'] = $session->organizationId;
        }
        if ($appId !== '') {
            $this->assertUuid($appId, 'application_id');
            $payload['application_id'] = $appId;
        }

        $res = $this->api->authenticatedRequest($session, 'POST', '/support/workspaces/' . $workspaceId . '/tickets', $payload, $store);
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['public_id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid support ticket response.', 502);
        }
        return ['ticket_id' => (string) $row['public_id'], 'session' => $res['session']];
    }

    /** @return array{items: list<array<string, mixed>>, session: CentralSession} */
    public function listTicketMessages(CentralSession $session, string $ticketId, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($ticketId, 'ticket_id');
        $res = $this->api->authenticatedRequest($session, 'GET', '/support/tickets/' . $ticketId . '/messages', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['public_id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['public_id'],
                'sender_id' => is_string($row['sender_id'] ?? null) ? $row['sender_id'] : '',
                'message' => is_string($row['message'] ?? null) ? $row['message'] : '',
                'message_type' => is_string($row['message_type'] ?? null) ? $row['message_type'] : 'COMMENT',
                'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    public function addTicketMessage(
        CentralSession $session,
        string $ticketId,
        string $message,
        ?CentralSessionStore $store = null,
    ): CentralSession {
        $this->assertUuid($ticketId, 'ticket_id');
        $message = trim($message);
        if ($message === '' || strlen($message) > 10000) {
            throw new CentralBridgeError('validation_failed', 'Message cannot be empty.', 422);
        }
        $res = $this->api->authenticatedRequest($session, 'POST', '/support/tickets/' . $ticketId . '/messages', [
            'message' => $message,
            'message_type' => 'COMMENT',
        ], $store);
        return $res['session'];
    }

    private function isDecimalAmount(string $value): bool
    {
        return preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value) === 1;
    }

    private function assertUuid(string $value, string $field): void
    {
        if (!Identifiers::uuid($value)) {
            throw new CentralBridgeError('validation_failed', 'Invalid ' . $field . '.', 422);
        }
    }
}
