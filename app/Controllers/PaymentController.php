<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Support\ApiException;
use App\Support\Request;
use App\Support\Response;
use PDO;

final class PaymentController
{
    public function __construct(private PDO $pdo) {}

    // ⚠️ کلید RSA عمومی کافه‌بازار را از پنل توسعه‌دهندگان کپی کنید
    private const BAZAAR_RSA_PUBLIC_KEY = 'MIHNMA0GCSqGSIb3DQEBAQUAA4G7ADCBtwKBrwCgdAo0OYd6WGmgrpsvZB3KgZnjbeJVGsFLY18ICGfThlkRoEjAdmYi8TVKQQmtE9xvgII/55donS9E+vWoc8AXv4phP1c2wvl2FW8/MgN12QV62T6B5H/cTixNn3teY4s/ak2dixqZxTqTBUEzuoefz8+lp88G8Fo2XXlHvVKQJm3m4VtlucmYWpmP5cJyKI05EJd15KfNObQxCLSjjUaegkCxu2NK7cuJAg4abM0CAwEAAQ==';

    // نگاشت Product ID به تعداد سکه و قیمت (برای جلوگیری از دستکاری کلاینت)
    private const PRODUCT_MAP = [
     
        'coin_pack_50'  => ['coins' => 50,  'price' => 38000],
        'coin_pack_100' => ['coins' => 100, 'price' => 90000],
        'coin_pack_250' => ['coins' => 250, 'price' => 200000],
        'coin_pack_500' => ['coins' => 500, 'price' => 350000],
    ];

    /**
     * تایید پرداخت و اضافه کردن سکه
     * POST /v1/payment/verify
     */
    public function verifyPurchase(): never
    {
        $userId = $this->getAuthenticatedUserId();
        $body = Request::json(8192);

        $productId = trim($body['product_id'] ?? '');
        $purchaseToken = trim($body['purchase_token'] ?? '');
        $purchaseData = trim($body['purchase_data'] ?? ''); // JSON از بازار
        $signature = trim($body['signature'] ?? '');         // امضای RSA

        // ۱. اعتبارسنجی ورودی‌ها
        if (empty($productId) || empty($purchaseToken) || empty($purchaseData) || empty($signature)) {
            throw new ApiException(422, 'invalid_input', 'تمام فیلدها الزامی هستند.');
        }

        // ۲. بررسی وجود محصول در لیست مجاز
        if (!isset(self::PRODUCT_MAP[$productId])) {
            throw new ApiException(400, 'invalid_product', 'محصول نامعتبر است.');
        }

        $productInfo = self::PRODUCT_MAP[$productId];

        // ۳. بررسی تکراری نبودن purchaseToken (جلوگیری از Replay Attack)
        $stmt = $this->pdo->prepare(
            'SELECT id FROM coin_transactions WHERE purchase_token = ? LIMIT 1'
        );
        $stmt->execute([$purchaseToken]);
        if ($stmt->fetch()) {
            throw new ApiException(409, 'duplicate_purchase', 'این خرید قبلاً ثبت شده است.');
        }

        // ۴. ✅ تایید امضای RSA (حیاتی‌ترین بخش امنیتی)
        if (!$this->verifyRsaSignature($purchaseData, $signature)) {
            // ثبت تراکنش ناموفق برای بررسی ادمین
            $this->logTransaction($userId, $productId, $purchaseToken, $productInfo, 'failed');
            throw new ApiException(403, 'invalid_signature', 'امضای پرداخت نامعتبر است.');
        }

        // ۵. استخراج اطلاعات از purchaseData و بررسی صحت productId و قیمت
        $data = json_decode($purchaseData, true);
        if (!$data || !is_array($data)) {
            throw new ApiException(400, 'invalid_data', 'داده‌های پرداخت معتبر نیستند.');
        }

        // بررسی اینکه productId در داده بازار با درخواست کاربر یکی است
        if (($data['productId'] ?? '') !== $productId) {
            throw new ApiException(400, 'product_mismatch', 'عدم تطابق محصول.');
        }

        // بررسی وضعیت پرداخت (0 = Purchased)
        if (($data['purchaseState'] ?? -1) !== 0) {
            throw new ApiException(400, 'not_purchased', 'پرداخت تکمیل نشده است.');
        }

        // ۶. ✅ عملیات اتمیک: ثبت تراکنش + افزایش سکه
        $this->pdo->beginTransaction();
        try {
            // ثبت تراکنش موفق
            $this->logTransaction($userId, $productId, $purchaseToken, $productInfo, 'verified');

            // افزایش سکه کاربر
            $stmt = $this->pdo->prepare(
                'UPDATE users SET coins = coins + ? WHERE id = ?'
            );
            $stmt->execute([$productInfo['coins'], $userId]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        // ۷. دریافت موجودی جدید
        $stmt = $this->pdo->prepare('SELECT coins FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $newCoins = (int)$stmt->fetchColumn();

        Response::json([
            'ok' => true,
            'message' => 'پرداخت با موفقیت تایید شد.',
            'data' => [
                'coins_added' => $productInfo['coins'],
                'new_balance' => $newCoins,
            ],
        ]);
    }

    /**
     * تایید امضای RSA با کلید عمومی کافه‌بازار
     */    /**
     * تایید امضای RSA با کلید عمومی کافه‌بازار
     */
    private function verifyRsaSignature(string $signedData, string $signature): bool
    {
        // ۱. تمیزکاری کلید: حذف فاصله‌ها، اینترها و هدرهای احتمالی قدیمی
        $cleanKey = trim(self::BAZAAR_RSA_PUBLIC_KEY);
        $cleanKey = str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n", "\r", ' '], '', $cleanKey);

        // ۲. اضافه کردن هدرهای استاندارد و شکستن خطوط هر ۶۴ کاراکتر
        $formattedKey = "-----BEGIN PUBLIC KEY-----\n" . 
                        wordwrap($cleanKey, 64, "\n", true) . 
                        "\n-----END PUBLIC KEY-----";

        // ۳. بررسی اعتبار کلید
        $publicKeyResource = openssl_pkey_get_public($formattedKey);
        if (!$publicKeyResource) {
            error_log("Invalid RSA Key Format in PaymentController");
            return false;
        }

        // ۴. دیکد کردن امضا و بررسی
        $decodedSignature = base64_decode($signature, true);
        if ($decodedSignature === false) {
            return false;
        }

        // ۵. تایید امضا (الگوریتم SHA1 استاندارد کافه‌بازار)
        $result = openssl_verify($signedData, $decodedSignature, $publicKeyResource, OPENSSL_ALGO_SHA1);
        
        return $result === 1;
    }
    
    

    /**
     * ثبت تراکنش در دیتابیس
     */
    private function logTransaction(
        int $userId,
        string $productId,
        string $purchaseToken,
        array $productInfo,
        string $status
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO coin_transactions 
             (user_id, product_id, purchase_token, coins_amount, price_toman, status) 
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            $productId,
            $purchaseToken,
            $productInfo['coins'],
            $productInfo['price'],
            $status,
        ]);
    }

    /**
     * متد کمکی احراز هویت
     */
    private function getAuthenticatedUserId(): int
    {
        $token = Request::bearerToken();
        if ($token === null) throw new ApiException(401, 'unauthorized', 'Token required.');

        $tokenHash = hash('sha256', $token, true);
        $stmt = $this->pdo->prepare(
            'SELECT s.user_id FROM auth_sessions s 
             WHERE s.access_token_hash = ? AND s.revoked_at IS NULL 
             AND s.access_expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        $session = $stmt->fetch();
        
        if (!$session) throw new ApiException(401, 'unauthorized', 'Invalid token.');

        return (int)$session['user_id'];
    }
}