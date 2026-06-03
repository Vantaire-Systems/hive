<?php
declare(strict_types=1);

namespace Hive\POS\Controller;

use Hive\POS\Config\Database;
use Hive\POS\Service\PaymentService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class SubscriptionController
{
    private PaymentService $payments;

    public function __construct()
    {
        $this->payments = new PaymentService();
    }

    // ── GET SUBSCRIPTION STATUS ──
    public function status(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');

        $company = Database::fetch(
            'SELECT id, name, tier, stripe_customer_id, stripe_subscription_id, subscription_status, subscription_period_start, subscription_period_end
             FROM company WHERE id = :id',
            ['id' => $cid]
        );

        if (!$company) {
            return $this->json($response, ['error' => 'Company not found'], 404);
        }

        $invoices = [];
        if ($company['stripe_customer_id']) {
            // Get recent invoices from database
            $invoices = Database::fetchAll(
                "SELECT * FROM subscription_invoice
                 WHERE company_id = :cid ORDER BY created_at DESC LIMIT 12",
                ['cid' => $cid]
            );
        }

        return $this->json($response, [
            'tier' => $company['tier'],
            'status' => $company['subscription_status'] ?? 'inactive',
            'period_start' => $company['subscription_period_start'],
            'period_end' => $company['subscription_period_end'],
            'payment_method_configured' => !empty($company['stripe_customer_id']),
            'invoices' => $invoices,
        ]);
    }

    // ── CREATE SUBSCRIPTION ──
    public function create(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();
        $tier = $body['tier'] ?? 'seed';
        $customerEmail = $body['email'] ?? '';

        if (!in_array($tier, ['seed', 'grove', 'hive'])) {
            return $this->json($response, ['error' => 'Invalid tier'], 400);
        }

        $company = Database::fetch('SELECT id, name, stripe_customer_id FROM company WHERE id = :id', ['id' => $cid]);
        if (!$company) {
            return $this->json($response, ['error' => 'Company not found'], 404);
        }

        try {
            $result = $this->payments->createSubscription($company, $tier, $customerEmail);

            // Update company with subscription info
            Database::query(
                'UPDATE company SET stripe_subscription_id = :sub_id, subscription_status = :status, tier = :tier WHERE id = :cid',
                ['sub_id' => $result['subscription_id'], 'status' => $result['status'], 'tier' => $tier, 'cid' => $cid]
            );

            return $this->json($response, [
                'subscription_id' => $result['subscription_id'],
                'client_secret' => $result['client_secret'],
                'status' => $result['status'],
                'message' => 'Subscription created. Complete payment to activate.',
            ]);
        } catch (\Exception $e) {
            return $this->json($response, ['error' => $e->getMessage()], 500);
        }
    }

    // ── CANCEL SUBSCRIPTION ──
    public function cancel(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $company = Database::fetch('SELECT stripe_subscription_id FROM company WHERE id = :id', ['id' => $cid]);

        if (!$company || !$company['stripe_subscription_id']) {
            return $this->json($response, ['error' => 'No active subscription'], 404);
        }

        try {
            $result = $this->payments->cancelSubscription($company['stripe_subscription_id']);
            Database::query('UPDATE company SET subscription_status = :status WHERE id = :cid', ['status' => 'cancelled', 'cid' => $cid]);

            return $this->json($response, ['message' => 'Subscription cancelled', 'status' => $result['status']]);
        } catch (\Exception $e) {
            return $this->json($response, ['error' => $e->getMessage()], 500);
        }
    }

    // ── UPDATE PAYMENT METHOD ──
    public function updatePaymentMethod(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();
        $paymentMethodId = $body['payment_method_id'] ?? '';

        if (!$paymentMethodId) {
            return $this->json($response, ['error' => 'Payment method ID required'], 400);
        }

        $company = Database::fetch('SELECT stripe_customer_id FROM company WHERE id = :id', ['id' => $cid]);
        if (!$company || !$company['stripe_customer_id']) {
            return $this->json($response, ['error' => 'No Stripe customer. Create a subscription first.'], 400);
        }

        try {
            // Attach payment method to customer
            $this->stripeRequest('payment_methods/' . $paymentMethodId, 'POST', [
                'customer' => $company['stripe_customer_id'],
            ]);

            // Set as default
            $this->stripeRequest('customers/' . $company['stripe_customer_id'], 'POST', [
                'invoice_settings' => ['default_payment_method' => $paymentMethodId],
            ]);

            return $this->json($response, ['message' => 'Payment method updated']);
        } catch (\Exception $e) {
            return $this->json($response, ['error' => $e->getMessage()], 500);
        }
    }

    // ── STRIPE WEBHOOK ──
    public function webhook(Request $request, Response $response): Response
    {
        $payload = $request->getParsedBody();
        $type = $payload['type'] ?? '';

        switch ($type) {
            case 'invoice.payment_succeeded':
                $this->handleInvoicePayment($payload['data']['object']);
                break;
            case 'invoice.payment_failed':
                $this->handleInvoiceFailed($payload['data']['object']);
                break;
            case 'customer.subscription.updated':
                $this->handleSubscriptionUpdated($payload['data']['object']);
                break;
            case 'customer.subscription.deleted':
                $this->handleSubscriptionDeleted($payload['data']['object']);
                break;
        }

        return $this->json($response, ['status' => 'ok']);
    }

    private function handleInvoicePayment(array $invoice): void
    {
        $customerId = $invoice['customer'] ?? '';
        $company = Database::fetch('SELECT id FROM company WHERE stripe_customer_id = :cid', ['cid' => $customerId]);
        if (!$company) return;

        Database::insert('subscription_invoice', [
            'company_id' => $company['id'],
            'stripe_invoice_id' => $invoice['id'],
            'amount' => ($invoice['amount_paid'] ?? 0) / 100,
            'status' => 'paid',
            'period_start' => date('c', $invoice['period_start'] ?? time()),
            'period_end' => date('c', $invoice['period_end'] ?? time()),
        ]);
    }

    private function handleInvoiceFailed(array $invoice): void
    {
        $customerId = $invoice['customer'] ?? '';
        $company = Database::fetch('SELECT id FROM company WHERE stripe_customer_id = :cid', ['cid' => $customerId]);
        if (!$company) return;

        Database::insert('subscription_invoice', [
            'company_id' => $company['id'],
            'stripe_invoice_id' => $invoice['id'],
            'amount' => ($invoice['amount_due'] ?? 0) / 100,
            'status' => 'failed',
        ]);

        // Notify owner
        Database::insert('notification', [
            'company_id' => $company['id'],
            'type' => 'payment_failed',
            'title' => 'Payment Failed',
            'message' => 'Your subscription payment failed. Please update your payment method.',
            'is_read' => false,
        ]);
    }

    private function handleSubscriptionUpdated(array $subscription): void
    {
        $customerId = $subscription['customer'] ?? '';
        $company = Database::fetch('SELECT id FROM company WHERE stripe_customer_id = :cid', ['cid' => $customerId]);
        if (!$company) return;

        Database::query(
            'UPDATE company SET subscription_status = :status, subscription_period_start = :start, subscription_period_end = :end WHERE id = :cid',
            [
                'status' => $subscription['status'],
                'start' => date('c', $subscription['current_period_start'] ?? time()),
                'end' => date('c', $subscription['current_period_end'] ?? time()),
                'cid' => $company['id'],
            ]
        );
    }

    private function handleSubscriptionDeleted(array $subscription): void
    {
        $customerId = $subscription['customer'] ?? '';
        $company = Database::fetch('SELECT id FROM company WHERE stripe_customer_id = :cid', ['cid' => $customerId]);
        if (!$company) return;

        Database::query('UPDATE company SET subscription_status = :status, stripe_subscription_id = NULL WHERE id = :cid', ['status' => 'cancelled', 'cid' => $company['id']]);
    }

    private function stripeRequest(string $endpoint, string $method, array $params = []): array
    {
        $ch = curl_init('https://api.stripe.com/v1/' . $endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_USERPWD, \Hive\POS\Config\App::get('STRIPE_SECRET_KEY', ''));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        }
        $response = curl_exec($ch);
        curl_close($ch);
        return json_decode($response, true) ?? [];
    }

    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }
}
