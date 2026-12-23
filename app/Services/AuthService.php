<?php
declare(strict_types=1);

namespace App\Services;

use App\Security\PasswordHasher;
use App\Support\ApiException;
use PDO;
use Throwable;

final class AuthService
{
    public function __construct(
        private PDO $pdo,
        private OtpService $otpService,
        private PasswordHasher $passwordHasher,
        private string $appKey,
        private array $authConfig
    ) {
    }

    public static function normalizeIranianPhone(string $input): string
    {
        $digitsMap = [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
        ];
        $value = strtr(trim($input), $digitsMap);
        $value = preg_replace('/[\s\-().]/u', '', $value) ?? '';

        if (strpos($value, '0098') === 0) {
    $value = '+98' . substr($value, 4);
} elseif (strpos($value, '98') === 0) {
    $value = '+' . $value;
} elseif (preg_match('/^09\d{9}$/', $value)) {
            $value = '+98' . substr($value, 1);
        } elseif (preg_match('/^9\d{9}$/', $value)) {
            $value = '+98' . $value;
        }

        if (!preg_match('/^\+989\d{9}$/', $value)) {
            throw new ApiException(422, 'invalid_phone', 'Enter a valid Iranian mobile number.');
        }
        return $value;
    }

    public function phoneExists(string $phone): bool
    {
        $statement = $this->pdo->prepare('SELECT id FROM users WHERE phone = ? LIMIT 1');
        $statement->execute([$phone]);
        return (bool)$statement->fetchColumn();
    }

    public function requestRegistrationCode(string $phone, string $ip): void
    {
        $this->otpService->request($phone, 'register', $ip, !$this->phoneExists($phone));
    }

    public function completeRegistration(
        string $phone,
        string $code,
        string $password,
        ?string $deviceId,
        ?string $deviceName
    ): array {
        $this->passwordHasher->validate($password);
        $this->validateOtpCode($code);
        [$deviceId, $deviceName] = $this->normalizeDevice($deviceId, $deviceName);

        $this->pdo->beginTransaction();
        try {
            $challenge = $this->otpService->latestChallengeForUpdate($phone, 'register');
            if (!$challenge || !$this->otpService->verifyLockedChallenge($challenge, $phone, 'register', $code)) {
                if ($challenge) {
                    $this->otpService->markFailedAttempt($challenge);
                }
                $this->pdo->commit();
                throw new ApiException(422, 'invalid_or_expired_code', 'The verification code is invalid or expired.');
            }

            if ($this->phoneExists($phone)) {
                $this->otpService->consumeChallenge((int)$challenge['id']);
                $this->pdo->commit();
                throw new ApiException(409, 'account_already_exists', 'An account already exists for this phone number. Please sign in.');
            }

            $passwordHash = $this->passwordHasher->hash($password);
            $insertUser = $this->pdo->prepare(
                'INSERT INTO users (phone, password_hash, phone_verified_at, status, created_at, updated_at) VALUES (?, ?, UTC_TIMESTAMP(), 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $insertUser->execute([$phone, $passwordHash]);
            $userId = (int)$this->pdo->lastInsertId();
            $this->otpService->consumeChallenge((int)$challenge['id']);

            $tokens = $this->createSession($userId, $phone, $deviceId, $deviceName);
            $this->pdo->commit();
            return $tokens;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception instanceof ApiException) {
                throw $exception;
            }
            if ((string)$exception->getCode() === '23000') {
                throw new ApiException(409, 'account_already_exists', 'An account already exists for this phone number.');
            }
            throw $exception;
        }
    }

    public function login(string $phone, string $password, ?string $deviceId, ?string $deviceName, string $ip): array
    {
        $ipKey = hash_hmac('sha256', $ip, $this->appKey);
        $phoneIpBucket = 'login:phone-ip:' . $phone . ':' . $ipKey;
        $ipBucket = 'login:ip:' . $ipKey;
        $phoneBucket = 'login:phone:' . $phone;

        // The rate-limit buckets are atomic in the database.
        $rateLimiter = new \App\Security\RateLimiter($this->pdo, $this->appKey);
        if (!$rateLimiter->consume($phoneIpBucket, (int)$this->authConfig['login_phone_ip_limit'], (int)$this->authConfig['login_window_seconds'])
            || !$rateLimiter->consume($ipBucket, (int)$this->authConfig['login_ip_limit'], (int)$this->authConfig['login_window_seconds'])
            || !$rateLimiter->consume($phoneBucket, 15, 3600)) {
            throw new ApiException(429, 'login_rate_limited', 'Too many sign-in attempts. Try again later.');
        }

        $statement = $this->pdo->prepare('SELECT id, phone, password_hash, status FROM users WHERE phone = ? LIMIT 1');
        $statement->execute([$phone]);
        $user = $statement->fetch();

        if (!$user || (int)$user['status'] !== 1 || !$this->passwordHasher->verify($password, (string)$user['password_hash'])) {
            throw new ApiException(401, 'invalid_credentials', 'Phone number or password is incorrect.');
        }

        if ($this->passwordHasher->needsRehash((string)$user['password_hash'])) {
            $newHash = $this->passwordHasher->hash($password);
            $update = $this->pdo->prepare('UPDATE users SET password_hash = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
            $update->execute([$newHash, $user['id']]);
        }

        [$deviceId, $deviceName] = $this->normalizeDevice($deviceId, $deviceName);
        $this->pdo->beginTransaction();
        try {
            $tokens = $this->createSession((int)$user['id'], (string)$user['phone'], $deviceId, $deviceName);
            $this->pdo->commit();
            return $tokens;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function authenticateAccessToken(string $token): array
    {
        $tokenHash = hash('sha256', $token, true);
        $statement = $this->pdo->prepare(
            'SELECT s.id AS session_id, s.user_id, s.absolute_expires_at, u.phone '
            . 'FROM auth_sessions s INNER JOIN users u ON u.id = s.user_id '
            . 'WHERE s.access_token_hash = ? AND s.revoked_at IS NULL '
            . 'AND s.access_expires_at > UTC_TIMESTAMP() AND s.absolute_expires_at > UTC_TIMESTAMP() AND u.status = 1 LIMIT 1'
        );
        $statement->execute([$tokenHash]);
        $session = $statement->fetch();
        if (!$session) {
            throw new ApiException(401, 'unauthorized', 'Access token is invalid or expired.');
        }

        $touch = $this->pdo->prepare('UPDATE auth_sessions SET last_used_at = UTC_TIMESTAMP() WHERE id = ?');
        $touch->execute([$session['session_id']]);
        return $session;
    }

    public function refresh(string $refreshToken): array
    {
        if (strlen($refreshToken) < 40 || strlen($refreshToken) > 100) {
            throw new ApiException(401, 'invalid_refresh_token', 'Refresh token is invalid or expired.');
        }

        $tokenHash = hash('sha256', $refreshToken, true);
        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'SELECT rt.id AS refresh_id, rt.session_id, rt.expires_at AS refresh_expires_at, rt.used_at, rt.revoked_at AS refresh_revoked_at, '
                . 's.user_id, s.revoked_at AS session_revoked_at, s.absolute_expires_at, u.phone '
                . 'FROM auth_refresh_tokens rt '
                . 'INNER JOIN auth_sessions s ON s.id = rt.session_id '
                . 'INNER JOIN users u ON u.id = s.user_id '
                . 'WHERE rt.token_hash = ? LIMIT 1 FOR UPDATE'
            );
            $statement->execute([$tokenHash]);
            $row = $statement->fetch();

            if (!$row) {
                $this->pdo->commit();
                throw new ApiException(401, 'invalid_refresh_token', 'Refresh token is invalid or expired.');
            }

            if ($row['used_at'] !== null) {
                $this->revokeSessionInsideTransaction((int)$row['session_id']);
                $this->pdo->commit();
                throw new ApiException(401, 'refresh_reuse_detected', 'Refresh token reuse detected. Please sign in again.');
            }

            $expired = strtotime($row['refresh_expires_at'] . ' UTC') <= time()
                || strtotime($row['absolute_expires_at'] . ' UTC') <= time();
            if ($row['refresh_revoked_at'] !== null || $row['session_revoked_at'] !== null || $expired) {
                $this->pdo->commit();
                throw new ApiException(401, 'invalid_refresh_token', 'Refresh token is invalid or expired.');
            }

            $newAccess = $this->newToken(32);
            $newRefresh = $this->newToken(48);
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $accessExpiry = $now->modify('+' . (int)$this->authConfig['access_ttl_seconds'] . ' seconds');
            $absoluteExpiry = new \DateTimeImmutable($row['absolute_expires_at'], new \DateTimeZone('UTC'));
            $refreshExpiry = $now->modify('+' . (int)$this->authConfig['refresh_ttl_seconds'] . ' seconds');
            if ($refreshExpiry > $absoluteExpiry) {
                $refreshExpiry = $absoluteExpiry;
            }

            $markOld = $this->pdo->prepare('UPDATE auth_refresh_tokens SET used_at = UTC_TIMESTAMP() WHERE id = ?');
            $markOld->execute([$row['refresh_id']]);

            $updateSession = $this->pdo->prepare(
                'UPDATE auth_sessions SET access_token_hash = ?, access_expires_at = ?, last_used_at = UTC_TIMESTAMP() WHERE id = ?'
            );
            $updateSession->execute([
                hash('sha256', $newAccess, true),
                $accessExpiry->format('Y-m-d H:i:s'),
                $row['session_id'],
            ]);

            $insertRefresh = $this->pdo->prepare(
                'INSERT INTO auth_refresh_tokens (session_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())'
            );
            $insertRefresh->execute([
                $row['session_id'],
                hash('sha256', $newRefresh, true),
                $refreshExpiry->format('Y-m-d H:i:s'),
            ]);
            $newRefreshId = (int)$this->pdo->lastInsertId();

            $link = $this->pdo->prepare('UPDATE auth_refresh_tokens SET replaced_by_id = ? WHERE id = ?');
            $link->execute([$newRefreshId, $row['refresh_id']]);

            $this->pdo->commit();
            return $this->tokenResponse(
                $newAccess,
                $newRefresh,
                (int)$this->authConfig['access_ttl_seconds'],
                (int)$row['user_id'],
                (string)$row['phone'],
                (int)$row['session_id'],
                $refreshExpiry->getTimestamp() - time()
            );
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception instanceof ApiException) {
                throw $exception;
            }
            throw $exception;
        }
    }

    public function logout(int $sessionId): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->revokeSessionInsideTransaction($sessionId);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function requestPasswordResetCode(string $phone, string $ip): void
    {
        $statement = $this->pdo->prepare('SELECT id FROM users WHERE phone = ? AND status = 1 LIMIT 1');
        $statement->execute([$phone]);
        $eligible = (bool)$statement->fetchColumn();
        $this->otpService->request($phone, 'password_reset', $ip, $eligible);
    }

       public function completePasswordReset(string $phone, string $code, string $newPassword): void
    {
        $this->passwordHasher->validate($newPassword);
        $this->validateOtpCode($code);

        // 🔥 ۱. لاگ کردن ورودی‌ها 🔥
        error_log("=== DEBUG START ===");
        error_log("INPUT PHONE: " . var_export($phone, true));
        error_log("INPUT CODE: " . var_export($code, true));

        $this->pdo->beginTransaction();
        try {
            // 🔥 ۲. بیرون کشیدن همه رکوردهای این شماره از دیتابیس 🔥
            $stmt = $this->pdo->prepare('SELECT id, phone, purpose, consumed_at, attempts FROM otp_challenges WHERE phone = ? ORDER BY id DESC LIMIT 3');
            $stmt->execute([$phone]);
            $records = $stmt->fetchAll();
            error_log("DB RECORDS FOUND: " . var_export($records, true));

            $challenge = $this->otpService->latestChallengeForUpdate($phone, 'password_reset');
            
            if (!$challenge) {
                error_log("RESULT: Challenge is NULL. Throwing exception.");
                $this->pdo->commit(); // جلوگیری از قفل ماندن ترنزکشن
                throw new ApiException(422, 'invalid_or_expired_code', 'The verification code is invalid or expired.');
            }

            error_log("RESULT: Challenge found. ID: " . $challenge['id']);

            if (!$this->otpService->verifyLockedChallenge($challenge, $phone, 'password_reset', $code)) {
                $this->otpService->markFailedAttempt($challenge);
                $this->pdo->commit();
                throw new ApiException(422, 'invalid_or_expired_code', 'The verification code is invalid or expired.');
            }

            $passwordHash = $this->passwordHasher->hash($newPassword);
            $update = $this->pdo->prepare('UPDATE users SET password_hash = ?, updated_at = UTC_TIMESTAMP() WHERE phone = ? AND status = 1');
            $update->execute([$passwordHash, $phone]);
            
            if ($update->rowCount() !== 1) {
                $this->otpService->consumeChallenge((int)$challenge['id']);
                $this->pdo->commit();
                throw new ApiException(400, 'reset_not_available', 'Password reset is not available for this account.');
            }

            $this->otpService->consumeChallenge((int)$challenge['id']);
            $findUser = $this->pdo->prepare('SELECT id FROM users WHERE phone = ? LIMIT 1');
            $findUser->execute([$phone]);
            $userId = (int)$findUser->fetchColumn();
            $this->revokeAllUserSessionsInsideTransaction($userId);
            $this->pdo->commit();
            
            error_log("=== DEBUG SUCCESS ===");
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception instanceof ApiException) {
                throw $exception;
            }
            throw $exception;
        }
    }
    
    

    private function createSession(int $userId, string $phone, ?string $deviceId, ?string $deviceName): array
    {
        $accessToken = $this->newToken(32);
        $refreshToken = $this->newToken(48);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $accessExpiry = $now->modify('+' . (int)$this->authConfig['access_ttl_seconds'] . ' seconds');
        $absoluteExpiry = $now->modify('+' . (int)$this->authConfig['session_absolute_ttl_seconds'] . ' seconds');
        $refreshExpiry = $now->modify('+' . (int)$this->authConfig['refresh_ttl_seconds'] . ' seconds');
        if ($refreshExpiry > $absoluteExpiry) {
            $refreshExpiry = $absoluteExpiry;
        }

        $insertSession = $this->pdo->prepare(
            'INSERT INTO auth_sessions (user_id, device_id, device_name, access_token_hash, access_expires_at, absolute_expires_at, created_at, last_used_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        );
        $insertSession->execute([
            $userId,
            $deviceId,
            $deviceName,
            hash('sha256', $accessToken, true),
            $accessExpiry->format('Y-m-d H:i:s'),
            $absoluteExpiry->format('Y-m-d H:i:s'),
        ]);
        $sessionId = (int)$this->pdo->lastInsertId();

        $insertRefresh = $this->pdo->prepare(
            'INSERT INTO auth_refresh_tokens (session_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())'
        );
        $insertRefresh->execute([$sessionId, hash('sha256', $refreshToken, true), $refreshExpiry->format('Y-m-d H:i:s')]);

        return $this->tokenResponse(
            $accessToken,
            $refreshToken,
            (int)$this->authConfig['access_ttl_seconds'],
            $userId,
            $phone,
            $sessionId,
            $refreshExpiry->getTimestamp() - time()
        );
    }

    private function tokenResponse(
        string $accessToken,
        string $refreshToken,
        int $accessExpiresIn,
        int $userId,
        string $phone,
        int $sessionId,
        int $refreshExpiresIn
    ): array {
        return [
            'token_type' => 'Bearer',
            'access_token' => $accessToken,
            'expires_in' => max(0, $accessExpiresIn),
            'refresh_token' => $refreshToken,
            'refresh_expires_in' => max(0, $refreshExpiresIn),
            'user' => [
                'id' => $userId,
                'phone' => $phone,
            ],
            'session' => [
                'id' => $sessionId,
            ],
        ];
    }

    private function newToken(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private function revokeSessionInsideTransaction(int $sessionId): void
    {
        $session = $this->pdo->prepare('UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP() WHERE id = ? AND revoked_at IS NULL');
        $session->execute([$sessionId]);
        $tokens = $this->pdo->prepare('UPDATE auth_refresh_tokens SET revoked_at = UTC_TIMESTAMP() WHERE session_id = ? AND revoked_at IS NULL');
        $tokens->execute([$sessionId]);
    }

    private function revokeAllUserSessionsInsideTransaction(int $userId): void
    {
        $sessions = $this->pdo->prepare('UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL');
        $sessions->execute([$userId]);
        $tokens = $this->pdo->prepare(
            'UPDATE auth_refresh_tokens rt INNER JOIN auth_sessions s ON s.id = rt.session_id '
            . 'SET rt.revoked_at = UTC_TIMESTAMP() WHERE s.user_id = ? AND rt.revoked_at IS NULL'
        );
        $tokens->execute([$userId]);
    }

    private function validateOtpCode(string $code): void
    {
        $length = (int)($this->authConfig['otp_length'] ?? 6);
        if (!preg_match('/^\d{' . $length . '}$/', $code)) {
            throw new ApiException(422, 'invalid_code_format', 'Verification code format is invalid.');
        }
    }

    private function normalizeDevice(?string $deviceId, ?string $deviceName): array
    {
        $deviceId = $deviceId !== null ? trim($deviceId) : null;
        $deviceName = $deviceName !== null ? trim(strip_tags($deviceName)) : null;

        if ($deviceId !== null && ($deviceId === '' || strlen($deviceId) > 100 || !preg_match('/^[A-Za-z0-9._:-]+$/', $deviceId))) {
            throw new ApiException(422, 'invalid_device_id', 'Device identifier is invalid.');
        }
        if ($deviceName !== null && ($deviceName === '' || strlen($deviceName) > 120 || preg_match('/[\x00-\x1F\x7F]/', $deviceName))) {
            throw new ApiException(422, 'invalid_device_name', 'Device name is invalid.');
        }
        return [$deviceId, $deviceName];
    }

    public function getUserById(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.phone, u.full_name, u.avatar_url, u.coins,
                    (SELECT COUNT(*) FROM examanswers ea 
                     JOIN examattempts at ON ea.attempt_id = at.attempt_id 
                     WHERE at.user_id = u.id) AS answered_questions
             FROM users u WHERE u.id = ? LIMIT 1'
        );
        $statement->execute([$userId]);
        $user = $statement->fetch();
        if (!$user) {
            throw new ApiException(404, 'user_not_found', 'User not found.');
        }
        return $user;
    }

    public function updateProfile(int $userId, ?string $fullName, ?array $avatarFile): void
    {
        $updates = [];
        $params = [];

        if ($fullName !== null) {
            $fullName = trim($fullName);
            if (mb_strlen($fullName) > 100) {
                throw new ApiException(422, 'invalid_input', 'Full name is too long.');
            }
            $updates[] = 'full_name = ?';
            $params[] = $fullName;
        }

        if ($avatarFile !== null && isset($avatarFile['tmp_name']) && $avatarFile['error'] === UPLOAD_ERR_OK) {
            $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mimeType = finfo_file($finfo, $avatarFile['tmp_name']);
            finfo_close($finfo);

            if (!in_array($mimeType, $allowedTypes)) {
                throw new ApiException(422, 'invalid_file_type', 'Only JPG, PNG, and WebP images are allowed.');
            }

            if ($avatarFile['size'] > 5 * 1024 * 1024) {
                throw new ApiException(422, 'file_too_large', 'Image size must be less than 5MB before compression.');
            }

            $uploadDir = TESTBOX_PRIVATE_ROOT . '/storage/avatars/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            $newFilename = $this->resizeAndSaveImage($avatarFile['tmp_name'], $uploadDir, $userId);
            $avatarUrl = '/storage/avatars/' . $newFilename;
            
            $updates[] = 'avatar_url = ?';
            $params[] = $avatarUrl;
        }

        if (empty($updates)) {
            return;
        }

        $params[] = $userId;
        $sql = 'UPDATE users SET ' . implode(', ', $updates) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function resizeAndSaveImage(string $sourcePath, string $uploadDir, int $userId): string
    {
        $imageInfo = getimagesize($sourcePath);
        if (!$imageInfo) {
            throw new ApiException(422, 'invalid_image', 'Invalid image file.');
        }

        $width = $imageInfo[0];
        $height = $imageInfo[1];
        $type = $imageInfo[2];

        $srcImage = match($type) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => imagecreatefrompng($sourcePath),
            IMAGETYPE_WEBP => imagecreatefromwebp($sourcePath),
            default => throw new ApiException(422, 'invalid_image', 'Unsupported image format.')
        };

        // تغییر سایز به حداکثر 400x400 پیکسل با حفظ نسبت ابعاد
        $maxWidth = 400;
        $maxHeight = 400;
        $ratio = min($maxWidth / $width, $maxHeight / $height);
        $newWidth = (int)($width * $ratio);
        $newHeight = (int)($height * $ratio);

        $dstImage = imagecreatetruecolor($newWidth, $newHeight);

        if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_WEBP) {
            imagealphablending($dstImage, false);
            imagesavealpha($dstImage, true);
            $transparent = imagecolorallocatealpha($dstImage, 255, 255, 255, 127);
            imagefilledrectangle($dstImage, 0, 0, $newWidth, $newHeight, $transparent);
        }

        imagecopyresampled($dstImage, $srcImage, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        
        // ذخیره با فرمت JPG و کیفیت 85% برای کاهش شدید حجم
        $finalFilename = 'avatar_' . $userId . '_' . time() . '.jpg';
        $destPath = $uploadDir . $finalFilename;
        imagejpeg($dstImage, $destPath, 85);

        imagedestroy($srcImage);
        imagedestroy($dstImage);

        return $finalFilename;
    }
    
}
