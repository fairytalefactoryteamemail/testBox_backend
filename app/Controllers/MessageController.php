<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Support\ApiException;
use App\Support\Request;
use App\Support\Response;
use PDO;

final class MessageController
{
    public function __construct(private PDO $pdo) {}

    // ۱. دریافت پیام‌های کاربر (برای اپلیکیشن)
    public function index(): never
    {
        $userId = $this->getAuthenticatedUserId();

        $stmt = $this->pdo->prepare(
            'SELECT m.id, m.title, m.body, m.icon, m.sender, m.created_at,
                    IF(mr.message_id IS NOT NULL, 1, 0) AS is_read
             FROM messages m
             LEFT JOIN message_reads mr ON m.id = mr.message_id AND mr.user_id = ?
             WHERE m.user_id IS NULL OR m.user_id = ?
             ORDER BY m.created_at DESC
             LIMIT 50'
        );
        $stmt->execute([$userId, $userId]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::json(['ok' => true, 'data' => $messages]);
    }

    // ۲. تعداد پیام‌های خوانده نشده
    public function unreadCount(): never
    {
        $userId = $this->getAuthenticatedUserId();

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(m.id) 
             FROM messages m
             LEFT JOIN message_reads mr ON m.id = mr.message_id AND mr.user_id = ?
             WHERE (m.user_id IS NULL OR m.user_id = ?) AND mr.message_id IS NULL'
        );
        $stmt->execute([$userId, $userId]);
        $count = (int)$stmt->fetchColumn();

        Response::json(['ok' => true, 'data' => ['unread_count' => $count]]);
    }

    // ۳. ارسال پیام پشتیبانی توسط کاربر
    // ۳. ارسال پیام پشتیبانی توسط کاربر (به جداول جدید support_chats و support_messages)
    public function send(): never
    {
        $userId = $this->getAuthenticatedUserId();
        $body = Request::json(4096);
        
        // ✅ امنیت: Trim کردن و محدود کردن طول ورودی
        $messageText = mb_substr(trim($body['message'] ?? ''), 0, 2000);

        if (empty($messageText)) {
            throw new ApiException(422, 'invalid_input', 'متن پیام نمی‌تواند خالی باشد.');
        }

        // مرحله ۱: بررسی اینکه آیا کاربر از قبل چت باز دارد یا خیر
        $stmt = $this->pdo->prepare(
            'SELECT id, status FROM support_chats WHERE user_id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $chat = $stmt->fetch();

        if (!$chat) {
            // اگر چت ندارد، یک چت جدید برایش بساز
            $stmt = $this->pdo->prepare(
                'INSERT INTO support_chats (user_id, status) VALUES (?, "open")'
            );
            $stmt->execute([$userId]);
            $chatId = (int)$this->pdo->lastInsertId();
        } else {
            $chatId = (int)$chat['id'];
            // اگر چت بسته بود، دوباره بازش کن
            if ($chat['status'] === 'closed') {
                $stmt = $this->pdo->prepare(
                    'UPDATE support_chats SET status = "open" WHERE id = ?'
                );
                $stmt->execute([$chatId]);
            }
        }

        // مرحله ۲: ذخیره پیام کاربر در جدول support_messages
        $stmt = $this->pdo->prepare(
            'INSERT INTO support_messages (chat_id, sender_type, message, created_at) 
             VALUES (?, "user", ?, UTC_TIMESTAMP())'
        );
        $stmt->execute([$chatId, $messageText]);

        Response::json(['ok' => true, 'message' => 'پیام شما با موفقیت ارسال شد.']);
    }

    // ۴. علامت‌گذاری پیام به عنوان خوانده شده
    public function markAsRead(): never
    {
        $userId = $this->getAuthenticatedUserId();
        $body = Request::json(1024);
        $messageId = (int)($body['message_id'] ?? 0);

        if (!$messageId) {
            throw new ApiException(422, 'invalid_input', 'message_id is required.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO message_reads (message_id, user_id) VALUES (?, ?)'
        );
        $stmt->execute([$messageId, $userId]);

        Response::json(['ok' => true, 'message' => 'Marked as read']);
    }    // دریافت تاریخچه چت پشتیبانی کاربر
    public function getSupportHistory(): never
    {
        $userId = $this->getAuthenticatedUserId();

        // ۱. پیدا کردن چت مربوط به این کاربر
        $stmt = $this->pdo->prepare(
            'SELECT id FROM support_chats WHERE user_id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $chat = $stmt->fetch();

        if (!$chat) {
            // اگر هنوز چتی ندارد، آرایه خالی برگردان
            Response::json(['ok' => true, 'data' => []]);
            // ✅ خط return; را از اینجا حذف کردیم
        }

        $chatId = (int)$chat['id'];

        // ۲. دریافت تمام پیام‌های این چت
        $stmt = $this->pdo->prepare(
            'SELECT sender_type, message, created_at
             FROM support_messages
             WHERE chat_id = ?
             ORDER BY created_at ASC'
        );
        $stmt->execute([$chatId]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // ۳. علامت‌گذاری پیام‌های ادمین به عنوان "خوانده شده"
        $stmt = $this->pdo->prepare(
            'UPDATE support_messages SET is_read = 1 WHERE chat_id = ? AND sender_type = "admin" AND is_read = 0'
        );
        $stmt->execute([$chatId]);

        Response::json(['ok' => true, 'data' => $messages]);
    }
  
    // ==========================================
    // متد کمکی برای جلوگیری از تکرار کد احراز هویت
    // ==========================================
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
} // <--- این آکولاد پایانی باید حتماً باشد و بعد از آن هیچ چیز دیگری نباشد