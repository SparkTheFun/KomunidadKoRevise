<?php

declare(strict_types=1);

namespace KomunidadKo\Registration;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class OwnerApplicationReviewDeliveryException extends RuntimeException
{
}

final class OwnerApplicationReviewService
{
    private const PAGE_SIZE = 20;

    public function __construct(
        private PDO $pdo,
        private RegistrationMailer $mailer
    ) {
    }

    public function list(int $page = 1): array
    {
        if ($page < 1 || $page > 10000) {
            throw new InvalidArgumentException('Choose a valid registration page.');
        }

        $statement = $this->pdo->prepare(
            "SELECT b.id, b.reference_code, b.status, b.submitted_at,
                    b.applicant_position, b.hoa_name, b.hoa_registration_status,
                    r.id AS registration_request_id,
                    r.name AS request_name, r.email AS request_email,
                    r.phone AS request_phone, r.email_verified_at,
                    u.id AS owner_user_id, u.status AS owner_status
             FROM owner_registration_batches b
             LEFT JOIN account_registration_requests r
               ON r.id = b.registration_request_id
             LEFT JOIN users u ON u.id = b.owner_user_id
             WHERE b.status IN (
                'pending', 'under_review', 'needs_info', 'partially_approved',
                'approved', 'invited'
             )
             ORDER BY b.submitted_at DESC, b.id DESC
             LIMIT :limit OFFSET :offset"
        );
        $statement->bindValue(':limit', self::PAGE_SIZE + 1, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * self::PAGE_SIZE, PDO::PARAM_INT);
        $statement->execute();
        $batches = $statement->fetchAll();
        $hasMore = count($batches) > self::PAGE_SIZE;
        if ($hasMore) {
            array_pop($batches);
        }

        if ($batches === []) {
            return [
                'applications' => [],
                'has_more' => false,
                'page' => $page,
            ];
        }

        $batchIds = array_map(static fn (array $batch): int => (int) $batch['id'], $batches);
        $placeholders = [];
        $parameters = [];
        foreach ($batchIds as $index => $batchId) {
            $key = 'batch_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $batchId;
        }
        $inClause = implode(', ', $placeholders);

        $applicationStatement = $this->pdo->prepare(
            "SELECT a.id, a.registration_batch_id, a.reference_code,
                    a.subdivision_name, a.address, a.city_province,
                    a.public_description, a.applicant_name, a.applicant_email,
                    a.applicant_phone, a.applicant_role, a.status, a.admin_notes,
                    a.duplicate_conflict, a.submitted_at,
                    d.region_name, d.province_name, d.city_name, d.barangay_name,
                    d.street_address, d.postal_code, d.hoa_name AS subdivision_hoa_name,
                    d.dhsud_registration_status, d.dhsud_registration_number,
                    d.established_date, d.approximate_households
             FROM subdivision_applications a
             LEFT JOIN subdivision_application_details d ON d.application_id = a.id
             WHERE a.registration_batch_id IN ({$inClause})
             ORDER BY a.registration_batch_id, a.id"
        );
        $applicationStatement->execute($parameters);
        $applications = $applicationStatement->fetchAll();

        $documentStatement = $this->pdo->prepare(
            "SELECT id, registration_batch_id, application_id, document_type,
                    original_filename, content_type, file_size,
                    ocr_status, ocr_confidence, ocr_flags
             FROM subdivision_application_documents
             WHERE registration_batch_id IN ({$inClause})
             ORDER BY registration_batch_id, application_id NULLS FIRST, id"
        );
        $documentStatement->execute($parameters);
        $documentsByBatch = [];
        foreach ($documentStatement->fetchAll() as $document) {
            $batchId = (int) $document['registration_batch_id'];
            $documentsByBatch[$batchId][] = [
                'id' => (int) $document['id'],
                'application_id' => $document['application_id'] === null
                    ? null
                    : (int) $document['application_id'],
                'type' => $document['document_type'],
                'filename' => $document['original_filename'],
                'content_type' => $document['content_type'],
                'file_size' => (int) $document['file_size'],
                'ocr_status' => $document['ocr_status'],
                'ocr_confidence' => $document['ocr_confidence'] === null
                    ? null
                    : (float) $document['ocr_confidence'],
                'ocr_flags' => json_decode((string) $document['ocr_flags'], true) ?: [],
            ];
        }

        $applicationsByBatch = [];
        foreach ($applications as $application) {
            $batchId = (int) $application['registration_batch_id'];
            $applicationId = (int) $application['id'];
            $applicationDocuments = array_values(array_filter(
                $documentsByBatch[$batchId] ?? [],
                static fn (array $document): bool => $document['application_id'] === null
                    || $document['application_id'] === $applicationId
            ));
            $applicationsByBatch[$batchId][] = [
                'id' => $applicationId,
                'reference_code' => $application['reference_code'],
                'name' => $application['subdivision_name'],
                'address' => $application['address'],
                'city_province' => $application['city_province'],
                'public_description' => $application['public_description'],
                'applicant_name' => $application['applicant_name'],
                'applicant_email' => $application['applicant_email'],
                'applicant_phone' => $application['applicant_phone'],
                'applicant_role' => $application['applicant_role'],
                'status' => $application['status'],
                'admin_notes' => $application['admin_notes'],
                'duplicate_conflict' => (bool) $application['duplicate_conflict'],
                'submitted_at' => $application['submitted_at'],
                'location' => [
                    'region' => $application['region_name'],
                    'province' => $application['province_name'],
                    'city' => $application['city_name'],
                    'barangay' => $application['barangay_name'],
                    'street_address' => $application['street_address'],
                    'postal_code' => $application['postal_code'],
                ],
                'hoa' => [
                    'name' => $application['subdivision_hoa_name'],
                    'dhsud_status' => $application['dhsud_registration_status'],
                    'dhsud_number' => $application['dhsud_registration_number'],
                    'established_date' => $application['established_date'],
                    'approximate_households' => $application['approximate_households'],
                ],
                'documents' => $applicationDocuments,
            ];
        }

        $result = [];
        foreach ($batches as $batch) {
            $batchId = (int) $batch['id'];
            $apps = $applicationsByBatch[$batchId] ?? [];
            $result[] = [
                'id' => $batchId,
                'reference_code' => $batch['reference_code'],
                'status' => $batch['status'],
                'submitted_at' => $batch['submitted_at'],
                'applicant_position' => $batch['applicant_position'],
                'hoa_name' => $batch['hoa_name'],
                'hoa_registration_status' => $batch['hoa_registration_status'],
                'applicant' => [
                    'name' => $batch['request_name'] ?? ($apps[0]['applicant_name'] ?? ''),
                    'email' => $batch['request_email'] ?? ($apps[0]['applicant_email'] ?? ''),
                    'phone' => $batch['request_phone'] ?? ($apps[0]['applicant_phone'] ?? ''),
                    'email_verified' => $batch['email_verified_at'] !== null,
                ],
                'activation_pending' => $batch['owner_status'] === 'inactive',
                'subdivisions' => $apps,
            ];
        }

        return [
            'applications' => $result,
            'has_more' => $hasMore,
            'page' => $page,
        ];
    }

    public function review(
        int $applicationId,
        int $adminId,
        string $adminEmail,
        string $decision,
        string $notes,
        ?string $actorIp,
        string $userAgent
    ): array {
        if (!in_array($decision, ['under_review', 'needs_info', 'approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Choose a valid review decision.');
        }
        if (strlen($notes) > 4000) {
            throw new InvalidArgumentException('Review notes must be 4,000 characters or fewer.');
        }
        if (in_array($decision, ['needs_info', 'rejected'], true) && trim($notes) === '') {
            throw new InvalidArgumentException('Add a message for the subdivision owner before continuing.');
        }

        $delivery = null;
        $this->pdo->beginTransaction();
        try {
            $applicationStatement = $this->pdo->prepare(
                "SELECT a.id, a.registration_batch_id, a.reference_code,
                        a.subdivision_name, a.address, a.city_province, a.status,
                        a.applicant_name, a.applicant_email,
                        b.reference_code AS batch_reference_code,
                        b.registration_request_id, b.owner_user_id
                 FROM subdivision_applications a
                 JOIN owner_registration_batches b ON b.id = a.registration_batch_id
                 WHERE a.id = :application_id
                 FOR UPDATE OF b, a"
            );
            $applicationStatement->execute(['application_id' => $applicationId]);
            $application = $applicationStatement->fetch();
            if (!is_array($application)) {
                throw new InvalidArgumentException('This registration could not be found.');
            }
            if (!in_array($application['status'], ['pending', 'under_review', 'needs_info'], true)) {
                throw new InvalidArgumentException('This subdivision has already been reviewed.');
            }

            $request = null;
            if ($application['registration_request_id'] !== null) {
                $requestStatement = $this->pdo->prepare(
                    'SELECT id, name, email, phone, email_verified_at, status, user_id, tenant_id
                     FROM account_registration_requests
                     WHERE id = :id
                     FOR UPDATE'
                );
                $requestStatement->execute(['id' => $application['registration_request_id']]);
                $request = $requestStatement->fetch();
            }

            $ownerName = is_array($request)
                ? $request['name']
                : $application['applicant_name'];
            $ownerEmail = is_array($request)
                ? $request['email']
                : $application['applicant_email'];
            $ownerPhone = is_array($request)
                ? $request['phone']
                : null;
            $previousStatus = $application['status'];
            $ownerUserId = $application['owner_user_id'] === null
                ? null
                : (int) $application['owner_user_id'];
            $tenantId = null;

            if ($decision === 'approved') {
                if (
                    !is_array($request)
                    || $request['email_verified_at'] === null
                    || !in_array($request['status'], ['pending_review', 'approved'], true)
                    || filter_var($request['email'], FILTER_VALIDATE_EMAIL) === false
                ) {
                    throw new InvalidArgumentException(
                        'The owner email must be verified before an application can be approved.'
                    );
                }

                $tenantId = $this->createTenant(
                    $application['subdivision_name'],
                    $application['address'],
                    $application['city_province']
                );
                $ownerUserId = $this->getOrCreateOwner(
                    $application,
                    $request,
                    $tenantId
                );
                $this->addOwnerToTenant($ownerUserId, $tenantId);

                $approveApplication = $this->pdo->prepare(
                    "UPDATE subdivision_applications
                     SET status = 'approved',
                         reviewer_user_id = :reviewer_id,
                         reviewed_at = CURRENT_TIMESTAMP,
                         admin_notes = NULLIF(:notes, ''),
                         public_admin_message = NULL,
                         rejection_reason = NULL,
                         tenant_id = :tenant_id,
                         account_user_id = :user_id,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id"
                );
                $approveApplication->execute([
                    'reviewer_id' => $adminId,
                    'notes' => trim($notes),
                    'tenant_id' => $tenantId,
                    'user_id' => $ownerUserId,
                    'id' => $applicationId,
                ]);
                $this->pdo->prepare(
                    'UPDATE owner_registration_batches
                     SET owner_user_id = :user_id, updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id'
                )->execute([
                    'user_id' => $ownerUserId,
                    'id' => $application['registration_batch_id'],
                ]);
                $this->pdo->prepare(
                    "UPDATE account_registration_requests
                     SET status = 'approved',
                         assigned_role = 'hoa_admin',
                         tenant_id = COALESCE(tenant_id, :tenant_id),
                         user_id = :user_id,
                         reviewed_by = :reviewer_id,
                         review_notes = NULLIF(:notes, ''),
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id"
                )->execute([
                    'tenant_id' => $tenantId,
                    'user_id' => $ownerUserId,
                    'reviewer_id' => $adminId,
                    'notes' => trim($notes),
                    'id' => $request['id'],
                ]);

                $ownerStatus = $this->ownerStatus($ownerUserId);
                if ($ownerStatus === 'inactive') {
                    $delivery = [
                        'type' => 'activation',
                        'email' => $ownerEmail,
                        'name' => $ownerName,
                        'token' => $this->issueActivationToken($ownerUserId),
                    ];
                }
            } elseif ($decision === 'under_review') {
                $this->pdo->prepare(
                    "UPDATE subdivision_applications
                     SET status = 'under_review',
                         reviewer_user_id = :reviewer_id,
                         reviewed_at = CURRENT_TIMESTAMP,
                         admin_notes = NULLIF(:notes, ''),
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id"
                )->execute([
                    'reviewer_id' => $adminId,
                    'notes' => trim($notes),
                    'id' => $applicationId,
                ]);
            } else {
                $eventType = $decision === 'needs_info' ? 'needs_info' : 'rejected';
                $this->pdo->prepare(
                    'UPDATE subdivision_applications
                     SET status = :status,
                         reviewer_user_id = :reviewer_id,
                         reviewed_at = CURRENT_TIMESTAMP,
                         admin_notes = :admin_notes,
                         public_admin_message = :public_message,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id'
                )->execute([
                    'status' => $decision,
                    'reviewer_id' => $adminId,
                    'admin_notes' => trim($notes),
                    'public_message' => trim($notes),
                    'id' => $applicationId,
                ]);
                if (is_array($request)) {
                    $this->pdo->prepare(
                        'UPDATE account_registration_requests
                         SET review_notes = :notes,
                             reviewed_by = :reviewer_id,
                             updated_at = CURRENT_TIMESTAMP
                         WHERE id = :id'
                    )->execute([
                        'notes' => trim($notes),
                        'reviewer_id' => $adminId,
                        'id' => $request['id'],
                    ]);
                }
                if (is_array($request) && $decision === 'needs_info') {
                    $delivery = [
                        'type' => 'review_message',
                        'email' => $ownerEmail,
                        'name' => $ownerName,
                        'reference' => $application['batch_reference_code'],
                        'message' => trim($notes),
                    ];
                } elseif (is_array($request) && $decision === 'rejected') {
                    $delivery = [
                        'type' => 'review_message',
                        'email' => $ownerEmail,
                        'name' => $ownerName,
                        'reference' => $application['batch_reference_code'],
                        'message' => trim($notes),
                    ];
                }
            }

            $newStatus = $decision;
            $eventType = match ($decision) {
                'under_review' => 'review_started',
                'needs_info' => 'needs_info',
                'approved' => 'approved',
                'rejected' => 'rejected',
            };
            $this->recordEvent(
                $applicationId,
                $adminId,
                $adminEmail,
                $eventType,
                $previousStatus,
                $newStatus,
                trim($notes),
                $actorIp,
                $userAgent
            );

            $batchStatus = $this->updateBatchStatus((int) $application['registration_batch_id']);
            if (is_array($request) && $decision === 'rejected' && $batchStatus === 'rejected') {
                $this->pdo->prepare(
                    "UPDATE account_registration_requests
                     SET status = 'rejected', reviewed_by = :reviewer_id,
                         review_notes = :notes, updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND status <> 'approved'"
                )->execute([
                    'reviewer_id' => $adminId,
                    'notes' => trim($notes),
                    'id' => $request['id'],
                ]);
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        if (is_array($delivery)) {
            try {
                if ($delivery['type'] === 'activation') {
                    $this->mailer->sendOwnerActivationLink(
                        $delivery['email'],
                        $delivery['name'],
                        $this->activationUrl($delivery['token'])
                    );
                    $this->pdo->prepare(
                        "UPDATE owner_registration_batches
                         SET status = 'invited', updated_at = CURRENT_TIMESTAMP
                         WHERE owner_user_id = :user_id AND status = 'approved'"
                    )->execute(['user_id' => $ownerUserId]);
                } else {
                    $this->mailer->sendOwnerReviewMessage(
                        $delivery['email'],
                        $delivery['name'],
                        $delivery['reference'],
                        $delivery['message']
                    );
                }
            } catch (Throwable $exception) {
                error_log('KomunidadKo owner review email failed: ' . $exception->getMessage());
                throw new OwnerApplicationReviewDeliveryException(
                    $decision === 'approved'
                        ? 'The application was approved, but the activation email was not sent. Use “Resend activation” to try again.'
                        : 'The review decision was saved, but the owner notification email was not sent.'
                );
            }
        }

        return [
            'application_id' => $applicationId,
            'decision' => $decision,
            'message' => $decision === 'approved'
                ? 'Subdivision approved. The owner has been sent an account activation link.'
                : 'The review decision was saved.',
        ];
    }

    public function resendActivation(int $batchId): array
    {
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "SELECT b.id, b.status, b.owner_user_id, u.name, u.email, u.status AS owner_status
                 FROM owner_registration_batches b
                 JOIN users u ON u.id = b.owner_user_id
                 WHERE b.id = :id
                   AND u.role = 'hoa_admin'
                   AND u.deleted_at IS NULL
                 FOR UPDATE OF b, u"
            );
            $statement->execute(['id' => $batchId]);
            $batch = $statement->fetch();
            if (!is_array($batch) || $batch['owner_status'] !== 'inactive') {
                throw new InvalidArgumentException('There is no inactive owner account to activate for this registration.');
            }

            $token = $this->issueActivationToken((int) $batch['owner_user_id']);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        try {
            $this->mailer->sendOwnerActivationLink(
                $batch['email'],
                $batch['name'],
                $this->activationUrl($token)
            );
            $this->pdo->prepare(
                "UPDATE owner_registration_batches
                 SET status = 'invited', updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND status = 'approved'"
            )->execute(['id' => $batchId]);
        } catch (Throwable $exception) {
            error_log('KomunidadKo owner activation resend failed: ' . $exception->getMessage());
            throw new OwnerApplicationReviewDeliveryException(
                'A new activation link was created, but the email could not be sent. Check the configured mail transport and try again.'
            );
        }

        return ['message' => 'A new activation link was sent to the owner.'];
    }

    private function createTenant(string $name, string $address, string $cityProvince): int
    {
        $baseSlug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-'));
        if ($baseSlug === '') {
            $baseSlug = 'community';
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $suffix = bin2hex(random_bytes(4));
            $slug = substr($baseSlug, 0, 230) . '-' . $suffix;
            $code = 'KK-' . strtoupper(bin2hex(random_bytes(6)));
            $exists = $this->pdo->prepare(
                'SELECT 1 FROM tenants WHERE slug = :slug OR code = :code LIMIT 1'
            );
            $exists->execute(['slug' => $slug, 'code' => $code]);
            if ($exists->fetchColumn() !== false) {
                continue;
            }

            $insert = $this->pdo->prepare(
                "INSERT INTO tenants (
                    name, slug, code, address, city_province, timezone, status,
                    created_at, updated_at
                 ) VALUES (
                    :name, :slug, :code, :address, :city_province, 'Asia/Manila',
                    'onboarding', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                 )
                 RETURNING id"
            );
            $insert->execute([
                'name' => $name,
                'slug' => $slug,
                'code' => $code,
                'address' => $address,
                'city_province' => $cityProvince,
            ]);

            return (int) $insert->fetchColumn();
        }

        throw new RuntimeException('A unique community account could not be created.');
    }

    private function getOrCreateOwner(array $application, array $request, int $tenantId): int
    {
        if ($application['owner_user_id'] !== null) {
            $statement = $this->pdo->prepare(
                'SELECT id, email, role FROM users WHERE id = :id AND deleted_at IS NULL FOR UPDATE'
            );
            $statement->execute(['id' => $application['owner_user_id']]);
            $owner = $statement->fetch();
            if (
                !is_array($owner)
                || $owner['role'] !== 'hoa_admin'
                || strcasecmp($owner['email'], $request['email']) !== 0
            ) {
                throw new InvalidArgumentException('The owner account does not match the verified registration email.');
            }
            $this->pdo->prepare(
                'UPDATE users
                 SET tenant_id = COALESCE(tenant_id, :tenant_id), updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id'
            )->execute(['tenant_id' => $tenantId, 'id' => $owner['id']]);

            return (int) $owner['id'];
        }

        $existing = $this->pdo->prepare(
            'SELECT 1 FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1'
        );
        $existing->execute(['email' => $request['email']]);
        if ($existing->fetchColumn() !== false) {
            throw new InvalidArgumentException(
                'This email already belongs to an account. Resolve the existing account before approving this registration.'
            );
        }

        $insert = $this->pdo->prepare(
            "INSERT INTO users (
                tenant_id, name, email, email_verified_at, phone, password,
                role, status, created_at, updated_at
             ) VALUES (
                :tenant_id, :name, :email, :email_verified_at, :phone, :password,
                'hoa_admin', 'inactive', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
             )
             RETURNING id"
        );
        $insert->execute([
            'tenant_id' => $tenantId,
            'name' => $request['name'],
            'email' => $request['email'],
            'email_verified_at' => $request['email_verified_at'],
            'phone' => $request['phone'],
            'password' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
        ]);
        $ownerUserId = (int) $insert->fetchColumn();
        $this->pdo->prepare(
            'UPDATE owner_registration_batches
             SET owner_user_id = :user_id, updated_at = CURRENT_TIMESTAMP
             WHERE id = :batch_id'
        )->execute([
            'user_id' => $ownerUserId,
            'batch_id' => $application['registration_batch_id'],
        ]);

        return $ownerUserId;
    }

    private function addOwnerToTenant(int $ownerUserId, int $tenantId): void
    {
        $hasPrimary = $this->pdo->prepare(
            'SELECT 1 FROM user_tenants WHERE user_id = :user_id AND is_primary = TRUE LIMIT 1'
        );
        $hasPrimary->execute(['user_id' => $ownerUserId]);
        $this->pdo->prepare(
            "INSERT INTO user_tenants (user_id, tenant_id, role, is_primary, created_at)
             VALUES (:user_id, :tenant_id, 'hoa_admin', :is_primary, CURRENT_TIMESTAMP)
             ON CONFLICT (user_id, tenant_id) DO NOTHING"
        )->execute([
            'user_id' => $ownerUserId,
            'tenant_id' => $tenantId,
            'is_primary' => $hasPrimary->fetchColumn() === false,
        ]);
    }

    private function ownerStatus(int $ownerUserId): ?string
    {
        $statement = $this->pdo->prepare('SELECT status FROM users WHERE id = :id');
        $statement->execute(['id' => $ownerUserId]);
        $status = $statement->fetchColumn();

        return is_string($status) ? $status : null;
    }

    private function issueActivationToken(int $ownerUserId): string
    {
        $token = bin2hex(random_bytes(32));
        $statement = $this->pdo->prepare(
            "INSERT INTO owner_account_activation_tokens (user_id, token_hash, expires_at, created_at)
             VALUES (:user_id, :token_hash, CURRENT_TIMESTAMP + INTERVAL '24 hours', CURRENT_TIMESTAMP)
             ON CONFLICT (user_id) DO UPDATE
             SET token_hash = EXCLUDED.token_hash,
                 expires_at = EXCLUDED.expires_at,
                 created_at = CURRENT_TIMESTAMP"
        );
        $statement->execute([
            'user_id' => $ownerUserId,
            'token_hash' => hash('sha256', $token),
        ]);

        return $token;
    }

    private function activationUrl(string $token): string
    {
        $appUrl = \Database::env('APP_URL', 'http://localhost/KomunidadKo');
        if (!is_string($appUrl)) {
            throw new RuntimeException('The application URL is not configured.');
        }
        $parts = parse_url($appUrl);
        if (
            $parts === false
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new RuntimeException('APP_URL must be an absolute HTTP or HTTPS URL without credentials or query values.');
        }

        return rtrim($appUrl, '/') . '/activate-owner/?token=' . rawurlencode($token);
    }

    private function updateBatchStatus(int $batchId): string
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    COUNT(*) FILTER (WHERE status = 'approved') AS approved,
                    COUNT(*) FILTER (WHERE status = 'rejected') AS rejected,
                    COUNT(*) FILTER (WHERE status = 'needs_info') AS needs_info,
                    COUNT(*) FILTER (WHERE status = 'under_review') AS under_review
             FROM subdivision_applications
             WHERE registration_batch_id = :batch_id"
        );
        $statement->execute(['batch_id' => $batchId]);
        $counts = $statement->fetch();
        $total = (int) ($counts['total'] ?? 0);
        $approved = (int) ($counts['approved'] ?? 0);
        $rejected = (int) ($counts['rejected'] ?? 0);
        $needsInfo = (int) ($counts['needs_info'] ?? 0);
        $underReview = (int) ($counts['under_review'] ?? 0);
        $ownerStatus = $this->pdo->prepare(
            'SELECT u.status
             FROM owner_registration_batches b
             LEFT JOIN users u ON u.id = b.owner_user_id
             WHERE b.id = :batch_id'
        );
        $ownerStatus->execute(['batch_id' => $batchId]);
        $ownerAccountStatus = $ownerStatus->fetchColumn();

        if ($total > 0 && $approved === $total) {
            $status = $ownerAccountStatus === 'active' ? 'active' : 'approved';
        } elseif ($approved > 0) {
            $status = 'partially_approved';
        } elseif ($total > 0 && $rejected === $total) {
            $status = 'rejected';
        } elseif ($needsInfo > 0) {
            $status = 'needs_info';
        } elseif ($underReview > 0) {
            $status = 'under_review';
        } else {
            $status = 'pending';
        }

        $this->pdo->prepare(
            'UPDATE owner_registration_batches
             SET status = :status, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        )->execute(['status' => $status, 'id' => $batchId]);

        return $status;
    }

    private function recordEvent(
        int $applicationId,
        int $adminId,
        string $adminEmail,
        string $eventType,
        string $previousStatus,
        string $newStatus,
        string $notes,
        ?string $actorIp,
        string $userAgent
    ): void {
        $statement = $this->pdo->prepare(
            "INSERT INTO subdivision_application_events (
                application_id, actor_user_id, actor_type, actor_email, actor_ip,
                user_agent, event_type, previous_status, new_status, notes,
                reason, created_at
             ) VALUES (
                :application_id, :actor_user_id, 'admin', :actor_email,
                CAST(:actor_ip AS inet), :user_agent, :event_type,
                :previous_status, :new_status, NULLIF(:notes, ''),
                NULLIF(:reason, ''), CURRENT_TIMESTAMP
             )"
        );
        $statement->execute([
            'application_id' => $applicationId,
            'actor_user_id' => $adminId,
            'actor_email' => $adminEmail,
            'actor_ip' => $actorIp,
            'user_agent' => substr($userAgent, 0, 1000),
            'event_type' => $eventType,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'notes' => $notes,
            'reason' => $notes,
        ]);
    }
}
