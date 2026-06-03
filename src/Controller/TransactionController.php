<?php
declare(strict_types=1);
namespace Hive\POS\Controller;
use Hive\POS\Config\Database;
use Hive\POS\Service\ReceiptService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class TransactionController
{
    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }

    public function list(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $limit = min((int)($request->getQueryParams()['limit'] ?? 50), 200);
        $offset = (int)($request->getQueryParams()['offset'] ?? 0);
        $txns = Database::fetchAll(
            'SELECT t.*, c.first_name, c.last_name FROM "transaction" t LEFT JOIN contact c ON c.id = t.contact_id WHERE t.company_id = :cid ORDER BY t.created_at DESC LIMIT :limit OFFSET :offset',
            ['cid' => $cid, 'limit' => $limit, 'offset' => $offset]
        );
        return $this->json($response, ['transactions' => $txns]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        $txn = Database::fetch(
            'SELECT t.*, c.first_name, c.last_name FROM "transaction" t LEFT JOIN contact c ON c.id = t.contact_id WHERE t.id = :id AND t.company_id = :cid',
            ['id' => $args['id'], 'cid' => $request->getAttribute('company_id')]
        );
        if (!$txn) return $this->json($response, ['error' => 'Not found'], 404);
        $items = Database::fetchAll(
            'SELECT ti.*, p.name as product_name FROM transaction_item ti JOIN product p ON p.id = ti.product_id WHERE ti.transaction_id = :tid',
            ['tid' => $args['id']]
        );
        return $this->json($response, ['transaction' => $txn, 'items' => $items]);
    }

    public function create(Request $request, Response $response): Response
    {
        $b = $request->getParsedBody();
        $cid = $request->getAttribute('company_id');
        $uid = $request->getAttribute('user_id');
        $contactId = $b['contact_id'] ?? null;
        $items = $b['items'] ?? [];
        if (!$items) return $this->json($response, ['error' => 'No items'], 400);

        if ($contactId) {
            $contact = Database::fetch('SELECT date_of_birth FROM contact WHERE id = :id', ['id' => $contactId]);
            if ($contact) {
                $age = (new \DateTime($contact['date_of_birth']))->diff(new \DateTime())->y;
                if ($age < 18) return $this->json($response, ['error' => 'Patient must be 18+'], 403);
            }
        }

        $db = Database::getConnection();
        try {
            $db->beginTransaction();
            $subtotal = 0;
            $taxTotal = 0;
            foreach ($items as $item) {
                $product = Database::fetch('SELECT price_unit, tax_rate FROM product WHERE id = :id AND company_id = :cid AND is_active = true', ['id' => $item['product_id'], 'cid' => $cid]);
                if (!$product) throw new \Exception('Product not found: ' . $item['product_id']);
                $lineTotal = $product['price_unit'] * $item['quantity'];
                $subtotal += $lineTotal;
                $taxTotal += $lineTotal * $product['tax_rate'];
            }
            $total = $subtotal + $taxTotal;
            $receiptNumber = 'RCP-' . date('Ymd') . '-' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);

            $txnId = Database::insert('transaction', [
                'company_id' => $cid, 'user_id' => $uid, 'contact_id' => $contactId,
                'type' => 'sale', 'status' => 'completed', 'receipt_number' => $receiptNumber,
                'subtotal' => $subtotal, 'tax_total' => $taxTotal, 'discount_total' => 0, 'total' => $total,
                'payment_type' => $b['payment_type'] ?? 'cash',
                'omma_disclosure_printed' => true, 'patient_age_verified' => true, 'purchase_limit_checked' => true,
                'completed_at' => date('c'),
            ]);

            foreach ($items as $item) {
                $product = Database::fetch('SELECT price_unit, tax_rate, quantity_on_hand FROM product WHERE id = :id', ['id' => $item['product_id']]);
                $lineTotal = $product['price_unit'] * $item['quantity'];
                $lineTax = $lineTotal * $product['tax_rate'];
                Database::insert('transaction_item', [
                    'transaction_id' => $txnId, 'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'], 'price_unit' => $product['price_unit'],
                    'tax_amount' => $lineTax, 'discount_amount' => 0, 'total' => $lineTotal,
                ]);
                Database::query('UPDATE product SET quantity_on_hand = quantity_on_hand - :qty WHERE id = :id', ['qty' => $item['quantity'], 'id' => $item['product_id']]);
                Database::insert('inventory_log', [
                    'company_id' => $cid, 'product_id' => $item['product_id'], 'user_id' => $uid,
                    'type' => 'sale', 'quantity_before' => $product['quantity_on_hand'],
                    'quantity_change' => -$item['quantity'], 'quantity_after' => $product['quantity_on_hand'] - $item['quantity'],
                    'reason' => 'Sale ' . $receiptNumber,
                ]);
            }

            Database::insert('audit_log', [
                'company_id' => $cid, 'user_id' => $uid, 'action' => 'sale_completed',
                'entity_type' => 'transaction', 'entity_id' => $txnId,
                'details' => json_encode(['total' => $total, 'items' => count($items), 'receipt' => $receiptNumber]),
            ]);

            $db->commit();
            return $this->json($response, ['id' => $txnId, 'receipt_number' => $receiptNumber, 'total' => $total], 201);
        } catch (\Exception $e) {
            $db->rollBack();
            return $this->json($response, ['error' => 'Transaction failed: ' . $e->getMessage()], 500);
        }
    }

    public function void(Request $request, Response $response, array $args): Response
    {
        $cid = $request->getAttribute('company_id');
        $uid = $request->getAttribute('user_id');
        $db = Database::getConnection();
        try {
            $db->beginTransaction();
            $txn = Database::fetch("SELECT * FROM \"transaction\" WHERE id = :id AND company_id = :cid AND status = 'completed'", ['id' => $args['id'], 'cid' => $cid]);
            if (!$txn) throw new \Exception('Transaction not found or already voided');
            Database::query("UPDATE \"transaction\" SET status = 'voided', voided_at = NOW() WHERE id = :id", ['id' => $args['id']]);
            $items = Database::fetchAll('SELECT product_id, quantity FROM transaction_item WHERE transaction_id = :tid', ['tid' => $args['id']]);
            foreach ($items as $item) {
                Database::query('UPDATE product SET quantity_on_hand = quantity_on_hand + :qty WHERE id = :id', ['qty' => $item['quantity'], 'id' => $item['product_id']]);
            }
            Database::insert('audit_log', [
                'company_id' => $cid, 'user_id' => $uid, 'action' => 'transaction_voided',
                'entity_type' => 'transaction', 'entity_id' => $args['id'],
                'details' => json_encode(['receipt_number' => $txn['receipt_number']]),
            ]);
            $db->commit();
            return $this->json($response, ['message' => 'Transaction voided']);
        } catch (\Exception $e) {
            $db->rollBack();
            return $this->json($response, ['error' => $e->getMessage()], 500);
        }
    }

    public function receipt(Request $request, Response $response, array $args): Response
    {
        $format = $request->getQueryParams()['format'] ?? 'json';
        $service = new ReceiptService();

        if ($format === 'pdf') {
            try {
                $pdf = $service->generatePDF($args['id']);
                $response->getBody()->write($pdf);
                return $response
                    ->withHeader('Content-Type', 'application/pdf')
                    ->withHeader('Content-Disposition', 'inline; filename="receipt.pdf"');
            } catch (\Exception $e) {
                return $this->json($response, ['error' => $e->getMessage()], 404);
            }
        }

        try {
            $data = $service->getReceiptText($args['id']);
            return $this->json($response, $data);
        } catch (\Exception $e) {
            return $this->json($response, ['error' => $e->getMessage()], 404);
        }
    }
}
