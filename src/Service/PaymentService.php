<?php
declare(strict_types=1);

namespace Hive\POS\Service;

use Hive\POS\Config\Database;
use Hive\POS\Config\App;

class PaymentService
{
    private string $stripeSecretKey;
    private string $stripePublishableKey;

    public function __construct()
    {
        $this->stripeSecretKey = App::get('STRIPE_SECRET_KEY', '');
        $this->stripePublishableKey = App::get('STRIPE_PUBLISHABLE_KEY', '');
    }

    // ── CREATE STRIPE PAYMENT INTENT ──
    public function createPaymentIntent(array $transaction, array $company): array
    {
        if (!$this->stripeSecretKey) {
            throw new \Exception('Stripe not configured. Add STRIPE_SECRET_KEY to .env');
        }

        $response = $this->stripeRequest('payment_intents', 'POST', [
            'amount' => (int)round($transaction['total'] * 100), // cents
            'currency' => 'usd',
            'metadata' => [
                'transaction_id' => $transaction['id'],
                'receipt_number' => $transaction['receipt_number'],
                'company_id' => $company['id'],
                'company_name' => $company['name'],
            ],
            'description' => 'Hive POS - ' . $company['name'] . ' - ' . $transaction['receipt_number'],
        ]);

        if (isset($response['error'])) {
            throw new \Exception('Stripe error: ' . $response['error']['message']);
        }

        return [
            'client_secret' => $response['client_secret'],
            'payment_intent_id' => $response['id'],
            'publishable_key' => $this->stripePublishableKey,
        ];
    }

    // ── CONFIRM PAYMENT ──
    public function confirmPayment(string $paymentIntentId): array
    {
        $response = $this->stripeRequest('payment_intents/' . $paymentIntentId, 'GET');

        if (isset($response['error'])) {
            throw new \Exception('Stripe error: ' . $response['error']['message']);
        }

        return [
            'status' => $response['status'],
            'amount' => $response['amount'] / 100,
            'payment_method' => $response['payment_method'] ?? null,
        ];
    }

    // ── REFUND ──
    public function refund(string $paymentIntentId, ?float $amount = null): array
    {
        $params = ['payment_intent' => $paymentIntentId];
        if ($amount) {
            $params['amount'] = (int)round($amount * 100);
        }

        $response = $this->stripeRequest('refunds', 'POST', $params);

        if (isset($response['error'])) {
            throw new \Exception('Refund failed: ' . $response['error']['message']);
        }

        return [
            'refund_id' => $response['id'],
            'amount' => $response['amount'] / 100,
            'status' => $response['status'],
        ];
    }

    // ── CREATE SUBSCRIPTION ──
    public function createSubscription(array $company, string $tier, string $customerEmail): array
    {
        $prices = [
            'seed' => App::get('STRIPE_PRICE_SEED', ''),
            'grove' => App::get('STRIPE_PRICE_GROVE', ''),
            'hive' => App::get('STRIPE_PRICE_HIVE', ''),
        ];

        $priceId = $prices[$tier] ?? $prices['seed'];
        if (!$priceId) {
            throw new \Exception('Stripe price not configured for tier: ' . $tier);
        }

        // Create or get Stripe customer
        $customer = $this->getOrCreateCustomer($customerEmail, $company['name']);

        // Create subscription
        $response = $this->stripeRequest('subscriptions', 'POST', [
            'customer' => $customer['id'],
            'items' => [['price' => $priceId]],
            'payment_behavior' => 'default_incomplete',
            'expand' => ['latest_invoice.payment_intent'],
            'metadata' => [
                'company_id' => $company['id'],
                'tier' => $tier,
            ],
        ]);

        if (isset($response['error'])) {
            throw new \Exception('Subscription failed: ' . $response['error']['message']);
        }

        return [
            'subscription_id' => $response['id'],
            'client_secret' => $response['latest_invoice']['payment_intent']['client_secret'] ?? null,
            'status' => $response['status'],
        ];
    }

    // ── CANCEL SUBSCRIPTION ──
    public function cancelSubscription(string $subscriptionId): array
    {
        $response = $this->stripeRequest('subscriptions/' . $subscriptionId, 'DELETE');

        if (isset($response['error'])) {
            throw new \Exception('Cancel failed: ' . $response['error']['message']);
        }

        return ['status' => $response['status'], 'canceled_at' => $response['canceled_at']];
    }

    // ── GET CUSTOMER ──
    private function getOrCreateCustomer(string $email, string $name): array
    {
        // Search for existing customer
        $response = $this->stripeRequest('customers/search', 'GET', [
            'query' => 'email:' . $email,
        ]);

        if (!empty($response['data'])) {
            return $response['data'][0];
        }

        // Create new customer
        $response = $this->stripeRequest('customers', 'POST', [
            'email' => $email,
            'name' => $name,
        ]);

        return $response;
    }

    // ── STRIPE API REQUEST ──
    private function stripeRequest(string $endpoint, string $method, array $params = []): array
    {
        $ch = curl_init('https://api.stripe.com/v1/' . $endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_USERPWD, $this->stripeSecretKey);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        } elseif ($method === 'GET' && !empty($params)) {
            curl_setopt($ch, CURLOPT_URL, 'https://api.stripe.com/v1/' . $endpoint . '?' . http_build_query($params));
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = json_decode($response, true);

        if ($httpCode >= 400) {
            return ['error' => $decoded['error'] ?? ['message' => 'Unknown error', 'code' => $httpCode]];
        }

        return $decoded;
    }
}
