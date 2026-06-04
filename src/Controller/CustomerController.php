<?php
declare(strict_types=1);

namespace Hive\POS\Controller;

use Hive\POS\Config\Database;
use Hive\POS\Service\LoyaltyService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class CustomerController
{
    private LoyaltyService $loyalty;

    public function __construct()
    {
        $this->loyalty = new LoyaltyService();
    }

    // ── CUSTOMER PROFILE ──
    public function profile(Request $request, Response $response, array $args): Response
    {
        $cid = $request->getAttribute('company_id');
        try {
            $profile = $this->loyalty->getProfile($args['id'], $cid);
            return $this->json($response, $profile);
        } catch (\Exception $e) {
            return $this->json($response, ['error' => $e->getMessage()], 404);
        }
    }

    // ── ADD LOYALTY POINTS ──
    public function addPoints(Request $request, Response $response, array $args): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();
        $points = (int)($body['points'] ?? 0);
        $reason = $body['reason'] ?? 'Manual adjustment';

        if ($points <= 0) {
            return $this->json($response, ['error' => 'Points must be positive'], 400);
        }

        $newTotal = $this->loyalty->addPoints($args['id'], $cid, $points, $reason);
        return $this->json($response, ['points_total' => $newTotal, 'message' => 'Points added']);
    }

    // ── REDEEM REWARD ──
    public function redeemReward(Request $request, Response $response, array $args): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();

        try {
            $result = $this->loyalty->redeemReward($args['id'], $cid, $body['reward_id']);
            return $this->json($response, $result);
        } catch (\Exception $e) {
            return $this->json($response, ['error' => $e->getMessage()], 400);
        }
    }

    // ── IMPORT CUSTOMERS ──
    public function import(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();
        $rows = $body['customers'] ?? [];

        if (!$rows) {
            return $this->json($response, ['error' => 'No customer data provided'], 400);
        }

        $result = $this->loyalty->importCustomers($cid, $rows);
        return $this->json($response, $result);
    }

    // ── LOYALTY REWARDS MANAGEMENT ──
    public function listRewards(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $rewards = Database::fetchAll(
            'SELECT * FROM loyalty_reward WHERE company_id = :cid ORDER BY points_cost',
            ['cid' => $cid]
        );
        return $this->json($response, ['rewards' => $rewards]);
    }

    public function createReward(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $body = $request->getParsedBody();

        if (empty($body['name']) || !isset($body['points_cost'])) {
            return $this->json($response, ['error' => 'Name and points cost required'], 400);
        }

        $id = Database::insert('loyalty_reward', [
            'company_id' => $cid,
            'name' => trim($body['name']),
            'description' => trim($body['description'] ?? ''),
            'points_cost' => (int)$body['points_cost'],
            'discount_type' => $body['discount_type'] ?? 'percent',
            'discount_value' => $body['discount_value'] ?? 0,
            'is_active' => true,
        ]);

        return $this->json($response, ['id' => $id, 'message' => 'Reward created'], 201);
    }

    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }
}
