<?php
// ==========================================
// تنظیمات امنیتی و دیتابیس
// ==========================================
define('ADMIN_SECRET_KEY', 'MySuperSecretKey_987654321'); // ⚠️ این را تغییر دهید

if (!isset($_GET['key']) || $_GET['key'] !== ADMIN_SECRET_KEY) {
    http_response_code(403);
    die('<h1 style="color:red; text-align:center; margin-top:50px; font-family:Tahoma;">403 Forbidden: دسترسی غیرمجاز</h1>');
}


$host = 'localhost';
$dbname = 'taleaiir_testbox_auth';
$username = 'taleaiir_adminamir1381519';
$password = '5b4c831890860ecc38e77ba9';



try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("خطا در اتصال به دیتابیس. لطفاً تنظیمات را بررسی کنید.");
}

// ==========================================
// API داخلی برای دریافت پیام‌ها (AJAX)
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'get_messages' && isset($_GET['chat_id'])) {
    $chatId = (int)$_GET['chat_id'];
    $stmt = $pdo->prepare("SELECT id, sender_type, message, created_at FROM support_messages WHERE chat_id = ? ORDER BY created_at ASC");
    $stmt->execute([$chatId]);
    $messages = $stmt->fetchAll();
    
    $pdo->prepare("UPDATE support_messages SET is_read = 1 WHERE chat_id = ? AND sender_type = 'user'")->execute([$chatId]);
    
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'data' => $messages]);
    exit;
}

// ==========================================
// پردازش ارسال پاسخ توسط ادمین (AJAX)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['chat_id'], $_POST['message'])) {
    $chatId = (int)$_POST['chat_id'];
    $message = trim($_POST['message']);
    
    if (!empty($message)) {
        // ✅ اصلاح ساعت: استفاده از NOW() به جای UTC_TIMESTAMP برای هماهنگی با ساعت ایران
        $stmt = $pdo->prepare("INSERT INTO support_messages (chat_id, sender_type, message, created_at) VALUES (?, 'admin', ?, NOW())");
        $stmt->execute([$chatId, $message]);
        
        $pdo->prepare("UPDATE support_chats SET status = 'open', updated_at = NOW() WHERE id = ?")->execute([$chatId]);
        
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true]);
        exit;
    }
}

// ==========================================
// دریافت لیست چت‌ها
// ==========================================
$stmt = $pdo->query("
    SELECT sc.id, sc.user_id, sc.status, u.phone, u.full_name,
           (SELECT COUNT(*) FROM support_messages sm WHERE sm.chat_id = sc.id AND sm.sender_type = 'user' AND sm.is_read = 0) as unread_count,
           sc.updated_at
    FROM support_chats sc
    JOIN users u ON u.id = sc.user_id
    ORDER BY sc.updated_at DESC
");
$chats = $stmt->fetchAll();
$selectedChatId = isset($_GET['chat_id']) ? (int)$_GET['chat_id'] : null;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پنل پشتیبانی تست‌باکس</title>
    <style>
        /* ✅ تعریف متغیرهای رنگی برای پشتیبانی آسان از دارک مود */
        :root {
            --bg-body: #e5ddd5;
            --bg-sidebar: #ffffff;
            --bg-chat: #efeae2;
            --bg-msg-user: #ffffff;
            --bg-msg-admin: #d9fdd3;
            --text-primary: #111b21;
            --text-secondary: #667781;
            --border-color: #d1d7db;
            --accent-color: #075e54;
            --accent-hover: #054c44;
            --input-bg: #ffffff;
        }

        /* ✅ حالت تاریک (Dark Mode) */
        [data-theme="dark"] {
            --bg-body: #0b141a;
            --bg-sidebar: #111b21;
            --bg-chat: #0b141a;
            --bg-msg-user: #202c33;
            --bg-msg-admin: #005c4b;
            --text-primary: #e9edef;
            --text-secondary: #8696a0;
            --border-color: #222d34;
            --accent-color: #00a884;
            --accent-hover: #008f6f;
            --input-bg: #2a3942;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; outline: none; }
        body { font-family: 'Tahoma', 'Segoe UI', sans-serif; background: var(--bg-body); display: flex; height: 100vh; overflow: hidden; color: var(--text-primary); transition: background 0.3s; }
        
        /* سایدبار */
        .sidebar { width: 340px; background: var(--bg-sidebar); border-left: 1px solid var(--border-color); display: flex; flex-direction: column; transition: background 0.3s; }
        .sidebar-header { padding: 15px; background: var(--accent-color); color: #fff; font-weight: bold; font-size: 16px; display: flex; justify-content: space-between; align-items: center; }
        .theme-toggle { background: none; border: none; color: #fff; cursor: pointer; font-size: 20px; padding: 5px; }
        
        .chat-list { flex: 1; overflow-y: auto; }
        .chat-item { padding: 12px 15px; border-bottom: 1px solid var(--border-color); cursor: pointer; transition: 0.2s; display: flex; align-items: center; gap: 12px; }
        .chat-item:hover { background: rgba(0,0,0,0.03); }
        [data-theme="dark"] .chat-item:hover { background: rgba(255,255,255,0.05); }
        .chat-item.active { background: rgba(0,0,0,0.05); border-right: 4px solid var(--accent-color); }
        [data-theme="dark"] .chat-item.active { background: rgba(255,255,255,0.08); }
        
        .chat-item .avatar { width: 48px; height: 48px; background: var(--border-color); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 22px; color: var(--text-secondary); flex-shrink: 0; }
        .chat-item .info { flex: 1; min-width: 0; }
        .chat-item .name { font-weight: bold; color: var(--text-primary); font-size: 15px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .chat-item .phone { font-size: 12px; color: var(--text-secondary); margin-top: 3px; }
        .chat-item .badge { background: #25d366; color: #fff; padding: 2px 7px; border-radius: 12px; font-size: 11px; font-weight: bold; flex-shrink: 0; }

        /* پنجره چت اصلی */
        .main { flex: 1; display: flex; flex-direction: column; background: var(--bg-chat); position: relative; transition: background 0.3s; }
        /* پترن پس‌زمینه چت */
        .main::before { content: ""; position: absolute; top: 0; left: 0; right: 0; bottom: 0; background-image: url('https://user-images.githubusercontent.com/15075759/28719144-86dc0f70-73b1-11e7-911d-60d70fcded21.png'); opacity: 0.06; pointer-events: none; }
        [data-theme="dark"] .main::before { opacity: 0.03; }
        
        .chat-header { padding: 10px 20px; background: var(--bg-sidebar); border-bottom: 1px solid var(--border-color); display: flex; align-items: center; gap: 12px; z-index: 10; transition: background 0.3s; }
        .chat-header .name { font-weight: bold; font-size: 16px; color: var(--text-primary); }
        .chat-header .status { font-size: 12px; color: var(--text-secondary); }
        
        .messages-container { flex: 1; overflow-y: auto; padding: 20px; display: flex; flex-direction: column; gap: 6px; z-index: 10; }
        
        .msg { max-width: 65%; padding: 8px 12px; border-radius: 8px; position: relative; font-size: 14px; line-height: 1.6; box-shadow: 0 1px 2px rgba(0,0,0,0.1); word-wrap: break-word; }
        .msg.user { background: var(--bg-msg-user); color: var(--text-primary); align-self: flex-start; border-top-right-radius: 0; }
        .msg.admin { background: var(--bg-msg-admin); color: var(--text-primary); align-self: flex-end; border-top-left-radius: 0; }
        .msg .time { font-size: 10px; color: var(--text-secondary); float: left; margin-top: 6px; margin-right: 8px; }
        
        .reply-box { padding: 12px 20px; background: var(--bg-sidebar); display: flex; gap: 12px; align-items: flex-end; z-index: 10; border-top: 1px solid var(--border-color); transition: background 0.3s; }
        .reply-box textarea { flex: 1; padding: 12px 15px; border: 1px solid var(--border-color); border-radius: 8px; resize: none; font-family: inherit; font-size: 14px; color: var(--text-primary); background: var(--input-bg); max-height: 120px; transition: border 0.2s; }
        .reply-box textarea:focus { border-color: var(--accent-color); }
        .reply-box button { width: 48px; height: 48px; background: var(--accent-color); color: #fff; border: none; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s; flex-shrink: 0; }
        .reply-box button:hover { background: var(--accent-hover); }
        .reply-box button:disabled { background: var(--text-secondary); cursor: not-allowed; }
        
        .empty-state { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; color: var(--text-secondary); z-index: 10; background: var(--bg-sidebar); }
        .empty-state svg { width: 80px; height: 80px; fill: var(--text-secondary); opacity: 0.3; margin-bottom: 15px; }
    </style>
</head>
<body>

    <!-- سایدبار لیست چت‌ها -->
    <div class="sidebar">
        <div class="sidebar-header">
            <span>پشتیبانی تست‌باکس</span>
            <button class="theme-toggle" onclick="toggleTheme()" title="تغییر تم">🌙</button>
        </div>
        <div class="chat-list">
            <?php foreach ($chats as $chat): ?>
                <a href="?key=<?= ADMIN_SECRET_KEY ?>&chat_id=<?= $chat['id'] ?>" style="text-decoration: none; color: inherit;">
                    <div class="chat-item <?= $chat['id'] == $selectedChatId ? 'active' : '' ?>">
                        <div class="avatar">👤</div>
                        <div class="info">
                            <div class="name"><?= htmlspecialchars($chat['full_name'] ?: 'کاربر ناشناس') ?></div>
                            <div class="phone">📱 <?= htmlspecialchars($chat['phone']) ?></div>
                        </div>
                        <?php if ($chat['unread_count'] > 0): ?>
                            <span class="badge"><?= $chat['unread_count'] ?></span>
                        <?php endif; ?>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- پنجره چت -->
    <?php if ($selectedChatId): ?>
        <div class="main">
            <div class="chat-header">
                <div class="avatar" style="width:42px; height:42px; font-size:20px;">👤</div>
                <div>
                    <div class="name">کاربر ID: <?= $selectedChatId ?></div>
                    <div class="status">آنلاین</div>
                </div>
            </div>
            
            <div class="messages-container" id="messagesContainer">
                <!-- پیام‌ها توسط جاوااسکریپت اینجا لود می‌شوند -->
            </div>

            <form class="reply-box" id="replyForm">
                <input type="hidden" name="chat_id" value="<?= $selectedChatId ?>">
                <textarea name="message" id="messageInput" rows="1" placeholder="پیام خود را بنویسید... (Enter برای ارسال، Shift+Enter برای خط جدید)" required></textarea>
                <button type="submit" id="sendBtn" title="ارسال">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>
                </button>
            </form>
        </div>
    <?php else: ?>
        <div class="empty-state">
            <svg viewBox="0 0 24 24"><path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2z"/></svg>
            <h3>یک گفتگو را از منوی سمت راست انتخاب کنید</h3>
        </div>
    <?php endif; ?>

    <script>
        const selectedChatId = <?= $selectedChatId ? $selectedChatId : 'null' ?>;
        const messagesContainer = document.getElementById('messagesContainer');
        let lastMessageCount = 0;

        // ✅ مدیریت دارک مود
        function toggleTheme() {
            const currentTheme = document.documentElement.getAttribute('data-theme');
            const newTheme = currentTheme === 'dark' ? 'light' : 'dark';
            document.documentElement.setAttribute('data-theme', newTheme);
            localStorage.setItem('theme', newTheme);
            document.querySelector('.theme-toggle').textContent = newTheme === 'dark' ? '☀️' : '🌙';
        }

        // بارگذاری تم ذخیره‌شده
        const savedTheme = localStorage.getItem('theme') || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        document.documentElement.setAttribute('data-theme', savedTheme);
        document.querySelector('.theme-toggle').textContent = savedTheme === 'dark' ? '☀️' : '🌙';

        // ✅ فرمت دقیق ساعت (تبدیل به ساعت ایران)
        function formatTime(dateString) {
            const date = new Date(dateString);
            return date.toLocaleTimeString('fa-IR', { hour: '2-digit', minute: '2-digit', hour12: false });
        }

        async function fetchMessages() {
            if (!selectedChatId) return;
            try {
                const response = await fetch(`?key=<?= ADMIN_SECRET_KEY ?>&action=get_messages&chat_id=${selectedChatId}`);
                const result = await response.json();
                
                if (result.ok) {
                    if (result.data.length !== lastMessageCount) {
                        renderMessages(result.data);
                        lastMessageCount = result.data.length;
                    }
                }
            } catch (error) {
                console.error('Error fetching messages:', error);
            }
        }

        function renderMessages(messages) {
            messagesContainer.innerHTML = '';
            messages.forEach(msg => {
                const div = document.createElement('div');
                div.className = `msg ${msg.sender_type}`;
                div.innerHTML = `
                    ${msg.message.replace(/\n/g, '<br>')}
                    <span class="time">${formatTime(msg.created_at)}</span>
                `;
                messagesContainer.appendChild(div);
            });
            scrollToBottom();
        }

        function scrollToBottom() {
            messagesContainer.scrollTop = messagesContainer.scrollHeight;
        }

        // ✅ ارسال با Enter (و Shift+Enter برای خط جدید)
        document.getElementById('messageInput').addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault(); // جلوگیری از رفتن به خط جدید
                document.getElementById('replyForm').dispatchEvent(new Event('submit', { cancelable: true }));
            }
        });

        document.getElementById('replyForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const textarea = document.getElementById('messageInput');
            const message = textarea.value.trim();
            if (!message) return;

            const formData = new FormData(this);
            const btn = document.getElementById('sendBtn');
            btn.disabled = true;

            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const result = await response.json();
                
                if (result.ok) {
                    textarea.value = '';
                    textarea.style.height = 'auto';
                    fetchMessages();
                }
            } catch (error) {
                alert('خطا در ارسال پیام');
            } finally {
                btn.disabled = false;
                textarea.focus();
            }
        });

        document.getElementById('messageInput').addEventListener('input', function() {
            this.style.height = 'auto';
            this.style.height = (this.scrollHeight) + 'px';
        });

        if (selectedChatId) {
            fetchMessages();
            setInterval(fetchMessages, 3000);
        }
    </script>
</body>
</html>