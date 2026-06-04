<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Hive\POS\Config\Database;
use Hive\POS\Config\App;
use Hive\POS\Controller\AuthController;
use Hive\POS\Controller\ProductController;
use Hive\POS\Controller\ContactController;
use Hive\POS\Controller\TransactionController;
use Hive\POS\Controller\DashboardController;
use Hive\POS\Controller\InventoryController;
use Hive\POS\Controller\BarcodeController;
use Hive\POS\Controller\ComplianceController;
use Hive\POS\Controller\PaymentController;
use Hive\POS\Controller\LocationController;
use Hive\POS\Controller\SubscriptionController;
use Hive\POS\Controller\CatalogController;
use Hive\POS\Controller\CustomerController;
use Hive\POS\Middleware\AuthMiddleware;
use Slim\Factory\AppFactory;

// Load .env manually (parse_ini_file chokes on DSN values with = signs)
if (file_exists(__DIR__ . '/.env')) {
    foreach (file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        $key = trim(substr($line, 0, $pos));
        $val = trim(substr($line, $pos + 1));
        putenv("$key=$val");
        $_ENV[$key] = $val;
        $_SERVER[$key] = $val;
    }
}

// CORS
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

error_reporting(E_ALL);
ini_set('display_errors', '0');

$app = AppFactory::create();
$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();
$app->addErrorMiddleware(true, true, true);

// Health check (no auth)
$app->get('/api/v1/health', function ($request, $response) {
    try {
        Database::query('SELECT 1');
        $response->getBody()->write(json_encode(['status' => 'ok', 'database' => 'connected']));
    } catch (\Exception $e) {
        $response = $response->withStatus(503);
        $response->getBody()->write(json_encode(['status' => 'error', 'message' => $e->getMessage()]));
    }
    return $response->withHeader('Content-Type', 'application/json');
});

// Public routes
$app->post('/api/v1/auth/login', [AuthController::class, 'login']);
$app->post('/api/v1/auth/google', [AuthController::class, 'googleLogin']);
$app->post('/api/v1/auth/register', [AuthController::class, 'register']);

// Protected routes
$group = $app->group('/api/v1', function ($group) {
    $group->get('/auth/me', [AuthController::class, 'me']);
    $group->get('/products', [ProductController::class, 'list']);
    $group->get('/products/low-stock', [ProductController::class, 'lowStock']);
    $group->get('/products/{id}', [ProductController::class, 'get']);
    $group->post('/products', [ProductController::class, 'create']);
    $group->put('/products/{id}', [ProductController::class, 'update']);
    $group->delete('/products/{id}', [ProductController::class, 'delete']);
    $group->get('/contacts', [ContactController::class, 'list']);
    $group->get('/contacts/{id}', [ContactController::class, 'get']);
    $group->post('/contacts', [ContactController::class, 'create']);
    $group->get('/contacts/{id}/verify', [ContactController::class, 'verifyAge']);
    $group->get('/transactions', [TransactionController::class, 'list']);
    $group->get('/transactions/{id}', [TransactionController::class, 'get']);
    $group->post('/transactions', [TransactionController::class, 'create']);
    $group->post('/transactions/{id}/void', [TransactionController::class, 'void']);
    $group->get('/transactions/{id}/receipt', [TransactionController::class, 'receipt']);
    $group->get('/barcode/lookup', [BarcodeController::class, 'lookup']);
    $group->get('/barcode/generate/{id}', [BarcodeController::class, 'generate']);
    $group->post('/inventory/adjust', [InventoryController::class, 'adjust']);
    $group->get('/inventory/logs', [InventoryController::class, 'logs']);
    $group->get('/inventory/low-stock', [InventoryController::class, 'lowStock']);
    $group->get('/dashboard/summary', [DashboardController::class, 'summary']);
    $group->post('/auth/invite', [AuthController::class, 'invite']);
    $group->get('/compliance/omma-report', [ComplianceController::class, 'ommaReport']);
    $group->get('/compliance/check-limits/{id}', [ComplianceController::class, 'checkLimits']);
    $group->get('/compliance/audit-log', [ComplianceController::class, 'auditLog']);
    $group->get('/compliance/metrc-status', [ComplianceController::class, 'metrcStatus']);
    $group->post('/payments/intent', [PaymentController::class, 'createIntent']);
    $group->post('/payments/confirm', [PaymentController::class, 'confirm']);
    $group->post('/payments/refund/{id}', [PaymentController::class, 'refund']);
    $group->get('/payments/reconciliation', [PaymentController::class, 'reconciliation']);
    $group->get('/locations', [LocationController::class, 'list']);
    $group->post('/locations', [LocationController::class, 'create']);
    $group->post('/locations/transfer', [LocationController::class, 'transfer']);
    $group->get('/locations/{id}/dashboard', [LocationController::class, 'locationDashboard']);
    // Subscriptions
    $group->get('/subscription/status', [SubscriptionController::class, 'status']);
    $group->post('/subscription/create', [SubscriptionController::class, 'create']);
    $group->post('/subscription/cancel', [SubscriptionController::class, 'cancel']);
    $group->post('/subscription/update-payment', [SubscriptionController::class, 'updatePaymentMethod']);
    // Customers + Loyalty
    $group->get('/customers/{id}/profile', [CustomerController::class, 'profile']);
    $group->post('/customers/{id}/points', [CustomerController::class, 'addPoints']);
    $group->post('/customers/{id}/redeem', [CustomerController::class, 'redeemReward']);
    $group->post('/customers/import', [CustomerController::class, 'import']);
    $group->get('/loyalty/rewards', [CustomerController::class, 'listRewards']);
    $group->post('/loyalty/rewards', [CustomerController::class, 'createReward']);
    // Catalog management
    $group->put('/catalog/{id}/visibility', [CatalogController::class, 'updateVisibility']);
})->add(AuthMiddleware::class);

// Public routes (no auth)
$app->get('/api/v1/catalog', [CatalogController::class, 'publicCatalog']);
$app->get('/api/v1/catalog/{id}', [CatalogController::class, 'publicProduct']);
$app->post('/api/v1/webhooks/stripe', [SubscriptionController::class, 'webhook']);

$app->run();
