<?php
declare(strict_types=1);

namespace App\Services;

interface SmsSender
{
    public function sendOtp(string $e164Phone, string $code): void;
}
