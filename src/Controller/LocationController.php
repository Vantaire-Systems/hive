<?php
declare(strict_types=1);

namespace Hive\POS\Controller;

use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class LocationController
{
    // ── LIST LOCATIONS ──
    public function list(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $locations = Database::fetchAll(
            'SELECT l.*, 
                    (SELECT COUNT(*) FROM "transaction" t WHERE t.location_id = l.id AND t.status = \'completed\') as transaction_count,
                    (SELECT COUNT(*) FROM product p WHERE p.location_id = l.id AND p.is_active = true) as product_count
             FROM location l
             WHERE l.company_id = :cid AND l.is_active = true
             ORDER BY l.is_primary DESC, l.name',
            ['cid' => $cid]
        );
        return $this->json($response, ['locations' => $locations]);
    }

    // ── CREATE LOCATION ──
    public function create(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();

        if (empty($body['name'])) {
            return $this->json($response, ['error' => 'Location name required'], 400);
        }

        $locationId = Database::getConnection()->prepare(
            'INSERT INTO "location" (company_id, name, city, state) VALUES (:cid, :name, :city, :state) RETURNING id'
        );
        $locationId->execute([
            'cid' => $cid, 'name' => trim($body['name']),
            'city' => trim($body['city'] ?? ''), 'state' => trim($body['state'] ?? 'OK'),
        ]);
        $locationId = $locationId->fetchColumn();

        return $this->json($response, ['id' => $locationId, 'message' => 'Location created'], 201);
    }

    // ── INVENTORY TRANSFER ──
    public function transfer(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $uid = $request->getAttribute('user_id');
        $body = $request->getParsedBody();

        $fromLocation = $body['from_location_id'] ?? '';
        $toLocation = $body['to_location_id'] ?? '';
        $productId = $body['product_id'] ?? '';
        $quantity = (float)($body['quantity'] ?? 0);

        if (!$fromLocation || !$toLocation || !$productId || $quantity <= 0) {
            return $this->json($response, ['error' => 'From location, to location, product, and quantity required'], 400);
        }

        // Check stock at source
                $product = Database::fetch(
                    'SELECT quantity_on_hand, name FROM product WHERE id = :id AND company_id = :cid',
                    ['id' => $productId, 'cid' => $cid]
                );
        if (!$product) {
            return $this->json($response, ['error' => 'Product not found'], 404);
        }
        if ($product['quantity_on_hand'] < $quantity) {
            return $this->json($response, ['error' => 'Insufficient stock. Available: ' . $product['quantity_on_hand']], 400);
        }

        $db = Database::getConnection();
        try {
            $db->beginTransaction();

            // Create transfer record
            $transferId = Database::insert('inventory_transfer', [
                'company_id' => $cid,
                'from_location_id' => $fromLocation,
                'to_location_id' => $toLocation,
                'product_id' => $productId,
                'quantity' => $quantity,
                'status' => 'completed',
                'requested_by' => $uid,
                'approved_by' => $uid,
                'completed_at' => date('c'),
                'notes' => $body['notes'] ?? '',
            ]);

            // Deduct from source
            Database::query(
                'UPDATE product SET quantity_on_hand = quantity_on_hand - :qty WHERE id = :id',
                ['qty' => $quantity, 'id' => $productId]
            );

            // Add to destination (create product entry if doesn't exist)
                        $destProduct = Database::fetch(
                            'SELECT id, quantity_on_hand FROM product WHERE name = :name AND company_id = :cid AND location_id = :loc',
                            ['name' => $product['name'], 'cid' => $cid, 'loc' => $toLocation]
                        );

                        if ($destProduct) {
                            Database::query(
                                'UPDATE product SET quantity_on_hand = quantity_on_hand + :qty WHERE id = :id',
                                ['qty' => $quantity, 'id' => $destProduct['id']]
                            );
                        } else {
                            // Get full product details
                            $fullProduct = Database::fetch(
                                'SELECT product_type_id, sku, price_unit, tax_rate, quantity_threshold, is_visible FROM product WHERE id = :id',
                                ['id' => $productId]
                            );
                            $newId = Database::insert('product', [
                                'company_id' => $cid,
                                'location_id' => $toLocation,
                                'product_type_id' => $fullProduct['product_type_id'] ?? null,
                                'name' => $product['name'],
                                'sku' => $fullProduct['sku'],
                                'price_unit' => $fullProduct['price_unit'],
                                'tax_rate' => $fullProduct['tax_rate'],
                                'quantity_on_hand' => $quantity,
                                'quantity_threshold' => $fullProduct['quantity_threshold'],
                                'is_active' => true,
                                'is_visible' => $fullProduct['is_visible'] ?? true,
                            ]);
                        }

            // Audit log
            Database::insert('audit_log', [
                'company_id' => $cid,
                'user_id' => $uid,
                'action' => 'inventory_transfer',
                'entity_type' => 'inventory_transfer',
                'entity_id' => $transferId,
                'details' => json_encode(['product' => $product['name'], 'quantity' => $quantity, 'from' => $fromLocation, 'to' => $toLocation]),
            ]);

            $db->commit();
            return $this->json($response, ['id' => $transferId, 'message' => 'Transfer completed'], 201);
        } catch (\Exception $e) {
            $db->rollBack();
            return $this->json($response, ['error' => 'Transfer failed: ' . $e->getMessage()], 500);
        }
    }

    // ── LOCATION-SPECIFIC DASHBOARD ──
    public function locationDashboard(Request $request, Response $response, array $args): Response
    {
        $cid = $request->getAttribute('company_id');
        $locationId = $args['id'];

        $sales = Database::fetch(
            "SELECT COUNT(*) as transactions, COALESCE(SUM(total), 0) as revenue
             FROM \"transaction\" WHERE company_id = :cid AND location_id = :lid AND status = 'completed'
             AND DATE(created_at) = CURRENT_DATE",
            ['cid' => $cid, 'lid' => $locationId]
        );

        $topProducts = Database::fetchAll(
            "SELECT p.name, SUM(ti.quantity) as qty_sold, SUM(ti.total) as revenue
             FROM transaction_item ti
             JOIN product p ON p.id = ti.product_id
             JOIN \"transaction\" t ON t.id = ti.transaction_id
             WHERE t.company_id = :cid AND t.location_id = :lid AND t.status = 'completed'
             AND DATE(t.created_at) >= CURRENT_DATE - INTERVAL '7 days'
             GROUP BY p.name ORDER BY revenue DESC LIMIT 5",
            ['cid' => $cid, 'lid' => $locationId]
        );

        $transfers = Database::fetchAll(
            "SELECT it.*, p.name as product_name,
                    fl.name as from_location, tl.name as to_location
             FROM inventory_transfer it
             JOIN product p ON p.id = it.product_id
             JOIN location fl ON fl.id = it.from_location_id
             JOIN location tl ON tl.id = it.to_location_id
             WHERE it.company_id = :cid AND (it.from_location_id = :lid OR it.to_location_id = :lid)
             ORDER BY it.created_at DESC LIMIT 20",
            ['cid' => $cid, 'lid' => $locationId]
        );

        return $this->json($response, [
            'sales' => $sales,
            'top_products' => $topProducts,
            'recent_transfers' => $transfers,
        ]);
    }

    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }
}
