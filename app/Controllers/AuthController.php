<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuthService;
use App\Support\ApiException;
use App\Support\Request;
use App\Support\Response;

final class AuthController
{
    public function __construct(private AuthService $authService, private int $maxRequestBytes)
    {
    }

    public function registerRequestCode(): never
    {
        $body = Request::json($this->maxRequestBytes);
        $phone = AuthService::normalizeIranianPhone($this->requiredString($body, 'phone', 32));
        $this->authService->requestRegistrationCode($phone, Request::clientIp());

        Response::json([
            'ok' => true,
            'message' => 'If this number can be registered, a verification code has been sent.',
            'expires_in' => 300,
        ], 202);
    }

    public function registerComplete(): never
    {
        $body = Request::json($this->maxRequestBytes);
        $phone = AuthService::normalizeIranianPhone($this->requiredString($body, 'phone', 32));
        $code = $this->requiredString($body, 'code', 12);
        $password = $this->requiredString($body, 'password', 1024, false);
        $deviceId = $this->optionalString($body, 'device_id', 100);
        $deviceName = $this->optionalString($body, 'device_name', 120);

        $tokens = $this->authService->completeRegistration($phone, $code, $password, $deviceId, $deviceName);
        Response::json(['ok' => true, 'data' => $tokens], 201);
    }

    public function login(): never
    {
        $body = Request::json($this->maxRequestBytes);
        $phone = AuthService::normalizeIranianPhone($this->requiredString($body, 'phone', 32));
        $password = $this->requiredString($body, 'password', 1024, false);
        $deviceId = $this->optionalString($body, 'device_id', 100);
        $deviceName = $this->optionalString($body, 'device_name', 120);

        $tokens = $this->authService->login($phone, $password, $deviceId, $deviceName, Request::clientIp());
        Response::json(['ok' => true, 'data' => $tokens]);
    }

    public function refresh(): never
    {
        $body = Request::json($this->maxRequestBytes);
        $refreshToken = $this->requiredString($body, 'refresh_token', 100);
        $tokens = $this->authService->refresh($refreshToken);
        Response::json(['ok' => true, 'data' => $tokens]);
    }

    public function logout(): never
    {
        $token = Request::bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
        }
        $session = $this->authService->authenticateAccessToken($token);
        $this->authService->logout((int)$session['session_id']);
        Response::json(['ok' => true, 'message' => 'Signed out.']);
    }

    // متد me (فقط یک بار تعریف شده و شامل فیلدهای جدید است)
   public function me(): never
{
    $token = Request::bearerToken();
    if ($token === null) {
        throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
    }
    $session = $this->authService->authenticateAccessToken($token);
    $user = $this->authService->getUserById((int)$session['user_id']);

    Response::json([
        'ok' => true,
        'data' => [
               'user' => [
                    'id' => (int)$user['id'],
                    'phone' => $user['phone'],
                    'full_name' => $user['full_name'],
                    'avatar_url' => $user['avatar_url'],
                    'coins' => (int)($user['coins'] ?? 0),
                    'answered_questions' => (int)($user['answered_questions'] ?? 0),
                ],
            'session' => [
                'id' => (int)$session['session_id'],
                'absolute_expires_at' => $session['absolute_expires_at'],
            ],
        ],
    ]);
}

    public function passwordResetRequestCode(): never
    {
        $body = Request::json($this->maxRequestBytes);
        $phone = AuthService::normalizeIranianPhone($this->requiredString($body, 'phone', 32));
        $this->authService->requestPasswordResetCode($phone, Request::clientIp());

        Response::json([
            'ok' => true,
            'message' => 'If an account exists for this number, a verification code has been sent.',
            'expires_in' => 300,
        ], 202);
    }

    public function passwordResetComplete(): never
    {
        $body = Request::json($this->maxRequestBytes);
        $phone = AuthService::normalizeIranianPhone($this->requiredString($body, 'phone', 32));
        $code = $this->requiredString($body, 'code', 12);
        $newPassword = $this->requiredString($body, 'new_password', 1024, false);

        $this->authService->completePasswordReset($phone, $code, $newPassword);
        Response::json(['ok' => true, 'message' => 'Password changed. Please sign in again.']);
    }

    // متد جدید برای آپدیت پروفایل
    public function updateProfile(): never
    {
        $token = Request::bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
        }
        $session = $this->authService->authenticateAccessToken($token);

        $fullName = $_POST['full_name'] ?? null;
        $avatarFile = $_FILES['avatar'] ?? null;

        $this->authService->updateProfile((int)$session['user_id'], $fullName, $avatarFile);

        $updatedUser = $this->authService->getUserById((int)$session['user_id']);
        Response::json([
            'ok' => true,
            'message' => 'Profile updated successfully.',
            'data' => [
                'full_name' => $updatedUser['full_name'],
                'avatar_url' => $updatedUser['avatar_url'],
            ]
        ]);
    }

    private function requiredString(array $body, string $key, int $maxBytes, bool $trimValue = true): string
    {
        $value = $body[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > $maxBytes) {
            throw new ApiException(422, 'invalid_input', 'A required input is missing or invalid.');
        }
        return $trimValue ? trim($value) : $value;
    }

    private function optionalString(array $body, string $key, int $maxBytes): ?string
    {
        if (!array_key_exists($key, $body) || $body[$key] === null || $body[$key] === '') {
            return null;
        }
        if (!is_string($body[$key]) || strlen($body[$key]) > $maxBytes) {
            throw new ApiException(422, 'invalid_input', 'An optional input is invalid.');
        }
        return trim($body[$key]);
    }
}