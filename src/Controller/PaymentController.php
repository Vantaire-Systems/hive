<?php
declare(strict_types=1);

namespace Hive\POS\Controller;

use Hive\POS\Config\Database;
use Hive\POS\Service\PaymentService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class PaymentController
{
    private PaymentService $payments;

    public function __construct()
    {
        $this->payments = new PaymentService();
    }

    // ── CREATE PAYMENT INTENT (for card payments) ──
    public function createIntent(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();
        $items = $body['items'] ?? [];

        if (!$items) {
            return $this->json($response, ['error' => 'No items'], 400);
        }

        // Calculate totals
        $subtotal = 0;
        foreach ($items as $item) {
            $product = Database::fetch('SELECT price_unit, tax_rate FROM product WHERE id = :id AND company_id = :cid', ['id' => $item['product_id'], 'cid' => $cid]);
            if (!$product) continue;
            $lineTotal = $product['price_unit'] * $item['quantity'];
            $subtotal += $lineTotal;
        }
        $taxTotal = $subtotal * 0.085; // Default tax rate
        $total = $subtotal + $taxTotal;

        // Get company info
        $company = Database::fetch('SELECT id, name, stripe_customer_id FROM company WHERE id = :id', ['id' => $cid]);
        if (!$company) {
            return $this->json($response, ['error' => 'Company not found'], 404);
        }

        // Create a pending transaction first
        $receiptNumber = 'RCP-' . date('Ymd') . '-' . str_pad(random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $txnId = Database::insert('"transaction"', [
            'company_id' => $cid,
            'user_id' => $request->getAttribute('user_id'),
            'contact_id' => $body['contact_id'] ?? null,
            'type' => 'sale',
            'status' => 'pending',
            'receipt_number' => $receiptNumber,
            'subtotal' => $subtotal,
            'tax_total' => $taxTotal,
            'discount_total' => 0,
            'total' => $total,
            'payment_type' => 'card',
        ]);

        try {
            $intent = $this->payments->createPaymentIntent(
                ['id' => $txnId, 'total' => $total, 'receipt_number' => $receiptNumber],
                $company
            );

            // Update transaction with payment intent ID
            Database::query('UPDATE "transaction" SET stripe_payment_id = :pid WHERE id = :id', ['pid' => $intent['payment_intent_id'], 'id' => $txnId]);

            return $this->json($response, [
                'client_secret' => $intent['client_secret'],
                'publishable_key' => $intent['publishable_key'],
                'transaction_id' => $txnId,
                'receipt_number' => $receiptNumber,
                'total' => $total,
            ]);
        } catch (\Exception $e) {
            // Mark transaction as failed
            Database::query('UPDATE "transaction" SET status = \'failed\' WHERE id = :id', ['id' => $txnId]);
            return $this->json($response, ['error' => $e->getMessage()], 500);
        }
    }

    // ── CONFIRM PAYMENT (after Stripe confirms) ──
    public function confirm(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $paymentIntentId = $body['payment_intent_id'] ?? '';

        if (!$paymentIntentId) {
            return $this->json($response, ['error' => 'Payment intent ID required'], 400);
        }

        try {
            $result = $this->payments->confirmPayment($paymentIntentId);

            if ($result['status'] === 'succeeded') {
                // Update transaction
                Database::query(
                    "UPDATE \"transaction\" SET status = 'completed', completed_at = NOW() WHERE stripe_payment_id = :pid",
                    ['pid' => $paymentIntentId]
                );

                // Get updated transaction
                $txn = Database::fetch(
                    'SELECT * FROM "transaction" WHERE stripe_payment_id = :pid',
                    ['pid' => $paymentIntentId]
                );

                return $this->json($response, [
                    'status' => 'succeeded',
                    'transaction' => $txn,
                ]);
            }

            return $this->json($response, ['status' => $result['status']]);
        } catch (\Exception $e) {
            return $this->json($response, ['error' => $e->getMessage()], 500);
        }
    }

    // ── REFUND ──
    public function refund(Request $request, Response $response, array $args): Response
    {
        $txn = Database::fetch('SELECT * FROM "transaction" WHERE id = :id', ['id' => $args['id']]);
        if (!$txn || !$txn['stripe_payment_id']) {
            return $this->json($response, ['error' => 'Transaction not found or not a card payment'], 404);
        }

        try {
            $result = $this->payments->refund($txn['stripe_payment_id']);
            Database::query('UPDATE "transaction" SET status = \'refunded\' WHERE id = :id', ['id' => $args['id']]);
            return $this->json($response, $result);
        } catch (\Exception $e) {
            return $this->json($response, ['error' => $e->getMessage()], 500);
        }
    }

    // ── PAYMENT RECONCILIATION REPORT ──
    public function reconciliation(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $params = $request->getQueryParams();
        $startDate = $params['start'] ?? date('Y-m-01');
        $endDate = $params['end'] ?? date('Y-m-t');

        $byType = Database::fetchAll(
            "SELECT payment_type, COUNT(*) as count, COALESCE(SUM(total), 0) as total
             FROM \"transaction\"
             WHERE company_id = :cid AND status = 'completed'
             AND DATE(created_at) BETWEEN :start AND :end
             GROUP BY payment_type
             ORDER BY total DESC",
            ['cid' => $cid, 'start' => $startDate, 'end' => $endDate]
        );

        $cardTotal = 0;
        $cashTotal = 0;
        foreach ($byType as $row) {
            if ($row['payment_type'] === 'card') $cardTotal = (float)$row['total'];
            if ($row['payment_type'] === 'cash') $cashTotal = (float)$row['total'];
        }

        // Estimate Stripe fees (2.9% + $0.30 per transaction)
        $cardCount = 0;
        foreach ($byType as $row) {
            if ($row['payment_type'] === 'card') $cardCount = (int)$row['count'];
        }
        $estimatedFees = ($cardTotal * 0.029) + ($cardCount * 0.30);
        $netRevenue = $cardTotal - $estimatedFees + $cashTotal;

        return $this->json($response, [
            'period' => ['start' => $startDate, 'end' => $endDate],
            'by_type' => $byType,
            'summary' => [
                'card_total' => $cardTotal,
                'cash_total' => $cashTotal,
                'estimated_stripe_fees' => round($estimatedFees, 2),
                'net_revenue' => round($netRevenue, 2),
                'card_transactions' => $cardCount,
            ],
        ]);
    }

    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }
}
