<?php
declare(strict_types=1);

namespace App\Services;

final class LogSmsSender implements SmsSender
{
    public function __construct(private string $logFile, private string $environment)
    {
        if ($environment === 'production') {
            throw new \RuntimeException('The log SMS driver is forbidden in production.');
        }
    }

    public function sendOtp(string $e164Phone, string $code): void
    {
        $directory = dirname($this->logFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create private development log directory.');
        }

        $line = sprintf("%s phone=%s otp=%s\n", gmdate('c'), $e164Phone, $code);
        if (file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Cannot write development OTP log.');
        }
        @chmod($this->logFile, 0600);
    }
}
