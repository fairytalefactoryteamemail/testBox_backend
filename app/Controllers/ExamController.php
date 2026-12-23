<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Support\ApiException;
use App\Support\Request;
use App\Support\Response;
use PDO;

final class ExamController
{
    public function __construct(private PDO $pdo) {}




    
    // شروع آزمون
      // شروع آزمون
    public function start(): never
    {
        $token = Request::bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
        }

        $tokenHash = hash('sha256', $token, true);
        $stmt = $this->pdo->prepare(
            'SELECT s.user_id FROM auth_sessions s 
             WHERE s.access_token_hash = ? AND s.revoked_at IS NULL 
             AND s.access_expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        $session = $stmt->fetch();

        if (!$session) {
            throw new ApiException(401, 'unauthorized', 'Invalid or expired token.');
        }

        $userId = (int)$session['user_id'];
        $body = Request::json(16384);
        $bookId = $body['book_id'] ?? null;
        $totalQuestions = (int)($body['total_questions'] ?? 20);

        if (!$bookId || $totalQuestions < 1 || $totalQuestions > 100) {
            throw new ApiException(422, 'invalid_input', 'Invalid book_id or total_questions.');
        }

        // بررسی وجود کتاب
        $stmt = $this->pdo->prepare('SELECT book_id FROM books WHERE book_id = ?');
        $stmt->execute([$bookId]);
        if (!$stmt->fetch()) {
            throw new ApiException(404, 'book_not_found', 'Book not found.');
        }

        // دریافت موجودی سکه
        $stmt = $this->pdo->prepare('SELECT coins FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $userCoins = (int)$stmt->fetchColumn();

        // دریافت سوالات تصادفی
        $stmt = $this->pdo->prepare(
            'SELECT question_id, question, options 
             FROM questions 
             WHERE book_id = ? 
             ORDER BY RAND() 
             LIMIT ?'
        );
        $stmt->execute([$bookId, $totalQuestions]);
        $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $actualCount = count($questions);

        if ($actualCount === 0) {
            throw new ApiException(404, 'no_questions', 'No questions available for this book.');
        }

        // بررسی سکه بر اساس تعداد واقعی سوالات
        if ($userCoins < $actualCount) {
            throw new ApiException(402, 'insufficient_coins',
                "سکه کافی ندارید. برای {$actualCount} سوال به {$actualCount} سکه نیاز دارید. موجودی شما: {$userCoins} سکه.");
        }

        // ساخت attempt + کسر سکه (اتمیک)
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO examattempts (user_id, book_id, total_questions, started_at, status) 
                 VALUES (?, ?, ?, UTC_TIMESTAMP(), "in_progress")'
            );
            $stmt->execute([$userId, $bookId, $actualCount]);
            $attemptId = (int)$this->pdo->lastInsertId();

            $stmt = $this->pdo->prepare('UPDATE users SET coins = coins - ? WHERE id = ?');
            $stmt->execute([$actualCount, $userId]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        Response::json([
            'ok' => true,
            'data' => [
                'attempt_id' => $attemptId,
                'questions' => $questions,
                'remaining_coins' => $userCoins - $actualCount,
            ]
        ]);
    }

    // ثبت پاسخ یک سوال
    public function submitAnswer(): never
    {
        $token = Request::bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
        }

        $tokenHash = hash('sha256', $token, true);
        $stmt = $this->pdo->prepare(
            'SELECT s.user_id FROM auth_sessions s 
             WHERE s.access_token_hash = ? AND s.revoked_at IS NULL 
             AND s.access_expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        $session = $stmt->fetch();

        if (!$session) {
            throw new ApiException(401, 'unauthorized', 'Invalid or expired token.');
        }

        $userId = (int)$session['user_id'];
        $body = Request::json(16384);
        $attemptId = (int)($body['attempt_id'] ?? 0);
        $questionId = (int)($body['question_id'] ?? 0);
        $selectedOption = $body['selected_option'] ?? null;

        if (!$attemptId || !$questionId || !$selectedOption) {
            throw new ApiException(422, 'invalid_input', 'Missing required fields.');
        }

        // بررسی مالکیت attempt
        $stmt = $this->pdo->prepare(
            'SELECT user_id, status FROM examattempts WHERE attempt_id = ?'
        );
        $stmt->execute([$attemptId]);
        $attempt = $stmt->fetch();

        if (!$attempt || (int)$attempt['user_id'] !== $userId) {
            throw new ApiException(403, 'forbidden', 'Access denied.');
        }

        if ($attempt['status'] !== 'in_progress') {
            throw new ApiException(400, 'exam_finished', 'This exam is already finished.');
        }

        // بررسی صحیح بودن پاسخ
        $stmt = $this->pdo->prepare(
            'SELECT correct_answer FROM questions WHERE question_id = ?'
        );
        $stmt->execute([$questionId]);
        $question = $stmt->fetch();

        if (!$question) {
            throw new ApiException(404, 'question_not_found', 'Question not found.');
        }

        $isCorrect = ($question['correct_answer'] === $selectedOption) ? 1 : 0;

        // ذخیره پاسخ
        $stmt = $this->pdo->prepare(
            'INSERT INTO examanswers (attempt_id, question_id, selected_option, is_correct) 
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE selected_option = VALUES(selected_option), is_correct = VALUES(is_correct)'
        );
        $stmt->execute([$attemptId, $questionId, $selectedOption, $isCorrect]);

        Response::json([
            'ok' => true,
            'message' => 'Answer submitted.',
            'data' => [
                'is_correct' => (bool)$isCorrect,
            ]
        ]);
    }

    // پایان آزمون
    public function finish(): never
    {
        $token = Request::bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
        }

        $tokenHash = hash('sha256', $token, true);
        $stmt = $this->pdo->prepare(
            'SELECT s.user_id FROM auth_sessions s 
             WHERE s.access_token_hash = ? AND s.revoked_at IS NULL 
             AND s.access_expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        $session = $stmt->fetch();

        if (!$session) {
            throw new ApiException(401, 'unauthorized', 'Invalid or expired token.');
        }

        $userId = (int)$session['user_id'];
        $body = Request::json(16384);
        $attemptId = (int)($body['attempt_id'] ?? 0);

        if (!$attemptId) {
            throw new ApiException(422, 'invalid_input', 'Missing attempt_id.');
        }

        // بررسی مالکیت
        $stmt = $this->pdo->prepare(
            'SELECT user_id, total_questions, started_at, status FROM examattempts WHERE attempt_id = ?'
        );
        $stmt->execute([$attemptId]);
        $attempt = $stmt->fetch();

        if (!$attempt || (int)$attempt['user_id'] !== $userId) {
            throw new ApiException(403, 'forbidden', 'Access denied.');
        }

        if ($attempt['status'] !== 'in_progress') {
            throw new ApiException(400, 'exam_finished', 'This exam is already finished.');
        }

        // محاسبه نمره
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) as total, SUM(is_correct) as correct 
             FROM examanswers 
             WHERE attempt_id = ?'
        );
        $stmt->execute([$attemptId]);
        $result = $stmt->fetch();

        $totalAnswered = (int)$result['total'];
        $correctCount = (int)$result['correct'];
        $score = $totalAnswered > 0 ? ($correctCount / $totalAnswered) * 100 : 0;

        // محاسبه مدت زمان
        $startedAt = strtotime($attempt['started_at']);
        $durationSeconds = time() - $startedAt;

        // به‌روزرسانی attempt
        $stmt = $this->pdo->prepare(
            'UPDATE examattempts 
             SET correct_count = ?, score = ?, duration_seconds = ?, finished_at = UTC_TIMESTAMP(), status = "completed" 
             WHERE attempt_id = ?'
        );
        $stmt->execute([$correctCount, $score, $durationSeconds, $attemptId]);

        Response::json([
            'ok' => true,
            'data' => [
                'attempt_id' => $attemptId,
                'total_questions' => (int)$attempt['total_questions'],
                'correct_count' => $correctCount,
                'score' => round($score, 2),
                'duration_seconds' => $durationSeconds,
            ]
        ]);
    }

    // تاریخچه آزمون‌ها
    public function history(): never
    {
        $token = Request::bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
        }

        $tokenHash = hash('sha256', $token, true);
        $stmt = $this->pdo->prepare(
            'SELECT s.user_id FROM auth_sessions s 
             WHERE s.access_token_hash = ? AND s.revoked_at IS NULL 
             AND s.access_expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        $session = $stmt->fetch();

        if (!$session) {
            throw new ApiException(401, 'unauthorized', 'Invalid or expired token.');
        }

        $userId = (int)$session['user_id'];

        $stmt = $this->pdo->prepare(
            'SELECT ea.attempt_id, ea.book_id, b.title as book_title, 
                    ea.total_questions, ea.correct_count, ea.score, 
                    ea.duration_seconds, ea.started_at, ea.finished_at, ea.status
             FROM examattempts ea
             JOIN books b ON ea.book_id = b.book_id
             WHERE ea.user_id = ? AND ea.status = "completed"
             ORDER BY ea.finished_at DESC'
        );
        $stmt->execute([$userId]);
        $attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::json([
            'ok' => true,
            'data' => $attempts,
        ]);
    }

       // جزئیات یک آزمون (نمایش سوالات و پاسخ‌ها)
    public function details(): never
    {
        $token = Request::bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
        }

        $tokenHash = hash('sha256', $token, true);
        $stmt = $this->pdo->prepare(
            'SELECT s.user_id FROM auth_sessions s 
             WHERE s.access_token_hash = ? AND s.revoked_at IS NULL 
             AND s.access_expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        $session = $stmt->fetch();

        if (!$session) {
            throw new ApiException(401, 'unauthorized', 'Invalid or expired token.');
        }

        $userId = (int)$session['user_id'];

        // دریافت attempt_id از query parameter
        $attemptId = (int)($_GET['attempt_id'] ?? 0);

        if (!$attemptId) {
            throw new ApiException(422, 'invalid_input', 'Missing attempt_id.');
        }

        // بررسی مالکیت (نام جدول lowercase)
        $stmt = $this->pdo->prepare(
            'SELECT * FROM examattempts WHERE attempt_id = ? AND user_id = ?'
        );
        $stmt->execute([$attemptId, $userId]);
        $attempt = $stmt->fetch();

        if (!$attempt) {
            throw new ApiException(404, 'attempt_not_found', 'Exam attempt not found.');
        }

        // دریافت سوالات با پاسخ کاربر (نام جداول lowercase)
               // دریافت سوالات با پاسخ کاربر (نام جداول lowercase)
        $stmt = $this->pdo->prepare(
            'SELECT ea.question_id, q.question, q.options, q.correct_answer, q.reference, 
                    ea.selected_option, ea.is_correct
             FROM examanswers ea
             JOIN questions q ON ea.question_id = q.question_id
             WHERE ea.attempt_id = ?
             ORDER BY q.question_id'
        );
        $stmt->execute([$attemptId]);
        $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::json([
            'ok' => true,
            'data' => [
                'attempt' => $attempt,
                'questions' => $questions,
            ]
        ]);
    }
}