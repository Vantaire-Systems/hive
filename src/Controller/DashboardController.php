<?php
declare(strict_types=1);
namespace Hive\POS\Controller;
use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class DashboardController
{
    public function summary(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $today = date('Y-m-d');
        $monthStart = date('Y-m-01');

        $todaySales = Database::fetch(
            'SELECT COUNT(*) as count, COALESCE(SUM(total),0) as total FROM "transaction" WHERE company_id = :cid AND status = \'completed\' AND DATE(created_at) = :today',
            ['cid' => $cid, 'today' => $today]
        );
        $monthSales = Database::fetch(
            'SELECT COUNT(*) as count, COALESCE(SUM(total),0) as total FROM "transaction" WHERE company_id = :cid AND status = \'completed\' AND created_at >= :start',
            ['cid' => $cid, 'start' => $monthStart]
        );
        $lowStock = Database::fetch('SELECT COUNT(*) as count FROM product WHERE company_id = :cid AND is_active = true AND quantity_on_hand <= quantity_threshold', ['cid' => $cid]);
        $topProducts = Database::fetchAll(
            'SELECT p.name, SUM(ti.quantity) as qty_sold, SUM(ti.total) as revenue FROM transaction_item ti JOIN product p ON p.id = ti.product_id JOIN "transaction" t ON t.id = ti.transaction_id WHERE p.company_id = :cid AND t.status = \'completed\' AND t.created_at >= :start GROUP BY p.name ORDER BY revenue DESC LIMIT 10',
            ['cid' => $cid, 'start' => $monthStart]
        );
        $recentTxns = Database::fetchAll(
            'SELECT t.receipt_number, t.total, t.created_at, c.first_name, c.last_name FROM "transaction" t LEFT JOIN contact c ON c.id = t.contact_id WHERE t.company_id = :cid AND t.status = \'completed\' ORDER BY t.created_at DESC LIMIT 10',
            ['cid' => $cid]
        );

        $response->getBody()->write(json_encode([
            'today' => ['sales' => (int)$todaySales['count'], 'revenue' => (float)$todaySales['total']],
            'month' => ['sales' => (int)$monthSales['count'], 'revenue' => (float)$monthSales['total']],
            'low_stock_count' => (int)$lowStock['count'],
            'top_products' => $topProducts,
            'recent_transactions' => $recentTxns,
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
