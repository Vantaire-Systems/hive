<?php
declare(strict_types=1);

namespace Hive\POS\Controller;

use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ProductController
{
    public function list(Request $request, Response $response): Response
    {
        $companyId = $request->getAttribute('company_id');
        $params = ['company_id' => $companyId];
        $sql = 'SELECT p.*, pt.name as type_name FROM product p
                LEFT JOIN product_type pt ON pt.id = p.product_type_id
                WHERE p.company_id = :company_id AND p.is_active = true';

        if ($request->getQueryParams()['type'] ?? false) {
            $sql .= ' AND p.product_type_id = :type';
            $params['type'] = $request->getQueryParams()['type'];
        }

        if ($request->getQueryParams()['search'] ?? false) {
            $sql .= ' AND (p.name ILIKE :search OR p.sku ILIKE :search)';
            $params['search'] = '%' . $request->getQueryParams()['search'] . '%';
        }

        $sql .= ' ORDER BY p.name LIMIT 100';
        $products = Database::fetchAll($sql, $params);

        return $this->json($response, ['products' => $products]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        $product = Database::fetch(
            'SELECT * FROM product WHERE id = :id AND company_id = :cid',
            ['id' => $args['id'], 'cid' => $request->getAttribute('company_id')]
        );
        if (!$product) return $this->json($response, ['error' => 'Not found'], 404);
        return $this->json($response, ['product' => $product]);
    }

    public function create(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $companyId = $request->getAttribute('company_id');
        $data = [
            'company_id' => $companyId,
            'name' => $body['name'] ?? '',
            'description' => $body['description'] ?? '',
            'sku' => $body['sku'] ?? null,
            'barcode' => $body['barcode'] ?? null,
            'product_type_id' => $body['product_type_id'] ?? null,
            'thc_percent' => $body['thc_percent'] ?? null,
            'cbd_percent' => $body['cbd_percent'] ?? null,
            'weight_grams' => $body['weight_grams'] ?? null,
            'price_unit' => $body['price_unit'] ?? 0,
            'price_gram' => $body['price_gram'] ?? null,
            'tax_rate' => $body['tax_rate'] ?? 0,
            'quantity_on_hand' => $body['quantity_on_hand'] ?? 0,
            'quantity_threshold' => $body['quantity_threshold'] ?? 5,
            'is_visible' => $body['is_visible'] ?? true,
        ];
        if (empty($body['terpene_profile'])) {
            $data['terpene_profile'] = '{}';
        } else {
            $data['terpene_profile'] = json_encode($body['terpene_profile']);
        }
        $id = Database::insert('product', $data);
        return $this->json($response, ['id' => $id, 'message' => 'Product created'], 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        $id = $args['id'];
        $companyId = $request->getAttribute('company_id');
        $fields = []; $params = ['id' => $id, 'cid' => $companyId];
        foreach (['name','description','sku','barcode','price_unit','price_gram','thc_percent','cbd_percent','weight_grams','is_visible'] as $f) {
            if (isset($body[$f])) { $fields[] = "$f = :$f"; $params[$f] = $body[$f]; }
        }
        if (!$fields) return $this->json($response, ['error' => 'No fields to update'], 400);
        Database::query('UPDATE product SET ' . implode(', ', $fields) . ' WHERE id = :id AND company_id = :cid', $params);
        return $this->json($response, ['message' => 'Product updated']);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        Database::query('UPDATE product SET is_active = false WHERE id = :id AND company_id = :cid',
            ['id' => $args['id'], 'cid' => $request->getAttribute('company_id')]);
        return $this->json($response, ['message' => 'Product deleted']);
    }

    public function lowStock(Request $request, Response $response): Response
    {
        $products = Database::fetchAll(
            'SELECT id, name, quantity_on_hand, quantity_threshold FROM product
             WHERE company_id = :cid AND is_active = true AND quantity_on_hand <= quantity_threshold
             ORDER BY quantity_on_hand ASC',
            ['cid' => $request->getAttribute('company_id')]
        );
        return $this->json($response, ['products' => $products]);
    }

    private function json(Response $response, $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
