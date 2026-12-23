<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Support\Response;
use PDO;

final class PackageController
{
    public function __construct(private PDO $pdo) {}

    public function getCoinPackages(): never
    {
        // فقط بسته‌های فعال را به ترتیب sort_order برمی‌گردانیم
        $stmt = $this->pdo->prepare(
            'SELECT product_id, coins, bonus, price_toman, badge, description 
             FROM coin_packages 
             WHERE is_active = 1 
             ORDER BY sort_order ASC'
        );
        $stmt->execute();
        $packages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::json([
            'ok' => true,
            'data' => $packages
        ]);
    }
}