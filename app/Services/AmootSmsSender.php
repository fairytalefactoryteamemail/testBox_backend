<?php
declare(strict_types=1);

namespace App\Services;

final class AmootSmsSender implements SmsSender
{
    public function __construct(
        private string $token,
        private string $endpoint,
        private int $timeoutSeconds,
        private int $otpLength
    ) {
        if ($token === '') {
            throw new \RuntimeException('Amoot SMS token is not configured.');
        }
        if (!str_starts_with($endpoint, 'https://portal.amootsms.com/')) {
            throw new \RuntimeException('Amoot endpoint must use the official HTTPS host.');
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP cURL extension is required for Amoot SMS.');
        }
    }

    public function sendOtp(string $e164Phone, string $code): void
    {
        // Amoot examples use the Iranian national mobile format without +98.
        $mobile = str_starts_with($e164Phone, '+98') ? substr($e164Phone, 3) : $e164Phone;
        $form = http_build_query([
            'Mobile' => $mobile,
            'CodeLength' => $this->otpLength,
            'OptionalCode' => $code,
        ]);

        $curl = curl_init($this->endpoint);
        if ($curl === false) {
            throw new \RuntimeException('Could not initialize SMS transport.');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $form,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . $this->token,
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);

        $body = curl_exec($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_errno($curl);
        curl_close($curl);

        if ($body === false || $curlError !== 0 || $httpCode < 200 || $httpCode >= 300) {
            throw new \RuntimeException('Amoot SMS request failed.');
        }

        try {
            $payload = json_decode((string)$body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('Amoot SMS returned an invalid response.');
        }

        if (!is_array($payload) || $this->responseIndicatesFailure($payload, $code)) {
            throw new \RuntimeException('Amoot SMS did not accept the OTP request.');
        }
    }

    private function responseIndicatesFailure(array $payload, string $expectedCode): bool
    {
        $records = $payload['Data'] ?? $payload['data'] ?? null;
        $record = is_array($records) && array_is_list($records) ? ($records[0] ?? null) : $records;
        if (!is_array($record) || !array_key_exists('Code', $record)) {
            return true;
        }
        if (!hash_equals($expectedCode, (string)$record['Code'])) {
            return true;
        }

        $candidates = [];
        if (isset($payload['Status'])) {
            $candidates[] = $payload['Status'];
        } elseif (isset($payload['status'])) {
            $candidates[] = $payload['status'];
        }
        if (is_array($record) && array_key_exists('Status', $record)) {
            $candidates[] = $record['Status'];
        }

        foreach ($candidates as $status) {
            if ($status === false || $status === 0 || $status === '0') {
                return true;
            }
            if (is_string($status)) {
                $value = function_exists('mb_strtolower') ? mb_strtolower($status, 'UTF-8') : strtolower($status);
                if (str_contains($value, 'error') || str_contains($value, 'fail') || str_contains($value, 'ناموفق') || str_contains($value, 'خطا')) {
                    return true;
                }
            }
        }
        return false;
    }
}
