<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\FonitasIntegration\Identifiers;

/**
 * Typed client for M6 Central Fonitas Developer workflows:
 * - Application creation, editing, icon/cover uploads, submit/resubmit/archive
 * - Application versions & binary/screenshot artifact uploads and deletion
 * - Gallery opt-in/close & Commercial Sales Matrix offer activation/deactivation
 */
final class CentralAppsClient
{
    /** @var list<string> */
    public const PLATFORMS = ['IOS', 'ANDROID', 'WEB', 'WINDOWS', 'MACOS', 'LINUX', 'BROWSER_EXTENSION'];

    /** @var list<string> */
    public const RISK_LEVELS = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'];

    /** @var list<string> */
    public const DECLARATION_STATUSES = ['DECLARED', 'UNDECLARED'];

    /** @var list<string> */
    public const LICENSE_TYPES = ['INDIVIDUAL', 'TEAM'];

    /** @var list<string> */
    public const STORES = ['APPLE', 'GOOGLE', 'MICROSOFT'];

    /** @var list<string> */
    public const PUBLISHING_MODELS = ['PUBLISHER_OF_RECORD', 'CUSTOMER_OWNED_ACCOUNT'];

    /** @var list<string> */
    public const CHECKLIST_KEYS = ['STORE_LISTING', 'ASSETS', 'BUILD', 'QA'];

    public function __construct(private readonly CentralApiClient $api)
    {
    }

    /**
     * @return array{application: array<string, mixed>, session: CentralSession}
     */
    public function getApplication(CentralSession $session, string $applicationId, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($applicationId, 'application_id');
        $res = $this->api->authenticatedRequest($session, 'GET', '/applications/' . $applicationId, null, $store);
        return [
            'application' => $this->normalizeApplication($res['data']),
            'session' => $res['session'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{application: array<string, mixed>, session: CentralSession}
     */
    public function createApplication(CentralSession $session, string $organizationId, array $input, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($organizationId, 'organization_id');
        $slug = strtolower(trim(is_string($input['slug'] ?? null) ? $input['slug'] : ''));
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/D', $slug)) {
            throw new CentralBridgeError('validation_failed', 'Application slug must contain lowercase letters, numbers, and hyphens.', 422);
        }

        $body = $this->buildApplicationPayload($input);
        $body['organization_id'] = $organizationId;
        $body['slug'] = $slug;

        $res = $this->api->authenticatedRequest($session, 'POST', '/applications', $body, $store);
        return [
            'application' => $this->normalizeApplication($res['data']),
            'session' => $res['session'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{application: array<string, mixed>, session: CentralSession}
     */
    public function updateApplication(CentralSession $session, string $applicationId, array $input, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($applicationId, 'application_id');
        $body = $this->buildApplicationPayload($input);
        $res = $this->api->authenticatedRequest($session, 'PATCH', '/applications/' . $applicationId, $body, $store);
        return [
            'application' => $this->normalizeApplication($res['data']),
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{application: array<string, mixed>, session: CentralSession}
     */
    public function uploadIcon(
        CentralSession $session,
        string $applicationId,
        string $bytes,
        string $filename,
        string $contentType,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        if ($bytes === '' || strlen($bytes) > 5 * 1024 * 1024) {
            throw new CentralBridgeError('validation_failed', 'Icon file must be non-empty and up to 5 MB.', 422);
        }
        $res = $this->api->authenticatedMultipart(
            $session,
            '/applications/' . $applicationId . '/icon',
            [],
            ['file' => ['filename' => $filename, 'content_type' => $contentType, 'bytes' => $bytes]],
            $store,
        );
        return [
            'application' => $this->normalizeApplication($res['data']),
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{application: array<string, mixed>, session: CentralSession}
     */
    public function uploadCover(
        CentralSession $session,
        string $applicationId,
        string $bytes,
        string $filename,
        string $contentType,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        if ($bytes === '' || strlen($bytes) > 15 * 1024 * 1024) {
            throw new CentralBridgeError('validation_failed', 'Cover image must be non-empty and up to 15 MB.', 422);
        }
        $res = $this->api->authenticatedMultipart(
            $session,
            '/applications/' . $applicationId . '/cover',
            [],
            ['file' => ['filename' => $filename, 'content_type' => $contentType, 'bytes' => $bytes]],
            $store,
        );
        return [
            'application' => $this->normalizeApplication($res['data']),
            'session' => $res['session'],
        ];
    }

    /**
     * Stream an icon directly from disk without buffering file bytes in PHP RAM.
     *
     * @return array{application: array<string, mixed>, session: CentralSession}
     */
    public function uploadIconFile(
        CentralSession $session,
        string $applicationId,
        string $filePath,
        string $filename,
        string $contentType,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        $this->assertReadableUploadFile($filePath, 5 * 1024 * 1024, 'Icon file must be non-empty and up to 5 MB.');
        $res = $this->api->authenticatedMultipartFiles(
            $session,
            '/applications/' . $applicationId . '/icon',
            [],
            ['file' => ['path' => $filePath, 'filename' => $filename, 'content_type' => $contentType]],
            $store,
        );
        return [
            'application' => $this->normalizeApplication($res['data']),
            'session' => $res['session'],
        ];
    }

    /**
     * Stream a cover image directly from disk without buffering file bytes in PHP RAM.
     *
     * @return array{application: array<string, mixed>, session: CentralSession}
     */
    public function uploadCoverFile(
        CentralSession $session,
        string $applicationId,
        string $filePath,
        string $filename,
        string $contentType,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        $this->assertReadableUploadFile($filePath, 15 * 1024 * 1024, 'Cover image must be non-empty and up to 15 MB.');
        $res = $this->api->authenticatedMultipartFiles(
            $session,
            '/applications/' . $applicationId . '/cover',
            [],
            ['file' => ['path' => $filePath, 'filename' => $filename, 'content_type' => $contentType]],
            $store,
        );
        return [
            'application' => $this->normalizeApplication($res['data']),
            'session' => $res['session'],
        ];
    }

    /** @return array{application: array<string, mixed>, session: CentralSession} */
    public function submitApplication(CentralSession $session, string $applicationId, ?CentralSessionStore $store = null): array
    {
        return $this->transitionApplication($session, $applicationId, 'submit', $store);
    }

    /** @return array{application: array<string, mixed>, session: CentralSession} */
    public function resubmitApplication(CentralSession $session, string $applicationId, ?CentralSessionStore $store = null): array
    {
        return $this->transitionApplication($session, $applicationId, 'resubmit', $store);
    }

    /** @return array{application: array<string, mixed>, session: CentralSession} */
    public function archiveApplication(CentralSession $session, string $applicationId, ?CentralSessionStore $store = null): array
    {
        return $this->transitionApplication($session, $applicationId, 'archive', $store);
    }

    /**
     * @return array{items: list<array<string, mixed>>, session: CentralSession}
     */
    public function listVersions(CentralSession $session, string $applicationId, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($applicationId, 'application_id');
        $res = $this->api->authenticatedRequest($session, 'GET', '/applications/' . $applicationId . '/versions', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : $applicationId,
                'version_number' => is_string($row['version_number'] ?? null) ? $row['version_number'] : '',
                'changelog' => is_string($row['changelog'] ?? null) ? $row['changelog'] : '',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'DRAFT',
                'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @return array{version: array<string, mixed>, session: CentralSession}
     */
    public function createVersion(
        CentralSession $session,
        string $applicationId,
        string $versionNumber,
        string $changelog,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        $versionNumber = trim($versionNumber);
        $changelog = trim($changelog);
        if ($versionNumber === '' || strlen($versionNumber) > 64 || $changelog === '' || strlen($changelog) > 10000) {
            throw new CentralBridgeError('validation_failed', 'Version number and changelog are required.', 422);
        }
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/applications/' . $applicationId . '/versions',
            ['version_number' => $versionNumber, 'changelog' => $changelog],
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid version response from central API.', 502);
        }
        return [
            'version' => [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : $applicationId,
                'version_number' => is_string($row['version_number'] ?? null) ? $row['version_number'] : $versionNumber,
                'changelog' => is_string($row['changelog'] ?? null) ? $row['changelog'] : $changelog,
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'DRAFT',
                'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '',
            ],
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, session: CentralSession}
     */
    public function listArtifacts(CentralSession $session, string $versionId, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($versionId, 'version_id');
        $res = $this->api->authenticatedRequest($session, 'GET', '/application-versions/' . $versionId . '/artifacts', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $items[] = $this->normalizeArtifact($row, $versionId);
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @return array{artifact: array<string, mixed>, session: CentralSession}
     */
    public function uploadArtifact(
        CentralSession $session,
        string $versionId,
        string $kind,
        string $bytes,
        string $filename,
        string $contentType,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($versionId, 'version_id');
        $kind = strtoupper(trim($kind));
        if (!in_array($kind, ['BINARY', 'SCREENSHOT'], true)) {
            throw new CentralBridgeError('validation_failed', 'Artifact kind must be BINARY or SCREENSHOT.', 422);
        }
        $maxBytes = $kind === 'SCREENSHOT' ? 15 * 1024 * 1024 : 200 * 1024 * 1024;
        if ($bytes === '' || strlen($bytes) > $maxBytes) {
            throw new CentralBridgeError('validation_failed', 'Uploaded artifact is empty or exceeds the allowed size.', 422);
        }

        $res = $this->api->authenticatedMultipart(
            $session,
            '/application-versions/' . $versionId . '/artifacts/upload',
            ['kind' => $kind],
            ['file' => ['filename' => $filename, 'content_type' => $contentType, 'bytes' => $bytes]],
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid artifact response from central API.', 502);
        }
        return [
            'artifact' => $this->normalizeArtifact($row, $versionId),
            'session' => $res['session'],
        ];
    }

    /**
     * Stream an application version artifact (binary up to 200 MB or screenshot
     * up to 15 MB) directly from disk without buffering file contents in RAM.
     *
     * @return array{artifact: array<string, mixed>, session: CentralSession}
     */
    public function uploadArtifactFile(
        CentralSession $session,
        string $versionId,
        string $kind,
        string $filePath,
        string $filename,
        string $contentType,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($versionId, 'version_id');
        $kind = strtoupper(trim($kind));
        if (!in_array($kind, ['BINARY', 'SCREENSHOT'], true)) {
            throw new CentralBridgeError('validation_failed', 'Artifact kind must be BINARY or SCREENSHOT.', 422);
        }
        $maxBytes = $kind === 'SCREENSHOT' ? 15 * 1024 * 1024 : 200 * 1024 * 1024;
        $this->assertReadableUploadFile($filePath, $maxBytes, 'Uploaded artifact is empty or exceeds the allowed size.');

        $res = $this->api->authenticatedMultipartFiles(
            $session,
            '/application-versions/' . $versionId . '/artifacts/upload',
            ['kind' => $kind],
            ['file' => ['path' => $filePath, 'filename' => $filename, 'content_type' => $contentType]],
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid artifact response from central API.', 502);
        }
        return [
            'artifact' => $this->normalizeArtifact($row, $versionId),
            'session' => $res['session'],
        ];
    }

    private function assertReadableUploadFile(string $filePath, int $maxBytes, string $sizeMessage): void
    {
        if ($filePath === '' || is_link($filePath) || !is_file($filePath) || !is_readable($filePath)) {
            throw new CentralBridgeError('upload_invalid', 'Uploaded file is not readable.', 422);
        }
        $size = filesize($filePath);
        if ($size === false || $size <= 0 || $size > $maxBytes) {
            throw new CentralBridgeError('validation_failed', $sizeMessage, 422);
        }
    }

    public function deleteArtifact(
        CentralSession $session,
        string $versionId,
        string $artifactId,
        ?CentralSessionStore $store = null,
    ): CentralSession {
        $this->assertUuid($versionId, 'version_id');
        $this->assertUuid($artifactId, 'artifact_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'DELETE',
            '/application-versions/' . $versionId . '/artifacts/' . $artifactId,
            null,
            $store,
        );
        return $res['session'];
    }

    /**
     * @return array{version: array<string, mixed>, session: CentralSession}
     */
    public function submitVersionForQa(
        CentralSession $session,
        string $versionId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($versionId, 'version_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/application-versions/' . $versionId . '/submit-for-qa',
            null,
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid version QA submission response.', 502);
        }
        return [
            'version' => [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : '',
                'version_number' => is_string($row['version_number'] ?? null) ? $row['version_number'] : '',
                'changelog' => is_string($row['changelog'] ?? null) ? $row['changelog'] : '',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'SUBMITTED_FOR_QA',
                'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '',
            ],
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{items: list<array{id: string, action: string, actor_user_id: ?string, created_at: string, from_status: ?string, to_status: ?string, reason: ?string}>, session: CentralSession}
     */
    public function listApplicationHistory(
        CentralSession $session,
        string $applicationId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'GET',
            '/applications/' . $applicationId . '/history?page=1&per_page=50',
            null,
            $store,
        );
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $meta = is_array($row['metadata'] ?? null) ? $row['metadata'] : [];
            $items[] = [
                'id' => (string) $row['id'],
                'action' => is_string($row['action'] ?? null) ? $row['action'] : 'EVENT',
                'actor_user_id' => is_string($row['actor_user_id'] ?? null) ? $row['actor_user_id'] : null,
                'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '',
                'from_status' => is_string($meta['from_status'] ?? null) ? $meta['from_status'] : null,
                'to_status' => is_string($meta['to_status'] ?? null) ? $meta['to_status'] : null,
                'reason' => is_string($meta['reason'] ?? null) ? $meta['reason'] : null,
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @return array{tester: array{id: string, organization_id: string, status: string}, session: CentralSession}
     */
    public function createQaTesterProfile(
        CentralSession $session,
        string $organizationId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($organizationId, 'organization_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/qa/testers',
            ['organization_id' => $organizationId],
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid QA tester profile response.', 502);
        }
        return [
            'tester' => [
                'id' => (string) $row['id'],
                'organization_id' => is_string($row['organization_id'] ?? null) ? $row['organization_id'] : $organizationId,
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'ACTIVE',
            ],
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{assignment: array{id: string, application_id: string, application_version_id: string, tester_profile_id: string, status: string}, session: CentralSession}
     */
    public function assignQaTester(
        CentralSession $session,
        string $testerProfileId,
        string $applicationId,
        string $versionId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($testerProfileId, 'tester_profile_id');
        $this->assertUuid($applicationId, 'application_id');
        $this->assertUuid($versionId, 'application_version_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/qa/assignments',
            [
                'tester_profile_id' => $testerProfileId,
                'application_id' => $applicationId,
                'application_version_id' => $versionId,
            ],
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid QA assignment response.', 502);
        }
        return [
            'assignment' => [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : $applicationId,
                'application_version_id' => is_string($row['application_version_id'] ?? null) ? $row['application_version_id'] : $versionId,
                'tester_profile_id' => is_string($row['tester_profile_id'] ?? null) ? $row['tester_profile_id'] : $testerProfileId,
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'ASSIGNED',
            ],
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{items: list<array{id: string, status: string, created_at: string}>, session: CentralSession}
     */
    public function listContracts(
        CentralSession $session,
        string $applicationId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'GET',
            '/applications/' . $applicationId . '/contracts',
            null,
            $store,
        );
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? $row['public_id'] ?? null;
            if (!Identifiers::uuid($id)) {
                continue;
            }
            $items[] = [
                'id' => (string) $id,
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'ACTIVE',
                'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @return array{items: list<array<string, mixed>>, session: CentralSession}
     */
    public function listPublishingRequests(
        CentralSession $session,
        string $applicationId,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        $res = $this->api->authenticatedRequest(
            $session,
            'GET',
            '/applications/' . $applicationId . '/publishing-requests',
            null,
            $store,
        );
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $items[] = $this->normalizePublishingRequest($row, $applicationId);
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{request: array<string, mixed>, session: CentralSession}
     */
    public function createPublishingRequest(
        CentralSession $session,
        string $applicationId,
        array $input,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($applicationId, 'application_id');
        $versionId = is_string($input['application_version_id'] ?? null) ? trim($input['application_version_id']) : '';
        $contractId = is_string($input['contract_id'] ?? null) ? trim($input['contract_id']) : '';
        $storeName = strtoupper(trim(is_string($input['store'] ?? null) ? $input['store'] : ''));
        $model = strtoupper(trim(is_string($input['publishing_model'] ?? null) ? $input['publishing_model'] : 'PUBLISHER_OF_RECORD'));

        $this->assertUuid($versionId, 'application_version_id');
        $this->assertUuid($contractId, 'contract_id');
        if (!in_array($storeName, self::STORES, true) || !in_array($model, self::PUBLISHING_MODELS, true)) {
            throw new CentralBridgeError('validation_failed', 'Please select a valid target store and publishing model.', 422);
        }

        $payload = [
            'application_version_id' => $versionId,
            'contract_id' => $contractId,
            'store' => $storeName,
            'publishing_model' => $model,
        ];

        $accountId = is_string($input['account_identifier'] ?? null) ? trim($input['account_identifier']) : '';
        $credRef = is_string($input['credential_reference'] ?? null) ? trim($input['credential_reference']) : '';
        $ownership = is_string($input['ownership_type'] ?? null) ? trim($input['ownership_type']) : '';
        if ($accountId !== '' || $credRef !== '' || $ownership !== '') {
            if ($accountId === '' || $credRef === '' || $ownership === '') {
                throw new CentralBridgeError('validation_failed', 'Store account details require identifier, credential reference, and ownership type.', 422);
            }
            $payload['account'] = [
                'account_identifier' => substr($accountId, 0, 255),
                'credential_reference' => substr($credRef, 0, 255),
                'ownership_type' => substr($ownership, 0, 64),
            ];
        }

        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/applications/' . $applicationId . '/publishing-requests',
            $payload,
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid publishing request response.', 502);
        }
        return [
            'request' => $this->normalizePublishingRequest($row, $applicationId),
            'session' => $res['session'],
        ];
    }

    /**
     * @param list<mixed> $rawKeys
     * @return array{request: array<string, mixed>, session: CentralSession}
     */
    public function validatePublishingChecklist(
        CentralSession $session,
        string $requestId,
        array $rawKeys,
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($requestId, 'request_id');
        $keys = [];
        foreach ($rawKeys as $k) {
            if (!is_string($k)) {
                continue;
            }
            $upper = strtoupper(trim($k));
            if (in_array($upper, self::CHECKLIST_KEYS, true) && !in_array($upper, $keys, true)) {
                $keys[] = $upper;
            }
        }
        if ($keys === []) {
            throw new CentralBridgeError('validation_failed', 'Select at least one checklist item to validate.', 422);
        }

        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/publishing-requests/' . $requestId . '/checklist/validate',
            ['keys' => $keys],
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid checklist validation response.', 502);
        }
        return [
            'request' => $this->normalizePublishingRequest($row, ''),
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{request: array<string, mixed>, session: CentralSession}
     */
    public function submitPublishingRequest(
        CentralSession $session,
        string $requestId,
        string $externalSubmissionId = '',
        ?CentralSessionStore $store = null,
    ): array {
        $this->assertUuid($requestId, 'request_id');
        $externalSubmissionId = trim($externalSubmissionId);
        $body = $externalSubmissionId !== ''
            ? ['external_submission_id' => substr($externalSubmissionId, 0, 255)]
            : null;
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/publishing-requests/' . $requestId . '/submit',
            $body,
            $store,
        );
        $row = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($row['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid publishing submit response.', 502);
        }
        return [
            'request' => $this->normalizePublishingRequest($row, ''),
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{matrix: array{version: string, currency: string, rebate_presets_percent: list<int>, skus: list<array<string, mixed>>}, session: CentralSession}
     */
    public function getSalesMatrix(CentralSession $session, ?CentralSessionStore $store = null): array
    {
        $res = $this->api->authenticatedRequest($session, 'GET', '/commercial/sales-matrix', null, $store);
        $data = is_array($res['data']) ? $res['data'] : [];
        $presets = [];
        if (is_array($data['rebate_presets_percent'] ?? null)) {
            foreach ($data['rebate_presets_percent'] as $pct) {
                if (is_int($pct) && $pct >= 0 && $pct <= 90) {
                    $presets[] = $pct;
                }
            }
        }
        $skus = [];
        if (is_array($data['skus'] ?? null)) {
            foreach ($data['skus'] as $sku) {
                if (!is_array($sku) || !is_string($sku['id'] ?? null) || $sku['id'] === '') {
                    continue;
                }
                $minor = is_int($sku['price_amount_minor'] ?? null) ? $sku['price_amount_minor'] : 0;
                $currency = is_string($sku['currency'] ?? null) ? $sku['currency'] : 'EUR';
                $skus[] = [
                    'id' => $sku['id'],
                    'cadence' => is_string($sku['cadence'] ?? null) ? $sku['cadence'] : '',
                    'tier' => is_string($sku['tier'] ?? null) ? $sku['tier'] : '',
                    'price_amount_minor' => $minor,
                    'price_formatted' => number_format($minor / 100, 2, '.', '') . ' ' . $currency,
                    'currency' => $currency,
                    'edition_id' => is_string($sku['edition_id'] ?? null) ? $sku['edition_id'] : '',
                ];
            }
        }
        return [
            'matrix' => [
                'version' => is_string($data['version'] ?? null) ? $data['version'] : '',
                'currency' => is_string($data['currency'] ?? null) ? $data['currency'] : 'EUR',
                'rebate_presets_percent' => $presets,
                'skus' => $skus,
            ],
            'session' => $res['session'],
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, session: CentralSession}
     */
    public function listGalleryListings(CentralSession $session, ?CentralSessionStore $store = null): array
    {
        $res = $this->api->authenticatedRequest($session, 'GET', '/gallery/listings?page=1&per_page=100', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['id'] ?? null)) {
                continue;
            }
            $offers = [];
            if (is_array($row['offers'] ?? null)) {
                foreach ($row['offers'] as $offer) {
                    if (!is_array($offer) || !Identifiers::uuid($offer['id'] ?? null)) {
                        continue;
                    }
                    $pricing = is_array($offer['license_definition']['pricing'] ?? null)
                        ? $offer['license_definition']['pricing']
                        : null;
                    $amountMinor = is_array($pricing) && is_int($pricing['amount_minor'] ?? null) ? $pricing['amount_minor'] : null;
                    $currency = is_array($pricing) && is_string($pricing['currency'] ?? null) ? $pricing['currency'] : 'EUR';
                    $billingPeriod = is_array($pricing) && is_string($pricing['billing_period'] ?? null) ? $pricing['billing_period'] : '';
                    $terms = is_array($offer['license_definition']['license_terms'] ?? null)
                        ? $offer['license_definition']['license_terms']
                        : null;
                    $offers[] = [
                        'id' => (string) $offer['id'],
                        'title' => is_string($offer['title'] ?? null) ? $offer['title'] : '',
                        'status' => is_string($offer['status'] ?? null) ? $offer['status'] : 'OPEN',
                        'discount_percent' => is_int($offer['discount_percent'] ?? null) ? $offer['discount_percent'] : 0,
                        'rebate_percent' => is_int($offer['rebate_percent'] ?? null)
                            ? $offer['rebate_percent']
                            : (is_int($offer['discount_percent'] ?? null) ? $offer['discount_percent'] : 0),
                        'sku_id' => is_string($offer['sku_id'] ?? null)
                            ? $offer['sku_id']
                            : (is_string($offer['license_definition']['sku_id'] ?? null) ? $offer['license_definition']['sku_id'] : ''),
                        'price_formatted' => $amountMinor !== null ? number_format($amountMinor / 100, 2, '.', '') . ' ' . $currency : '—',
                        'billing_period' => $billingPeriod,
                        'license_type' => is_array($terms) && is_string($terms['license_type'] ?? null) ? $terms['license_type'] : '',
                        'runtime_term' => is_array($terms) && is_string($terms['runtime_term'] ?? null) ? $terms['runtime_term'] : '',
                        'covered_platforms' => is_array($terms) ? $this->parsePlatforms($terms['covered_platforms'] ?? null) : [],
                        'web_domain_limit' => is_array($terms) && is_int($terms['web_domain_limit'] ?? null) ? $terms['web_domain_limit'] : null,
                        'valid_from' => is_string($offer['valid_from'] ?? null) ? $offer['valid_from'] : null,
                        'valid_to' => is_string($offer['valid_to'] ?? null) ? $offer['valid_to'] : null,
                        'checkout_ready' => ($offer['checkout_ready'] ?? false) === true,
                    ];
                }
            }
            $items[] = [
                'id' => (string) $row['id'],
                'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : '',
                'organization_id' => is_string($row['organization_id'] ?? null) ? $row['organization_id'] : '',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'OPEN',
                'offers' => $offers,
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /** @return array{listing_id: string, session: CentralSession} */
    public function optInGallery(CentralSession $session, string $applicationId, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($applicationId, 'application_id');
        $res = $this->api->authenticatedRequest($session, 'POST', '/gallery/listings', ['application_id' => $applicationId], $store);
        $data = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($data['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid gallery listing response.', 502);
        }
        return ['listing_id' => (string) $data['id'], 'session' => $res['session']];
    }

    public function closeGalleryListing(CentralSession $session, string $listingId, ?CentralSessionStore $store = null): CentralSession
    {
        $this->assertUuid($listingId, 'listing_id');
        $res = $this->api->authenticatedRequest($session, 'POST', '/gallery/listings/' . $listingId . '/close', null, $store);
        return $res['session'];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{offer_id: string, session: CentralSession}
     */
    public function activateSalesOffer(CentralSession $session, string $applicationId, array $input, ?CentralSessionStore $store = null): array
    {
        $this->assertUuid($applicationId, 'application_id');
        $skuId = is_string($input['sku_id'] ?? null) ? trim($input['sku_id']) : '';
        if ($skuId === '' || strlen($skuId) > 64) {
            throw new CentralBridgeError('validation_failed', 'Please select a valid sales matrix SKU.', 422);
        }
        $rebateRaw = $input['rebate_percent'] ?? 0;
        if (!is_numeric($rebateRaw)) {
            throw new CentralBridgeError('validation_failed', 'Invalid rebate percentage.', 422);
        }
        $rebate = (int) $rebateRaw;
        if ($rebate < 0 || $rebate > 90) {
            throw new CentralBridgeError('validation_failed', 'Rebate percentage must be between 0 and 90.', 422);
        }

        $payload = [
            'sku_id' => $skuId,
            'rebate_percent' => $rebate,
        ];

        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        if ($title !== '') {
            $payload['title'] = substr($title, 0, 255);
        }
        $licenseType = is_string($input['license_type'] ?? null) ? strtoupper(trim($input['license_type'])) : '';
        if (in_array($licenseType, self::LICENSE_TYPES, true)) {
            $payload['license_type'] = $licenseType;
        }
        $platforms = $this->parsePlatforms($input['covered_platforms'] ?? null);
        $webAppMode = !empty($input['web_app_mode']);
        if ($webAppMode) {
            $platforms = ['WEB'];
        }
        foreach (['seats' => 10000, 'devices_per_seat' => 100, 'web_domain_limit' => 10000] as $field => $max) {
            $raw = $input[$field] ?? null;
            if (is_string($raw) && trim($raw) === '') {
                continue;
            }
            if ($raw !== null && is_numeric($raw)) {
                $val = (int) $raw;
                if ($val >= 1 && $val <= $max) {
                    $payload[$field] = $val;
                }
            }
        }
        if (isset($payload['web_domain_limit'])) {
            if ($platforms === []) {
                $platforms = ['WEB'];
            } elseif ($platforms !== ['WEB']) {
                throw new CentralBridgeError(
                    'web_offer_invalid',
                    'Web Application offers with web_domain_limit must target only the WEB platform.',
                    422
                );
            }
        }
        if ($platforms !== []) {
            $payload['covered_platforms'] = $platforms;
        }
        foreach (['valid_from', 'valid_to'] as $dateField) {
            $iso = $this->normalizeIsoDateTime($input[$dateField] ?? null);
            if ($iso !== null) {
                $payload[$dateField] = $iso;
            }
        }

        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/commercial/applications/' . $applicationId . '/sales-offers/activate',
            $payload,
            $store,
        );
        $data = is_array($res['data']) ? $res['data'] : [];
        if (!Identifiers::uuid($data['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid sales offer response.', 502);
        }
        return ['offer_id' => (string) $data['id'], 'session' => $res['session']];
    }

    public function deactivateSalesOffer(CentralSession $session, string $offerId, ?CentralSessionStore $store = null): CentralSession
    {
        $this->assertUuid($offerId, 'offer_id');
        $res = $this->api->authenticatedRequest($session, 'POST', '/commercial/sales-offers/' . $offerId . '/deactivate', null, $store);
        return $res['session'];
    }

    /** @return array{application: array<string, mixed>, session: CentralSession} */
    private function transitionApplication(CentralSession $session, string $applicationId, string $action, ?CentralSessionStore $store): array
    {
        $this->assertUuid($applicationId, 'application_id');
        $res = $this->api->authenticatedRequest($session, 'POST', '/applications/' . $applicationId . '/' . $action, null, $store);
        return [
            'application' => $this->normalizeApplication($res['data']),
            'session' => $res['session'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function buildApplicationPayload(array $input): array
    {
        $name = trim(is_string($input['name'] ?? null) ? $input['name'] : '');
        $description = trim(is_string($input['description'] ?? null) ? $input['description'] : '');
        $platformSummary = trim(is_string($input['platform_summary'] ?? null) ? $input['platform_summary'] : '');
        $technology = trim(is_string($input['technology'] ?? null) ? $input['technology'] : '');
        $revenueModel = trim(is_string($input['revenue_model'] ?? null) ? $input['revenue_model'] : '');
        $riskLevel = strtoupper(trim(is_string($input['risk_level'] ?? null) ? $input['risk_level'] : 'LOW'));
        $ipStatus = strtoupper(trim(is_string($input['ip_ownership_status'] ?? null) ? $input['ip_ownership_status'] : 'DECLARED'));
        $privacyStatus = strtoupper(trim(is_string($input['privacy_status'] ?? null) ? $input['privacy_status'] : 'DECLARED'));
        $riskSummary = trim(is_string($input['risk_summary'] ?? null) ? $input['risk_summary'] : '');

        if ($name === '' || $description === '' || $platformSummary === '' || $technology === ''
            || $revenueModel === '' || $riskSummary === ''
            || !in_array($riskLevel, self::RISK_LEVELS, true)
            || !in_array($ipStatus, self::DECLARATION_STATUSES, true)
            || !in_array($privacyStatus, self::DECLARATION_STATUSES, true)) {
            throw new CentralBridgeError('validation_failed', 'Please fill in all required application fields.', 422);
        }

        $markets = [];
        $rawMarkets = is_string($input['markets'] ?? null) ? $input['markets'] : '';
        foreach (preg_split('/[\s,;]+/', strtoupper($rawMarkets)) ?: [] as $code) {
            if (preg_match('/^[A-Z]{2}$/D', $code) && !in_array($code, $markets, true)) {
                $markets[] = $code;
            }
        }

        return [
            'name' => substr($name, 0, 255),
            'description' => substr($description, 0, 5000),
            'platform_summary' => substr($platformSummary, 0, 500),
            'technology' => substr($technology, 0, 500),
            'revenue_model' => substr($revenueModel, 0, 500),
            'risk_level' => $riskLevel,
            'ip_ownership_status' => $ipStatus,
            'privacy_status' => $privacyStatus,
            'risk_summary' => substr($riskSummary, 0, 2000),
            'platforms' => $this->parsePlatforms($input['platforms'] ?? null),
            'markets' => $markets,
            'collects_personal_data' => !empty($input['collects_personal_data']),
            'targets_children' => !empty($input['targets_children']),
            'medical' => !empty($input['medical']),
            'financial' => !empty($input['financial']),
        ];
    }

    /** @return list<string> */
    private function parsePlatforms(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }
            $upper = strtoupper(trim($item));
            if (in_array($upper, self::PLATFORMS, true) && !in_array($upper, $out, true)) {
                $out[] = $upper;
            }
        }
        return $out;
    }

    private function normalizeIsoDateTime(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            $dt = new \DateTimeImmutable(trim($raw), new \DateTimeZone('UTC'));
            return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            throw new CentralBridgeError('validation_failed', 'Invalid date/time format.', 422);
        }
    }

    /** @return array<string, mixed> */
    private function normalizeApplication(mixed $raw): array
    {
        if (!is_array($raw) || !Identifiers::uuid($raw['id'] ?? null)) {
            throw new CentralBridgeError('invalid_response', 'Invalid application payload from central API.', 502);
        }
        $practices = is_array($raw['data_practices'] ?? null) ? $raw['data_practices'] : [];
        $risk = is_array($raw['risk'] ?? null) ? $raw['risk'] : [];
        return [
            'id' => (string) $raw['id'],
            'organization_id' => is_string($raw['organization_id'] ?? null) ? $raw['organization_id'] : '',
            'name' => is_string($raw['name'] ?? null) ? $raw['name'] : 'Untitled',
            'slug' => is_string($raw['slug'] ?? null) ? $raw['slug'] : '',
            'description' => is_string($raw['description'] ?? null) ? $raw['description'] : '',
            'platform_summary' => is_string($raw['platform_summary'] ?? null) ? $raw['platform_summary'] : '',
            'technology' => is_string($raw['technology'] ?? null) ? $raw['technology'] : '',
            'revenue_model' => is_string($raw['revenue_model'] ?? null) ? $raw['revenue_model'] : '',
            'icon_url' => is_string($raw['icon_url'] ?? null) ? $raw['icon_url'] : null,
            'cover_url' => is_string($raw['cover_url'] ?? null) ? $raw['cover_url'] : null,
            'status' => is_string($raw['status'] ?? null) ? $raw['status'] : 'DRAFT',
            'risk_level' => is_string($raw['risk_level'] ?? null) ? $raw['risk_level'] : 'LOW',
            'ip_ownership_status' => is_string($raw['ip_ownership_status'] ?? null) ? $raw['ip_ownership_status'] : 'DECLARED',
            'privacy_status' => is_string($raw['privacy_status'] ?? null) ? $raw['privacy_status'] : 'DECLARED',
            'risk_summary' => is_string($risk['summary'] ?? null) ? $risk['summary'] : '',
            'platforms' => $this->parsePlatforms($raw['platforms'] ?? null),
            'markets' => is_array($raw['markets'] ?? null)
                ? array_values(array_filter($raw['markets'], 'is_string'))
                : [],
            'collects_personal_data' => ($practices['collects_personal_data'] ?? false) === true,
            'targets_children' => ($practices['targets_children'] ?? false) === true,
            'medical' => ($practices['medical'] ?? false) === true,
            'financial' => ($practices['financial'] ?? false) === true,
            'submitted_at' => is_string($raw['submitted_at'] ?? null) ? $raw['submitted_at'] : null,
            'approved_at' => is_string($raw['approved_at'] ?? null) ? $raw['approved_at'] : null,
            'published_at' => is_string($raw['published_at'] ?? null) ? $raw['published_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeArtifact(array $row, string $versionId): array
    {
        $size = is_int($row['size_bytes'] ?? null) ? $row['size_bytes'] : 0;
        return [
            'id' => (string) $row['id'],
            'version_id' => is_string($row['version_id'] ?? null) ? $row['version_id'] : $versionId,
            'file_name' => is_string($row['file_name'] ?? null) ? $row['file_name'] : 'artifact',
            'content_type' => is_string($row['content_type'] ?? null) ? $row['content_type'] : 'application/octet-stream',
            'size_bytes' => $size,
            'size_formatted' => $size >= 1048576
                ? number_format($size / 1048576, 2, '.', '') . ' MB'
                : number_format($size / 1024, 1, '.', '') . ' KB',
            'sha256' => is_string($row['sha256'] ?? null) ? $row['sha256'] : '',
            'kind' => is_string($row['kind'] ?? null) ? $row['kind'] : 'BINARY',
            'image_url' => is_string($row['image_url'] ?? null) ? $row['image_url'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizePublishingRequest(array $row, string $fallbackAppId): array
    {
        $checklist = [];
        if (is_array($row['checklist'] ?? null)) {
            foreach ($row['checklist'] as $item) {
                if (!is_array($item) || !is_string($item['key'] ?? null)) {
                    continue;
                }
                $checklist[] = [
                    'key' => $item['key'],
                    'status' => is_string($item['status'] ?? null) ? $item['status'] : 'PENDING',
                ];
            }
        }
        $events = is_array($row['events'] ?? null)
            ? array_values(array_filter($row['events'], 'is_string'))
            : [];
        return [
            'id' => (string) $row['id'],
            'application_id' => is_string($row['application_id'] ?? null) ? $row['application_id'] : $fallbackAppId,
            'application_version_id' => is_string($row['application_version_id'] ?? null) ? $row['application_version_id'] : '',
            'contract_id' => is_string($row['contract_id'] ?? null) ? $row['contract_id'] : '',
            'store' => is_string($row['store'] ?? null) ? $row['store'] : '',
            'publishing_model' => is_string($row['publishing_model'] ?? null) ? $row['publishing_model'] : '',
            'status' => is_string($row['status'] ?? null) ? $row['status'] : 'DRAFT',
            'credential_reference' => is_string($row['credential_reference'] ?? null) ? $row['credential_reference'] : null,
            'checklist' => $checklist,
            'events' => $events,
        ];
    }

    private function assertUuid(string $value, string $field): void
    {
        if (!Identifiers::uuid($value)) {
            throw new CentralBridgeError('validation_failed', 'Invalid ' . $field . '.', 422);
        }
    }
}
