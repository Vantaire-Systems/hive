<?php
declare(strict_types=1);

namespace Hive\POS\Controller;

use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class CatalogController
{
    // ── PUBLIC PRODUCT CATALOG (no auth required) ──
    public function publicCatalog(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $companyId = $params['company'] ?? '';
        $category = $params['category'] ?? '';
        $search = $params['search'] ?? '';
        $locationId = $params['location'] ?? '';

        if (!$companyId) {
            return $this->json($response, ['error' => 'Company ID required'], 400);
        }

        // Verify company exists and is active
        $company = Database::fetch(
            'SELECT id, name, license_number, city, state FROM company WHERE id = :id AND is_active = true',
            ['id' => $companyId]
        );

        if (!$company) {
            return $this->json($response, ['error' => 'Store not found'], 404);
        }

        // Build product query
        $sql = 'SELECT p.id, p.name, p.description, p.sku, p.price_unit, p.thc_percent, p.cbd_percent,
                       p.weight_grams, p.quantity_on_hand, p.image_url, p.terpene_profile,
                       pt.name as category_name, pt.sort_order
                FROM product p
                LEFT JOIN product_type pt ON pt.id = p.product_type_id
                WHERE p.company_id = :cid AND p.is_active = true AND p.is_visible = true';
        $sqlParams = ['cid' => $companyId];

        if ($category) {
            $sql .= ' AND pt.name ILIKE :cat';
            $sqlParams['cat'] = '%' . $category . '%';
        }

        if ($search) {
            $sql .= ' AND (p.name ILIKE :search OR p.description ILIKE :search)';
            $sqlParams['search'] = '%' . $search . '%';
        }

        if ($locationId) {
            $sql .= ' AND (p.location_id = :loc OR p.location_id IS NULL)';
            $sqlParams['loc'] = $locationId;
        }

        $sql .= ' ORDER BY pt.sort_order NULLS LAST, p.name LIMIT 200';

        $products = Database::fetchAll($sql, $sqlParams);

        // Get categories
        $categories = Database::fetchAll(
            'SELECT DISTINCT pt.name, pt.id, pt.sort_order
             FROM product_type pt
             JOIN product p ON p.product_type_id = pt.id
             WHERE p.company_id = :cid AND p.is_active = true AND p.is_visible = true
             ORDER BY pt.sort_order',
            ['cid' => $companyId]
        );

        // Get locations
        $locations = Database::fetchAll(
            'SELECT id, name, address_line1, city, state, zip, phone
             FROM location
             WHERE company_id = :cid AND is_active = true
             ORDER BY is_primary DESC, name',
            ['cid' => $companyId]
        );

        return $this->json($response, [
            'store' => [
                'id' => $company['id'],
                'name' => $company['name'],
                'license' => $company['license_number'],
                'city' => $company['city'],
                'state' => $company['state'],
            ],
            'categories' => $categories,
            'locations' => $locations,
            'products' => $products,
            'disclaimer' => 'OMMA patients 18+ only. Valid patient card required.',
        ]);
    }

    // ── GET SINGLE PRODUCT (public) ──
    public function publicProduct(Request $request, Response $response, array $args): Response
    {
        $product = Database::fetch(
            'SELECT p.*, pt.name as category_name, c.name as company_name
             FROM product p
             LEFT JOIN product_type pt ON pt.id = p.product_type_id
             JOIN company c ON c.id = p.company_id
             WHERE p.id = :id AND p.is_active = true AND p.is_visible = true AND c.is_active = true',
            ['id' => $args['id']]
        );

        if (!$product) {
            return $this->json($response, ['error' => 'Product not found'], 404);
        }

        return $this->json($response, ['product' => $product]);
    }

    // ── UPDATE PRODUCT VISIBILITY (owner only) ──
    public function updateVisibility(Request $request, Response $response, array $args): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();

        Database::query(
            'UPDATE product SET is_visible = :visible WHERE id = :id AND company_id = :cid',
            ['visible' => $body['is_visible'] ?? true, 'id' => $args['id'], 'cid' => $cid]
        );

        return $this->json($response, ['message' => 'Product visibility updated']);
    }

    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }
}
