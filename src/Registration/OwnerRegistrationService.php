<?php

declare(strict_types=1);

namespace KomunidadKo\Registration;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use KomunidadKo\Ocr\TesseractOcr;
use KomunidadKo\Security\PrivateDocumentStorage;

final class OwnerRegistrationService
{
    private const MAX_SUBDIVISIONS = 10;
    private const MAX_FILE_BYTES = 5 * 1024 * 1024;
    private const MAX_TOTAL_FILE_BYTES = 20 * 1024 * 1024;
    private const OTP_LIFETIME_MINUTES = 5;
    private const OTP_RESEND_DELAY_SECONDS = 60;
    private const MAX_OTP_ATTEMPTS = 5;

    public function __construct(
        private PDO $pdo,
        private RegistrationMailer $mailer
    ) {
    }

    public function submit(
        array $payload,
        array $uploads,
        string $sessionHash,
        ?string $actorIp,
        string $userAgent
    ): array {
        $this->validateSessionHash($sessionHash);
        $registration = $this->validateRegistration($payload);
        $registration['subdivisions'] = $this->resolveSubdivisionLocations(
            $registration['subdivisions']
        );
        $documents = $this->validateUploads($uploads, $registration);

        $storedFiles = [];
        $this->pdo->beginTransaction();
        try {
            $this->expireOldPendingRequest($registration['email']);
            $existing = $this->findActiveRequest($registration['email']);
            if (is_array($existing)) {
                if (
                    $existing['status'] === 'email_pending'
                    && $this->otpBelongsToSession((int) $existing['id'], $sessionHash)
                ) {
                    $reference = $this->registrationReference((int) $existing['id']);
                    $this->pdo->commit();

                    return [
                        'request_id' => (int) $existing['id'],
                        'verification_required' => true,
                        'email' => $registration['email'],
                        'registration' => ['reference_code' => $reference],
                        'resend_wait_seconds' => $this->resendWaitSeconds((int) $existing['id']),
                        'message' => 'This registration is already saved. Check your email for the verification code.',
                    ];
                }

                throw new OwnerRegistrationConflictException(
                    'An active registration already uses this email address. Verify its code or contact the KomunidadKo administrator.'
                );
            }

            $requestId = $this->createRegistrationRequest($registration, $actorIp);
            $batchId = $this->createRegistrationBatch($requestId, $registration);
            $this->createSubdivisionApplications(
                $batchId,
                $registration,
                $actorIp,
                $userAgent
            );
            $storedFiles = $this->storeUploads($documents);
            $this->createDocumentRecords($batchId, $storedFiles);
            $code = $this->createOtp($requestId, $registration['email'], $sessionHash);
            $referenceCode = $this->batchReference($batchId);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->removeStoredFiles($storedFiles);
            if ($exception instanceof PDOException && $exception->getCode() === '23505') {
                throw new OwnerRegistrationConflictException(
                    'An active registration already uses this email address. Verify its code or contact the KomunidadKo administrator.',
                    0,
                    $exception
                );
            }
            throw $exception;
        }

        try {
            $this->mailer->sendOwnerRegistrationCode($registration['email'], $code);
        } catch (Throwable $exception) {
            error_log('KomunidadKo owner registration verification email failed: ' . $exception->getMessage());
            throw new OwnerRegistrationDeliveryException(
                $requestId,
                $referenceCode,
                $registration['email'],
                $exception
            );
        }

        return [
            'request_id' => $requestId,
            'verification_required' => true,
            'email' => $registration['email'],
            'registration' => ['reference_code' => $referenceCode],
            'resend_wait_seconds' => self::OTP_RESEND_DELAY_SECONDS,
            'message' => 'We sent a six-digit verification code to your email address.',
        ];
    }

    public function verifyEmail(int $requestId, string $sessionHash, string $code): array
    {
        $this->validateSessionHash($sessionHash);
        if (preg_match('/\A\d{6}\z/', $code) !== 1) {
            throw new InvalidArgumentException('Enter the six-digit verification code.');
        }

        $this->pdo->beginTransaction();
        try {
            $requestStatement = $this->pdo->prepare(
                "SELECT r.id, r.status, r.email, b.id AS batch_id, b.reference_code
                 FROM account_registration_requests r
                 JOIN owner_registration_batches b ON b.registration_request_id = r.id
                 WHERE r.id = :request_id
                 FOR UPDATE OF r, b"
            );
            $requestStatement->execute(['request_id' => $requestId]);
            $request = $requestStatement->fetch();
            if (!is_array($request) || $request['status'] !== 'email_pending') {
                throw new InvalidArgumentException('This verification request is invalid or has expired.');
            }

            if ($this->expireRequestIfNeeded($requestId, (int) $request['batch_id'])) {
                $this->pdo->commit();
                throw new OwnerRegistrationExpiredException(
                    'This verification request has expired. Review your registration and submit it again.'
                );
            }

            $otpStatement = $this->pdo->prepare(
                "SELECT id, otp_code_hash, attempts,
                        CASE WHEN expires_at > CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS is_valid
                 FROM auth_email_otps
                 WHERE purpose = 'account_registration'
                   AND request_id = :request_id
                   AND session_hash = :session_hash
                 FOR UPDATE"
            );
            $otpStatement->execute([
                'request_id' => $requestId,
                'session_hash' => $sessionHash,
            ]);
            $otp = $otpStatement->fetch();
            if (
                !is_array($otp)
                || (int) $otp['attempts'] >= self::MAX_OTP_ATTEMPTS
                || (int) $otp['is_valid'] !== 1
            ) {
                throw new InvalidArgumentException('The verification code is invalid or has expired. Request a new code.');
            }

            if (!password_verify($code, $otp['otp_code_hash'])) {
                $this->pdo->prepare(
                    'UPDATE auth_email_otps
                     SET attempts = attempts + 1, updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id'
                )->execute(['id' => $otp['id']]);
                $this->pdo->commit();
                throw new InvalidArgumentException('The verification code is incorrect.');
            }

            $this->pdo->prepare(
                "UPDATE account_registration_requests
                 SET status = 'pending_review',
                     email_verified_at = CURRENT_TIMESTAMP,
                     draft_expires_at = NULL,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND status = 'email_pending'"
            )->execute(['id' => $requestId]);
            $this->pdo->prepare(
                "UPDATE owner_registration_batches
                 SET status = 'pending', updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND status = 'email_unverified'"
            )->execute(['id' => $request['batch_id']]);
            $this->recordEmailVerifiedEvents((int) $request['batch_id']);
            $this->pdo->prepare('DELETE FROM auth_email_otps WHERE id = :id')
                ->execute(['id' => $otp['id']]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return [
            'reference_code' => $request['reference_code'],
            'email' => $request['email'],
        ];
    }

    public function resendVerificationCode(int $requestId, string $sessionHash): array
    {
        $this->validateSessionHash($sessionHash);
        $this->pdo->beginTransaction();
        try {
            $requestStatement = $this->pdo->prepare(
                "SELECT r.id, r.status, r.email, b.id AS batch_id, b.reference_code
                 FROM account_registration_requests r
                 JOIN owner_registration_batches b ON b.registration_request_id = r.id
                 WHERE r.id = :request_id
                 FOR UPDATE OF r, b"
            );
            $requestStatement->execute(['request_id' => $requestId]);
            $request = $requestStatement->fetch();
            if (!is_array($request) || $request['status'] !== 'email_pending') {
                throw new InvalidArgumentException('This verification request is invalid or has expired.');
            }
            if ($this->expireRequestIfNeeded($requestId, (int) $request['batch_id'])) {
                $this->pdo->commit();
                throw new OwnerRegistrationExpiredException(
                    'This verification request has expired. Review your registration and submit it again.'
                );
            }

            $otpStatement = $this->pdo->prepare(
                "SELECT id, created_at
                 FROM auth_email_otps
                 WHERE purpose = 'account_registration'
                   AND request_id = :request_id
                   AND session_hash = :session_hash
                 FOR UPDATE"
            );
            $otpStatement->execute([
                'request_id' => $requestId,
                'session_hash' => $sessionHash,
            ]);
            $otp = $otpStatement->fetch();
            if (is_array($otp)) {
                $wait = $this->resendWaitSeconds((int) $request['id']);
                if ($wait > 0) {
                    $this->pdo->commit();
                    throw new OwnerRegistrationRateLimitException($wait);
                }
            }

            $code = $this->createOtp((int) $request['id'], $request['email'], $sessionHash);
            $referenceCode = $request['reference_code'];
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        try {
            $this->mailer->sendOwnerRegistrationCode($request['email'], $code);
        } catch (Throwable $exception) {
            error_log('KomunidadKo owner registration verification resend failed: ' . $exception->getMessage());
            throw new OwnerRegistrationDeliveryException(
                $requestId,
                $referenceCode,
                $request['email'],
                $exception
            );
        }

        return [
            'message' => 'A new verification code was sent to your email address.',
            'resend_wait_seconds' => self::OTP_RESEND_DELAY_SECONDS,
        ];
    }

    public function pendingRegistration(int $requestId): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                "SELECT r.email, r.status, b.id AS batch_id, b.reference_code
                 FROM account_registration_requests r
                 JOIN owner_registration_batches b ON b.registration_request_id = r.id
                 WHERE r.id = :request_id
                 FOR UPDATE OF r, b"
            );
            $statement->execute(['request_id' => $requestId]);
            $registration = $statement->fetch();
            if (!is_array($registration) || $registration['status'] !== 'email_pending') {
                $this->pdo->commit();
                return null;
            }

            if ($this->expireRequestIfNeeded($requestId, (int) $registration['batch_id'])) {
                $this->pdo->commit();
                return [
                    'status' => 'expired',
                    'message' => 'Your email verification window expired. Review your details and submit the registration again.',
                ];
            }

            $result = [
                'status' => 'verification_pending',
                'email' => $registration['email'],
                'registration' => ['reference_code' => $registration['reference_code']],
                'resend_wait_seconds' => $this->resendWaitSeconds($requestId),
            ];
            $this->pdo->commit();

            return $result;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function completedRegistration(string $referenceCode): array
    {
        return [
            'status' => 'complete',
            'registration' => ['reference_code' => $referenceCode],
            'message' => 'Your email is verified. Your registration is now in the administrator review queue.',
        ];
    }

    private function validateRegistration(array $input): array
    {
        $name = $this->requiredText($input['name'] ?? null, 'Enter your full name.', 255);
        $email = strtolower($this->requiredText($input['email'] ?? null, 'Enter an email address.', 254));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }

        $phone = $this->requiredText($input['phone'] ?? null, 'Enter a contact number.', 32);
        $phoneDigits = preg_replace('/\D/', '', $phone) ?? '';
        if (
            preg_match('/\A\+?[0-9().\-\s]+\z/', $phone) !== 1
            || strlen($phoneDigits) < 7
            || strlen($phoneDigits) > 15
        ) {
            throw new InvalidArgumentException('Enter a contact number with 7 to 15 digits.');
        }

        $positions = [
            'president',
            'vice_president',
            'secretary',
            'treasurer',
            'authorized_representative',
            'other_officer',
        ];
        $position = $input['applicant_position'] ?? null;
        if (!is_string($position) || !in_array($position, $positions, true)) {
            throw new InvalidArgumentException('Choose your position in the HOA.');
        }

        $hoaName = $this->requiredText($input['hoa_name'] ?? null, 'Enter the official HOA name.', 255);
        $hoaStatuses = ['dhsud_registered', 'not_yet_registered'];
        $hoaStatus = $input['hoa_registration_status'] ?? null;
        if (!is_string($hoaStatus) || !in_array($hoaStatus, $hoaStatuses, true)) {
            throw new InvalidArgumentException('Choose the HOA registration status.');
        }

        $registrationNumber = $this->optionalText(
            $input['hoa_registration_number'] ?? null,
            'DHSUD registration number',
            100
        );
        if ($hoaStatus === 'dhsud_registered' && $registrationNumber === '') {
            throw new InvalidArgumentException('Enter the DHSUD registration number.');
        }

        $establishedDate = $this->optionalText($input['hoa_established_date'] ?? null, 'Date established', 10);
        if ($establishedDate !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $establishedDate);
            if (
                $date === false
                || $date->format('Y-m-d') !== $establishedDate
                || $date > new DateTimeImmutable('today')
            ) {
                throw new InvalidArgumentException('Enter a valid date established that is not in the future.');
            }
        }

        if (($input['privacy_consent'] ?? false) !== true) {
            throw new InvalidArgumentException('Confirm that your supporting documents may be used to review this registration.');
        }
        if (($input['accuracy_confirmation'] ?? false) !== true) {
            throw new InvalidArgumentException('Confirm that the registration information is accurate and authorized.');
        }

        $subdivisions = $input['subdivisions'] ?? null;
        if (
            !is_array($subdivisions)
            || !array_is_list($subdivisions)
            || count($subdivisions) < 1
            || count($subdivisions) > self::MAX_SUBDIVISIONS
        ) {
            throw new InvalidArgumentException('Add between 1 and 10 subdivisions.');
        }

        $validatedSubdivisions = [];
        foreach ($subdivisions as $index => $subdivision) {
            if (!is_array($subdivision)) {
                throw new InvalidArgumentException('Subdivision ' . ($index + 1) . ' has invalid details.');
            }

            $validatedSubdivisions[] = [
                'subdivision_name' => $this->requiredText(
                    $subdivision['subdivision_name'] ?? null,
                    'Enter the name for subdivision ' . ($index + 1) . '.',
                    255
                ),
                'region_code' => $this->locationCode($subdivision['region_code'] ?? null, 'Choose a region.'),
                'province_code' => $this->optionalLocationCode($subdivision['province_code'] ?? null),
                'city_code' => $this->locationCode(
                    $subdivision['city_code'] ?? null,
                    'Choose a city or municipality.'
                ),
                'barangay_code' => $this->locationCode($subdivision['barangay_code'] ?? null, 'Choose a barangay.'),
                'street_address' => $this->requiredText(
                    $subdivision['street_address'] ?? null,
                    'Enter the street or house number for subdivision ' . ($index + 1) . '.',
                    255
                ),
                'postal_code' => $this->optionalPostalCode($subdivision['postal_code'] ?? null),
            ];
        }

        return [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'applicant_position' => $position,
            'hoa_name' => $hoaName,
            'hoa_registration_status' => $hoaStatus,
            'hoa_registration_number' => $hoaStatus === 'dhsud_registered'
                ? $registrationNumber
                : null,
            'hoa_established_date' => $establishedDate === '' ? null : $establishedDate,
            'privacy_consent' => true,
            'accuracy_confirmation' => true,
            'subdivisions' => $validatedSubdivisions,
        ];
    }

    private function requiredText(mixed $value, string $message, int $maxLength): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException($message);
        }

        $value = trim($value);
        if (
            $value === ''
            || $this->textLength($value) > $maxLength
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1
        ) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    private function optionalText(mixed $value, string $label, int $maxLength): string
    {
        if (!is_string($value)) {
            if ($value === null) {
                return '';
            }
            throw new InvalidArgumentException($label . ' is invalid.');
        }

        $value = trim($value);
        if (
            $this->textLength($value) > $maxLength
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1
        ) {
            throw new InvalidArgumentException($label . ' is invalid.');
        }

        return $value;
    }

    private function textLength(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $count = preg_match_all('/./us', $value);
        if ($count === false) {
            throw new InvalidArgumentException('Text must use valid UTF-8 characters.');
        }

        return $count;
    }

    private function locationCode(mixed $value, string $message): string
    {
        if (!is_string($value) || preg_match('/\A\d{9}\z/', $value) !== 1) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    private function optionalLocationCode(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->locationCode($value, 'Choose a valid province.');
    }

    private function optionalPostalCode(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/\A\d{4}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Enter a four-digit postal code or leave it blank.');
        }

        return $value;
    }

    private function resolveSubdivisionLocations(array $subdivisions): array
    {
        $statement = $this->pdo->prepare(
            "SELECT r.name AS region_name, p.name AS province_name,
                    c.name AS city_name, b.name AS barangay_name,
                    c.province_code
             FROM ph_regions r
             JOIN ph_cities c ON c.region_code = r.code
             JOIN ph_barangays b ON b.city_code = c.code
             LEFT JOIN ph_provinces p ON p.code = c.province_code
             WHERE r.code = :region_code
               AND c.code = :city_code
               AND b.code = :barangay_code"
        );

        foreach ($subdivisions as &$subdivision) {
            $statement->execute([
                'region_code' => $subdivision['region_code'],
                'city_code' => $subdivision['city_code'],
                'barangay_code' => $subdivision['barangay_code'],
            ]);
            $location = $statement->fetch();
            if (
                !is_array($location)
                || ($location['province_code'] === null && $subdivision['province_code'] !== null)
                || (
                    $location['province_code'] !== null
                    && $location['province_code'] !== $subdivision['province_code']
                )
            ) {
                throw new InvalidArgumentException(
                    'Choose a valid region, province, city, and barangay combination.'
                );
            }

            $subdivision['region_name'] = $location['region_name'];
            $subdivision['province_name'] = $location['province_name'];
            $subdivision['city_name'] = $location['city_name'];
            $subdivision['barangay_name'] = $location['barangay_name'];
            $subdivision['city_province'] = $location['city_name'] . ', '
                . ($location['province_name'] ?? $location['region_name']);
            $subdivision['address'] = implode(', ', array_filter([
                $subdivision['street_address'],
                $location['barangay_name'],
                $location['city_name'],
                $location['province_name'],
                $location['region_name'],
                $subdivision['postal_code'],
            ], static fn (?string $value): bool => $value !== null && $value !== ''));
        }
        unset($subdivision);

        return $subdivisions;
    }

    private function validateUploads(array $uploads, array $registration): array
    {
        $requirements = [
            'dhsud_certificate' => $registration['hoa_registration_status'] === 'dhsud_registered',
            'latest_gis' => $registration['hoa_registration_status'] === 'dhsud_registered',
            'board_resolution' => in_array(
                $registration['applicant_position'],
                ['authorized_representative', 'other_officer'],
                true
            ),
            'other_document' => false,
        ];
        $labels = [
            'dhsud_certificate' => 'DHSUD certificate',
            'latest_gis' => 'Latest GIS',
            'board_resolution' => 'Board resolution or authorization letter',
            'other_document' => 'Other supporting document',
        ];
        $validated = [];
        $totalBytes = 0;
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        foreach ($requirements as $field => $required) {
            $upload = $uploads[$field] ?? null;
            if (!is_array($upload)) {
                if ($required) {
                    throw new InvalidArgumentException('Upload the required ' . $labels[$field] . '.');
                }
                continue;
            }

            $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($error === UPLOAD_ERR_NO_FILE) {
                if ($required) {
                    throw new InvalidArgumentException('Upload the required ' . $labels[$field] . '.');
                }
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException(
                    $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                        ? 'Each document must be no larger than 5 MB.'
                        : 'A supporting document could not be uploaded. Please try again.'
                );
            }

            $tmpName = $upload['tmp_name'] ?? null;
            $name = $upload['name'] ?? null;
            $size = isset($upload['size']) ? (int) $upload['size'] : 0;
            if (
                !is_string($tmpName)
                || !is_uploaded_file($tmpName)
                || !is_string($name)
                || $name === ''
                || $size < 1
                || $size > self::MAX_FILE_BYTES
            ) {
                throw new InvalidArgumentException('Each document must be a valid file no larger than 5 MB.');
            }

            $actualSize = filesize($tmpName);
            $mimeType = $finfo->file($tmpName);
            $extension = strtolower(pathinfo(str_replace('\\', '/', $name), PATHINFO_EXTENSION));
            $allowed = [
                'application/pdf' => ['pdf'],
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/png' => ['png'],
            ];
            if (
                !is_int($actualSize)
                || $actualSize !== $size
                || !is_string($mimeType)
                || !isset($allowed[$mimeType])
                || !in_array($extension, $allowed[$mimeType], true)
            ) {
                throw new InvalidArgumentException('Upload a valid PDF, JPG, or PNG document.');
            }

            $totalBytes += $actualSize;
            if ($totalBytes > self::MAX_TOTAL_FILE_BYTES) {
                throw new InvalidArgumentException('Supporting documents must total no more than 20 MB.');
            }

            $normalizedName = basename(str_replace('\\', '/', $name));
            $normalizedName = preg_replace('/[\x00-\x1F\x7F]/', '', $normalizedName) ?? '';
            $normalizedName = trim($normalizedName);
            if ($normalizedName === '') {
                throw new InvalidArgumentException('A supporting document must have a valid filename.');
            }

            $validated[$field] = [
                'type' => $field === 'other_document' ? 'other' : $field,
                'tmp_name' => $tmpName,
                'original_filename' => $this->truncateText($normalizedName, 255),
                'content_type' => $mimeType,
                'file_size' => $actualSize,
                'sha256' => hash_file('sha256', $tmpName),
                'extension' => $mimeType === 'application/pdf'
                    ? 'pdf'
                    : ($mimeType === 'image/png' ? 'png' : 'jpg'),
            ];
        }

        return $validated;
    }

    private function truncateText(string $value, int $maxLength): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $maxLength, 'UTF-8');
        }

        return substr($value, 0, $maxLength);
    }

    private function createRegistrationRequest(array $registration, ?string $actorIp): int
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO account_registration_requests (
                name, email, phone, password_hash, requested_role, requested_community,
                status, draft_expires_at, consent_accuracy_at,
                consent_privacy_at, consent_ip, created_at, updated_at
             ) VALUES (
                :name, :email, :phone, NULL, 'hoa_admin', :community,
                'email_pending',
                CURRENT_TIMESTAMP + INTERVAL '24 hours',
                CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CAST(:consent_ip AS inet),
                CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
             )
             RETURNING id"
        );
        $statement->execute([
            'name' => $registration['name'],
            'email' => $registration['email'],
            'phone' => $registration['phone'],
            'community' => $registration['hoa_name'],
            'consent_ip' => $actorIp,
        ]);

        return (int) $statement->fetchColumn();
    }

    private function createRegistrationBatch(int $requestId, array $registration): int
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO owner_registration_batches (
                reference_code, owner_user_id, status, submitted_at, created_at,
                updated_at, applicant_position, hoa_name, hoa_registration_status,
                hoa_established_date, registration_request_id
             ) VALUES (
                :reference_code, NULL, 'email_unverified', CURRENT_TIMESTAMP,
                CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :position, :hoa_name,
                :hoa_status, :established_date, :request_id
             )
             RETURNING id"
        );
        $statement->execute([
            'reference_code' => $this->newReferenceCode(
                'owner_registration_batches',
                'KKO'
            ),
            'position' => $registration['applicant_position'],
            'hoa_name' => $registration['hoa_name'],
            'hoa_status' => $registration['hoa_registration_status'],
            'established_date' => $registration['hoa_established_date'],
            'request_id' => $requestId,
        ]);

        return (int) $statement->fetchColumn();
    }

    private function createSubdivisionApplications(
        int $batchId,
        array $registration,
        ?string $actorIp,
        string $userAgent
    ): array {
        $applicationStatement = $this->pdo->prepare(
            "INSERT INTO subdivision_applications (
                reference_code, subdivision_name, address, city_province,
                public_description, applicant_name, applicant_email, applicant_phone,
                applicant_role, request_type, evidence_notes, status,
                registration_batch_id, duplicate_conflict, submitted_at,
                created_at, updated_at
             ) VALUES (
                :reference_code, :name, :address, :city_province,
                NULL, :applicant_name, :applicant_email, :applicant_phone,
                :applicant_role, 'hoa_management', NULL, 'pending',
                :batch_id, :duplicate_conflict, CURRENT_TIMESTAMP,
                CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
             )
             RETURNING id"
        );
        $detailsStatement = $this->pdo->prepare(
            "INSERT INTO subdivision_application_details (
                application_id, region_code, region_name, province_code,
                province_name, city_code, city_name, barangay_code, barangay_name,
                street_address, postal_code, applicant_relationship, hoa_name,
                dhsud_registration_status, dhsud_registration_number,
                established_date, approximate_households, created_at, updated_at
             ) VALUES (
                :application_id, :region_code, :region_name, :province_code,
                :province_name, :city_code, :city_name, :barangay_code, :barangay_name,
                :street_address, :postal_code, 'authorized_representative', :hoa_name,
                :dhsud_status, :dhsud_number, :established_date, NULL,
                CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
             )"
        );
        $eventStatement = $this->pdo->prepare(
            "INSERT INTO subdivision_application_events (
                application_id, actor_user_id, actor_type, actor_email, actor_ip,
                user_agent, event_type, previous_status, new_status, notes,
                reason, created_at
             ) VALUES (
                :application_id, NULL, 'applicant', :actor_email,
                CAST(:actor_ip AS inet), :user_agent, 'created', NULL, 'pending',
                NULL, NULL, CURRENT_TIMESTAMP
             )"
        );

        $applicationIds = [];
        $seenSubdivisions = [];
        foreach ($registration['subdivisions'] as $subdivision) {
            $key = strtolower($subdivision['subdivision_name']) . ':' . $subdivision['city_code'];
            $duplicateConflict = isset($seenSubdivisions[$key])
                || $this->hasExistingSubdivision(
                    $subdivision['subdivision_name'],
                    $subdivision['city_code']
                );
            $seenSubdivisions[$key] = true;
            $referenceCode = $this->newReferenceCode('subdivision_applications', 'SUB');
            $applicationStatement->execute([
                'reference_code' => $referenceCode,
                'name' => $subdivision['subdivision_name'],
                'address' => $subdivision['address'],
                'city_province' => $this->truncateText($subdivision['city_province'], 255),
                'applicant_name' => $registration['name'],
                'applicant_email' => $registration['email'],
                'applicant_phone' => $registration['phone'],
                'applicant_role' => $registration['applicant_position'] === 'authorized_representative'
                    ? 'authorized_representative'
                    : 'hoa_officer',
                'batch_id' => $batchId,
                'duplicate_conflict' => $duplicateConflict ? 'true' : 'false',
            ]);
            $applicationId = (int) $applicationStatement->fetchColumn();
            $applicationIds[] = $applicationId;

            $detailsStatement->execute([
                'application_id' => $applicationId,
                'region_code' => $subdivision['region_code'],
                'region_name' => $subdivision['region_name'],
                'province_code' => $subdivision['province_code'],
                'province_name' => $subdivision['province_name'],
                'city_code' => $subdivision['city_code'],
                'city_name' => $subdivision['city_name'],
                'barangay_code' => $subdivision['barangay_code'],
                'barangay_name' => $subdivision['barangay_name'],
                'street_address' => $subdivision['street_address'],
                'postal_code' => $subdivision['postal_code'],
                'hoa_name' => $registration['hoa_name'],
                'dhsud_status' => $registration['hoa_registration_status'] === 'not_yet_registered'
                    ? 'not_registered'
                    : $registration['hoa_registration_status'],
                'dhsud_number' => $registration['hoa_registration_number'],
                'established_date' => $registration['hoa_established_date'],
            ]);
            $eventStatement->execute([
                'application_id' => $applicationId,
                'actor_email' => $registration['email'],
                'actor_ip' => $actorIp,
                'user_agent' => $this->truncateText($userAgent, 1000),
            ]);
        }

        return $applicationIds;
    }

    private function hasExistingSubdivision(string $name, string $cityCode): bool
    {
        $statement = $this->pdo->prepare(
            "SELECT EXISTS (
                SELECT 1
                FROM subdivision_applications a
                JOIN subdivision_application_details d ON d.application_id = a.id
                WHERE LOWER(BTRIM(a.subdivision_name)) = LOWER(BTRIM(:name))
                  AND d.city_code = :city_code
                  AND a.status IN ('pending', 'under_review', 'needs_info', 'approved')
             )"
        );
        $statement->execute(['name' => $name, 'city_code' => $cityCode]);

        return filter_var($statement->fetchColumn(), FILTER_VALIDATE_BOOL);
    }

    private function storeUploads(array $documents): array
    {
        if ($documents === []) {
            return [];
        }

        $storage = PrivateDocumentStorage::fromEnvironment();
        $root = $this->privateStorageRoot();
        $yearMonth = date('Y') . DIRECTORY_SEPARATOR . date('m');
        $directory = $root . DIRECTORY_SEPARATOR . 'owner-registration'
            . DIRECTORY_SEPARATOR . $yearMonth;
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Private document storage could not be created.');
        }

        $realDirectory = realpath($directory);
        $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (
            $realDirectory === false
            || !str_starts_with(strtolower($realDirectory . DIRECTORY_SEPARATOR), strtolower($rootPrefix))
        ) {
            throw new RuntimeException('Private document storage is outside the configured directory.');
        }

        $stored = [];
        try {
            foreach ($documents as $document) {
                $filename = bin2hex(random_bytes(16)) . '.' . $document['extension'];
                $target = $realDirectory . DIRECTORY_SEPARATOR . $filename;
                $storage->encryptFileToPath($document['tmp_name'], $target);

                $stored[] = $document + [
                    'storage_key' => 'owner-registration/' . str_replace(
                        DIRECTORY_SEPARATOR,
                        '/',
                        $yearMonth
                    ) . '/' . $filename,
                    'path' => $target,
                ];
            }
        } catch (Throwable $exception) {
            $this->removeStoredFiles($stored);
            throw $exception;
        }

        return $stored;
    }

    private function privateStorageRoot(): string
    {
        $projectRoot = dirname(__DIR__, 2);
        return PrivateDocumentStorage::rootPath($projectRoot, true);
    }

    private function createDocumentRecords(int $batchId, array $documents): void
    {
        $ocr = new TesseractOcr();
        $statement = $this->pdo->prepare(
            "INSERT INTO subdivision_application_documents (
                registration_batch_id, application_id, document_type,
                original_filename, storage_key, content_type, file_size,
                sha256, ocr_status, ocr_confidence, ocr_flags, created_at
             ) VALUES (
                :batch_id, NULL, :document_type, :filename, :storage_key,
                :content_type, :file_size, :sha256, :ocr_status,
                :ocr_confidence, CAST(:ocr_flags AS jsonb), CURRENT_TIMESTAMP
             )"
        );
        foreach ($documents as $document) {
            $scan = $ocr->scan($document['tmp_name'], $document['content_type']);
            $statement->execute([
                'batch_id' => $batchId,
                'document_type' => $document['type'],
                'filename' => $document['original_filename'],
                'storage_key' => $document['storage_key'],
                'content_type' => $document['content_type'],
                'file_size' => $document['file_size'],
                'sha256' => $document['sha256'],
                'ocr_status' => $scan['status'],
                'ocr_confidence' => $scan['confidence'],
                'ocr_flags' => json_encode($scan['flags'], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    private function createOtp(int $requestId, string $email, string $sessionHash): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $statement = $this->pdo->prepare(
            "INSERT INTO auth_email_otps (
                purpose, email, user_id, request_id, otp_code_hash, session_hash,
                expires_at, attempts, created_at, updated_at
             ) VALUES (
                'account_registration', :email, NULL, :request_id, :otp_code_hash,
                :session_hash, CURRENT_TIMESTAMP + INTERVAL '5 minutes', 0,
                CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
             )
             ON CONFLICT (request_id)
             WHERE purpose = 'account_registration'
             DO UPDATE SET
                email = EXCLUDED.email,
                otp_code_hash = EXCLUDED.otp_code_hash,
                session_hash = EXCLUDED.session_hash,
                expires_at = EXCLUDED.expires_at,
                attempts = 0,
                created_at = CURRENT_TIMESTAMP,
                updated_at = CURRENT_TIMESTAMP"
        );
        $statement->execute([
            'email' => $email,
            'request_id' => $requestId,
            'otp_code_hash' => password_hash($code, PASSWORD_DEFAULT),
            'session_hash' => $sessionHash,
        ]);

        return $code;
    }

    private function recordEmailVerifiedEvents(int $batchId): void
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO subdivision_application_events (
                application_id, actor_user_id, actor_type, actor_email, actor_ip,
                user_agent, event_type, previous_status, new_status, notes,
                reason, created_at
             )
             SELECT id, NULL, 'applicant', applicant_email, NULL, NULL,
                    'email_verified', 'pending', 'pending', NULL, NULL,
                    CURRENT_TIMESTAMP
             FROM subdivision_applications
             WHERE registration_batch_id = :batch_id"
        );
        $statement->execute(['batch_id' => $batchId]);
    }

    private function findActiveRequest(string $email): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT id, status
             FROM account_registration_requests
             WHERE LOWER(email) = LOWER(:email)
               AND status IN ('draft', 'email_pending', 'pending_review')
             FOR UPDATE"
        );
        $statement->execute(['email' => $email]);
        $request = $statement->fetch();

        return is_array($request) ? $request : null;
    }

    private function expireOldPendingRequest(string $email): void
    {
        $statement = $this->pdo->prepare(
            "SELECT r.id, b.id AS batch_id
             FROM account_registration_requests r
             JOIN owner_registration_batches b ON b.registration_request_id = r.id
             WHERE LOWER(r.email) = LOWER(:email)
               AND r.status = 'email_pending'
               AND r.draft_expires_at <= CURRENT_TIMESTAMP
             FOR UPDATE OF r, b"
        );
        $statement->execute(['email' => $email]);
        foreach ($statement->fetchAll() as $request) {
            $this->expireRequest((int) $request['id'], (int) $request['batch_id']);
        }
    }

    private function expireRequestIfNeeded(int $requestId, int $batchId): bool
    {
        $statement = $this->pdo->prepare(
            "SELECT draft_expires_at <= CURRENT_TIMESTAMP
             FROM account_registration_requests
             WHERE id = :id AND draft_expires_at IS NOT NULL"
        );
        $statement->execute(['id' => $requestId]);
        if (filter_var($statement->fetchColumn(), FILTER_VALIDATE_BOOL)) {
            $this->expireRequest($requestId, $batchId);
            return true;
        }

        return false;
    }

    private function expireRequest(int $requestId, int $batchId): void
    {
        $this->pdo->prepare(
            "UPDATE account_registration_requests
             SET status = 'expired', updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = 'email_pending'"
        )->execute(['id' => $requestId]);
        $this->pdo->prepare(
            "UPDATE owner_registration_batches
             SET status = 'expired', updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = 'email_unverified'"
        )->execute(['id' => $batchId]);
        $this->pdo->prepare(
            "DELETE FROM auth_email_otps
             WHERE purpose = 'account_registration' AND request_id = :request_id"
        )->execute(['request_id' => $requestId]);
    }

    private function otpBelongsToSession(int $requestId, string $sessionHash): bool
    {
        $statement = $this->pdo->prepare(
            "SELECT 1 FROM auth_email_otps
             WHERE purpose = 'account_registration'
               AND request_id = :request_id
               AND session_hash = :session_hash"
        );
        $statement->execute([
            'request_id' => $requestId,
            'session_hash' => $sessionHash,
        ]);

        return $statement->fetchColumn() !== false;
    }

    private function resendWaitSeconds(int $requestId): int
    {
        $statement = $this->pdo->prepare(
            "SELECT GREATEST(
                0,
                CEIL(EXTRACT(EPOCH FROM (created_at + INTERVAL '60 seconds' - CURRENT_TIMESTAMP)))::integer
             )
             FROM auth_email_otps
             WHERE purpose = 'account_registration' AND request_id = :request_id"
        );
        $statement->execute(['request_id' => $requestId]);
        $wait = $statement->fetchColumn();

        return $wait === false ? 0 : max(0, (int) $wait);
    }

    private function registrationReference(int $requestId): string
    {
        $statement = $this->pdo->prepare(
            'SELECT reference_code FROM owner_registration_batches WHERE registration_request_id = :id'
        );
        $statement->execute(['id' => $requestId]);
        $reference = $statement->fetchColumn();
        if (!is_string($reference)) {
            throw new RuntimeException('The saved registration could not be found.');
        }

        return $reference;
    }

    private function batchReference(int $batchId): string
    {
        $statement = $this->pdo->prepare(
            'SELECT reference_code FROM owner_registration_batches WHERE id = :id'
        );
        $statement->execute(['id' => $batchId]);
        $reference = $statement->fetchColumn();
        if (!is_string($reference)) {
            throw new RuntimeException('The saved registration could not be found.');
        }

        return $reference;
    }

    private function newReferenceCode(string $table, string $prefix): string
    {
        if (!in_array($table, ['owner_registration_batches', 'subdivision_applications'], true)) {
            throw new RuntimeException('The registration reference table is invalid.');
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $reference = $prefix . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $statement = $this->pdo->prepare(
                "SELECT 1 FROM {$table} WHERE reference_code = :reference LIMIT 1"
            );
            $statement->execute(['reference' => $reference]);
            if ($statement->fetchColumn() === false) {
                return $reference;
            }
        }

        throw new RuntimeException('A unique registration reference could not be created.');
    }

    private function removeStoredFiles(array $files): void
    {
        foreach ($files as $file) {
            if (isset($file['path']) && is_file($file['path']) && !unlink($file['path'])) {
                error_log('KomunidadKo failed to remove an uncommitted registration document.');
            }
        }
    }

    private function validateSessionHash(string $sessionHash): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $sessionHash) !== 1) {
            throw new InvalidArgumentException('The registration session is invalid. Refresh the page and try again.');
        }
    }
}
