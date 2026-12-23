<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Support\ApiException;
use App\Support\Request;
use App\Support\Response;
use PDO;

final class BookController
{
    public function __construct(private PDO $pdo) {}

    public function getBooks(): never
    {
        // بررسی توکن برای اطمینان از احراز هویت کاربر
        $token = Request::bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'unauthorized', 'A valid access token is required.');
        }

        // دریافت تمام کتاب‌ها (می‌توان بعداً فیلترهای SQL را هم اضافه کرد)
        $stmt = $this->pdo->query("
            SELECT book_id, title, subject, grade, academic_track, language, publication_year, edition_number, pdf_url 
            FROM books 
            ORDER BY grade ASC, subject ASC
        ");
        
        $books = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::json([
            'ok' => true,
            'data' => $books
        ]);
    }
}