<?php
declare(strict_types=1);

namespace App\Services;

use App\Security\RateLimiter;
use App\Support\ApiException;
use PDO;
use Throwable;

final class OtpService
{
    public function __construct(
        private PDO $pdo,
        private RateLimiter $rateLimiter,
        private SmsSender $smsSender,
        private string $appKey,
        private int $otpLength,
        private int $otpTtlSeconds,
        private int $maxAttempts,
        private int $phoneCooldownSeconds,
        private int $phoneHourLimit,
        private int $ipHourLimit
    ) {
    }

    public function request(string $phone, string $purpose, string $ip, bool $eligible): void
    {
        if (!in_array($purpose, ['register', 'password_reset'], true)) {
            throw new \InvalidArgumentException('Unsupported OTP purpose.');
        }

        $ipHash = hash_hmac('sha256', $ip, $this->appKey, true);
        $this->enforceRateLimits($phone, $ipHash, $purpose);

        // Do not reveal whether the phone is already registered or eligible.
        if (!$eligible) {
            return;
        }

        $minCode = 10 ** ($this->otpLength - 1);
        $maxCode = (10 ** $this->otpLength) - 1;
        $code = (string)random_int($minCode, $maxCode);
        $codeHash = $this->hashCode($phone, $purpose, $code);

        $this->pdo->beginTransaction();
        try {
            $cancel = $this->pdo->prepare(
                'UPDATE otp_challenges SET consumed_at = UTC_TIMESTAMP() WHERE phone = ? AND purpose = ? AND consumed_at IS NULL'
            );
            $cancel->execute([$phone, $purpose]);

            $insert = $this->pdo->prepare(
                'INSERT INTO otp_challenges (phone, purpose, code_hash, expires_at, request_ip_hash, created_at) VALUES (?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND), ?, UTC_TIMESTAMP())'
            );
            $insert->execute([$phone, $purpose, $codeHash, $this->otpTtlSeconds, $ipHash]);
            $challengeId = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        try {
            $this->smsSender->sendOtp($phone, $code);
        } catch (Throwable $exception) {
            $cancel = $this->pdo->prepare('UPDATE otp_challenges SET consumed_at = UTC_TIMESTAMP() WHERE id = ?');
            $cancel->execute([$challengeId]);
            throw new ApiException(503, 'sms_unavailable', 'Could not send the verification code. Please try again later.');
        }
    }

    public function latestChallengeForUpdate(string $phone, string $purpose): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM otp_challenges WHERE phone = ? AND purpose = ? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE'
        );
        $statement->execute([$phone, $purpose]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    public function verifyLockedChallenge(array $challenge, string $phone, string $purpose, string $code): bool
    {
        if ((int)$challenge['attempts'] >= $this->maxAttempts) {
            return false;
        }
        if (strtotime($challenge['expires_at'] . ' UTC') <= time()) {
            return false;
        }
        $candidate = $this->hashCode($phone, $purpose, $code);
        return hash_equals($challenge['code_hash'], $candidate);
    }

    public function markFailedAttempt(array $challenge): void
    {
        $attempts = (int)$challenge['attempts'] + 1;
        $statement = $this->pdo->prepare(
            'UPDATE otp_challenges SET attempts = ?, consumed_at = IF(? >= ?, UTC_TIMESTAMP(), consumed_at) WHERE id = ?'
        );
        $statement->execute([$attempts, $attempts, $this->maxAttempts, $challenge['id']]);
    }

    public function consumeChallenge(int $id): void
    {
        $statement = $this->pdo->prepare('UPDATE otp_challenges SET consumed_at = UTC_TIMESTAMP() WHERE id = ?');
        $statement->execute([$id]);
    }

    private function enforceRateLimits(string $phone, string $ipHash, string $purpose): void
    {
        $ipLabel = bin2hex($ipHash);
        $phoneScope = $purpose . ':phone:' . $phone;
        $ipScope = $purpose . ':ip:' . $ipLabel;

        if (!$this->rateLimiter->consume($phoneScope . ':cooldown', 1, $this->phoneCooldownSeconds)) {
            throw new ApiException(429, 'otp_cooldown', 'Please wait before requesting another code.');
        }
        if (!$this->rateLimiter->consume($phoneScope . ':hour', $this->phoneHourLimit, 3600)) {
            throw new ApiException(429, 'otp_rate_limited', 'Too many verification requests. Try again later.');
        }
        if (!$this->rateLimiter->consume($ipScope . ':hour', $this->ipHourLimit, 3600)) {
            throw new ApiException(429, 'otp_rate_limited', 'Too many verification requests from this network. Try again later.');
        }
    }

    private function hashCode(string $phone, string $purpose, string $code): string
    {
        return hash_hmac('sha256', $phone . '|' . $purpose . '|' . $code, $this->appKey, true);
    }
}
