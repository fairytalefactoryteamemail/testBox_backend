<?php
declare(strict_types=1);

namespace App\Security;

use App\Support\ApiException;

final class PasswordHasher
{
    public function validate(string $password): void
    {
        if (!preg_match('//u', $password)) {
            throw new ApiException(422, 'invalid_password', 'Password must be valid UTF-8.');
        }

        preg_match_all('/./us', $password, $characters);
        $length = count($characters[0] ?? []);

        // تغییر از ۱۲ به ۸ کاراکتر
        if ($length < 8 || strlen($password) > 1024) {
            throw new ApiException(422, 'weak_password', 'Password must contain at least 8 characters and be at most 1024 bytes.');
        }

        if (!$this->supportsArgon2id() && strlen($password) > 72) {
            throw new ApiException(422, 'password_too_long', 'Password is too long for the available password hashing algorithm.');
        }
    }

    public function hash(string $password): string
    {
        if ($this->supportsArgon2id()) {
            $hash = password_hash($password, PASSWORD_ARGON2ID, [
                'memory_cost' => 19456,
                'time_cost' => 2,
                'threads' => 1,
            ]);
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
        }

        if (!is_string($hash)) {
            throw new \RuntimeException('Password hashing failed.');
        }

        return $hash;
    }

    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        if ($this->supportsArgon2id()) {
            return password_needs_rehash($hash, PASSWORD_ARGON2ID, [
                'memory_cost' => 19456,
                'time_cost' => 2,
                'threads' => 1,
            ]);
        }

        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    private function supportsArgon2id(): bool
    {
        return defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true);
    }
}