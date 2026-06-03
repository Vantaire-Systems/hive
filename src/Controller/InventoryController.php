<?php
declare(strict_types=1);
namespace Hive\POS\Controller;
use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class InventoryController
{
    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }

    public function adjust(Request $request, Response $response): Response
    {
        $b = $request->getParsedBody();
        $cid = $request->getAttribute('company_id');
        $uid = $request->getAttribute('user_id');
        $productId = $b['product_id'] ?? '';
        $change = (float)($b['quantity_change'] ?? 0);
        $reason = $b['reason'] ?? 'Manual adjustment';
        if (!$productId || !$change) return $this->json($response, ['error' => 'product_id and quantity_change required'], 400);

        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $product = Database::fetch('SELECT quantity_on_hand FROM product WHERE id = :id AND company_id = :cid FOR UPDATE', ['id' => $productId, 'cid' => $cid]);
            if (!$product) throw new \Exception('Product not found');
            $before = (float)$product['quantity_on_hand'];
            $after = $before + $change;
            if ($after < 0) throw new \Exception('Cannot have negative inventory');
            Database::query('UPDATE product SET quantity_on_hand = :after WHERE id = :id', ['after' => $after, 'id' => $productId]);
            Database::insert('inventory_log', [
                'company_id' => $cid, 'product_id' => $productId, 'user_id' => $uid,
                'type' => 'adjust', 'quantity_before' => $before, 'quantity_change' => $change,
                'quantity_after' => $after, 'reason' => $reason,
            ]);
            Database::insert('audit_log', [
                'company_id' => $cid, 'user_id' => $uid, 'action' => 'inventory_adjust',
                'entity_type' => 'product', 'entity_id' => $productId,
                'details' => json_encode(['change' => $change, 'after' => $after]),
            ]);
            $db->commit();
            return $this->json($response, ['message' => 'Inventory adjusted', 'quantity_after' => $after]);
        } catch (\Exception $e) {
            $db->rollBack();
            return $this->json($response, ['error' => $e->getMessage()], 400);
        }
    }

    public function logs(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $productId = $request->getQueryParams()['product_id'] ?? '';
        $sql = 'SELECT il.*, p.name as product_name, u.display_name as user_name FROM inventory_log il JOIN product p ON p.id = il.product_id LEFT JOIN "user" u ON u.id = il.user_id WHERE il.company_id = :cid';
        $params = ['cid' => $cid];
        if ($productId) {
            $sql .= ' AND il.product_id = :pid';
            $params['pid'] = $productId;
        }
        $sql .= ' ORDER BY il.created_at DESC LIMIT 100';
        return $this->json($response, ['logs' => Database::fetchAll($sql, $params)]);
    }

    public function lowStock(Request $request, Response $response): Response
    {
        $products = Database::fetchAll(
            'SELECT id, name, quantity_on_hand, quantity_threshold FROM product WHERE company_id = :cid AND is_active = true AND quantity_on_hand <= quantity_threshold ORDER BY quantity_on_hand ASC',
            ['cid' => $request->getAttribute('company_id')]
        );
        return $this->json($response, ['products' => $products]);
    }
}
