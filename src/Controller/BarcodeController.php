<?php
declare(strict_types=1);
namespace Hive\POS\Controller;

use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class BarcodeController
{
    public function lookup(Request $request, Response $response): Response
    {
        $code = $request->getQueryParams()['code'] ?? '';
        $companyId = $request->getAttribute('company_id');

        if (!$code) {
            return $this->json($response, ['error' => 'No barcode provided'], 400);
        }

        $product = Database::fetch(
            'SELECT id, name, sku, price_unit, quantity_on_hand, thc_percent, cbd_percent
             FROM product
             WHERE company_id = :cid AND (barcode = :code OR sku = :code) AND is_active = true',
            ['cid' => $companyId, 'code' => $code]
        );

        if (!$product) {
            return $this->json($response, ['error' => 'Product not found'], 404);
        }

        return $this->json($response, ['product' => $product]);
    }

    public function generate(Request $request, Response $response, array $args): Response
    {
        $product = Database::fetch(
            'SELECT id, name, sku, barcode FROM product WHERE id = :id AND company_id = :cid',
            ['id' => $args['id'], 'cid' => $request->getAttribute('company_id')]
        );

        if (!$product) {
            return $this->json($response, ['error' => 'Product not found'], 404);
        }

        // Generate EAN-13 barcode from product ID (simplified)
        $barcode = $product['barcode'] ?: $this->generateEAN13($product['id']);

        // Update product with generated barcode if not set
        if (!$product['barcode']) {
            Database::query('UPDATE product SET barcode = :bc WHERE id = :id', ['bc' => $barcode, 'id' => $args['id']]);
        }

        return $this->json($response, ['barcode' => $barcode, 'product' => $product['name']]);
    }

    private function generateEAN13(string $id): string
    {
        // Generate a valid EAN-13 from UUID hash
        $hash = md5($id);
        $digits = '';
        for ($i = 0; $i < 12; $i++) {
            $digits .= hexdec($hash[$i]) % 10;
        }
        // Calculate check digit
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += ($i % 2 === 0) ? (int)$digits[$i] : (int)$digits[$i] * 3;
        }
        $check = (10 - ($sum % 10)) % 10;
        return $digits . $check;
    }

    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }
}
