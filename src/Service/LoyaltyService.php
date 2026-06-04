<?php
declare(strict_types=1);

namespace Hive\POS\Service;

use Hive\POS\Config\Database;

class LoyaltyService
{
    // ── GET CUSTOMER LOYALTY PROFILE ──
    public function getProfile(string $contactId, string $companyId): array
    {
        $contact = Database::fetch(
            'SELECT id, first_name, last_name, email, phone, date_of_birth, omma_card_number, omma_card_expires,
                    loyalty_points, loyalty_tier, lifetime_spend, visit_count
             FROM contact WHERE id = :id AND company_id = :cid',
            ['id' => $contactId, 'cid' => $companyId]
        );

        if (!$contact) {
            throw new \Exception('Customer not found');
        }

        // Get recent transactions
        $recentTransactions = Database::fetchAll(
            'SELECT t.receipt_number, t.total, t.created_at, t.payment_type
             FROM "transaction" t
             WHERE t.contact_id = :cid AND t.status = \'completed\'
             ORDER BY t.created_at DESC LIMIT 10',
            ['cid' => $contactId]
        );

        // Get points history
        $pointsHistory = Database::fetchAll(
            'SELECT points, reason, created_at FROM loyalty_log
             WHERE contact_id = :cid ORDER BY created_at DESC LIMIT 20',
            ['cid' => $contactId]
        );

        // Get available rewards
        $rewards = Database::fetchAll(
            'SELECT * FROM loyalty_reward
             WHERE company_id = :cid AND is_active = true AND points_cost <= :points
             ORDER BY points_cost',
            ['cid' => $companyId, 'points' => $contact['loyalty_points']]
        );

        // Calculate next tier
        $tiers = ['bronze' => 0, 'silver' => 500, 'gold' => 1500, 'platinum' => 5000];
        $currentTier = $contact['loyalty_tier'] ?? 'bronze';
        $nextTier = null;
        $pointsNeeded = 0;
        foreach ($tiers as $tier => $required) {
            if ($required > $contact['loyalty_points']) {
                $nextTier = $tier;
                $pointsNeeded = $required - $contact['loyalty_points'];
                break;
            }
        }

        return [
            'contact' => $contact,
            'recent_transactions' => $recentTransactions,
            'points_history' => $pointsHistory,
            'available_rewards' => $rewards,
            'next_tier' => $nextTier ? ['name' => $nextTier, 'points_needed' => $pointsNeeded] : null,
        ];
    }

    // ── ADD LOYALTY POINTS ──
    public function addPoints(string $contactId, string $companyId, int $points, string $reason): int
    {
        // Update contact points
        Database::query(
            'UPDATE contact SET loyalty_points = loyalty_points + :points, lifetime_spend = lifetime_spend + :spend, visit_count = visit_count + 1 WHERE id = :id',
            ['points' => $points, 'spend' => 0, 'id' => $contactId]
        );

        // Log the points
        Database::insert('loyalty_log', [
            'contact_id' => $contactId,
            'company_id' => $companyId,
            'points' => $points,
            'reason' => $reason,
        ]);

        // Check for tier upgrade
        $contact = Database::fetch('SELECT loyalty_points, loyalty_tier FROM contact WHERE id = :id', ['id' => $contactId]);
        $newTier = $this->calculateTier((int)$contact['loyalty_points']);
        if ($newTier !== ($contact['loyalty_tier'] ?? 'bronze')) {
            Database::query('UPDATE contact SET loyalty_tier = :tier WHERE id = :id', ['tier' => $newTier, 'id' => $contactId]);
        }

        return (int)$contact['loyalty_points'];
    }

    // ── REDEEM REWARD ──
    public function redeemReward(string $contactId, string $companyId, string $rewardId): array
    {
        $reward = Database::fetch(
            'SELECT * FROM loyalty_reward WHERE id = :id AND company_id = :cid AND is_active = true',
            ['id' => $rewardId, 'cid' => $companyId]
        );

        if (!$reward) {
            throw new \Exception('Reward not found or inactive');
        }

        $contact = Database::fetch('SELECT loyalty_points FROM contact WHERE id = :id', ['id' => $contactId]);
        if ($contact['loyalty_points'] < $reward['points_cost']) {
            throw new \Exception('Not enough points. Need ' . $reward['points_cost'] . ', have ' . $contact['loyalty_points']);
        }

        $db = Database::getConnection();
        try {
            $db->beginTransaction();

            // Deduct points
            Database::query(
                'UPDATE contact SET loyalty_points = loyalty_points - :cost WHERE id = :id',
                ['cost' => $reward['points_cost'], 'id' => $contactId]
            );

            // Log redemption
            Database::insert('loyalty_log', [
                'contact_id' => $contactId,
                'company_id' => $companyId,
                'points' => -$reward['points_cost'],
                'reason' => 'Redeemed: ' . $reward['name'],
            ]);

            // Record redemption
            Database::insert('loyalty_redemption', [
                'contact_id' => $contactId,
                'company_id' => $companyId,
                'reward_id' => $rewardId,
                'points_cost' => $reward['points_cost'],
            ]);

            $db->commit();
            return ['message' => 'Reward redeemed: ' . $reward['name'], 'points_remaining' => $contact['loyalty_points'] - $reward['points_cost']];
        } catch (\Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }

    // ── IMPORT CUSTOMERS FROM CSV ──
    public function importCustomers(string $companyId, array $rows): array
    {
        $imported = 0;
        $errors = [];

        foreach ($rows as $i => $row) {
            $email = strtolower(trim($row['email'] ?? ''));
            $firstName = trim($row['first_name'] ?? '');
            $lastName = trim($row['last_name'] ?? '');

            if (!$email || !$firstName || !$lastName) {
                $errors[] = 'Row ' . ($i + 1) . ': Missing required fields';
                continue;
            }

            // Check for duplicate
            $existing = Database::fetch('SELECT id FROM contact WHERE email = :email AND company_id = :cid', ['email' => $email, 'cid' => $companyId]);
            if ($existing) {
                // Update existing
                Database::query(
                    'UPDATE contact SET first_name = :fn, last_name = :ln, phone = :phone, omma_card_number = :card, omma_card_expires = :expires WHERE id = :id',
                    ['fn' => $firstName, 'ln' => $lastName, 'phone' => trim($row['phone'] ?? ''), 'card' => trim($row['omma_card_number'] ?? ''), 'expires' => trim($row['omma_card_expires'] ?? '') ?: null, 'id' => $existing['id']]
                );
            } else {
                Database::insert('contact', [
                    'company_id' => $companyId,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => $email,
                    'phone' => trim($row['phone'] ?? ''),
                    'omma_card_number' => trim($row['omma_card_number'] ?? ''),
                    'omma_card_expires' => trim($row['omma_card_expires'] ?? '') ?: null,
                    'date_of_birth' => trim($row['date_of_birth'] ?? '') ?: null,
                    'is_active' => true,
                ]);
            }
            $imported++;
        }

        return ['imported' => $imported, 'errors' => $errors];
    }

    private function calculateTier(int $points): string
    {
        if ($points >= 5000) return 'platinum';
        if ($points >= 1500) return 'gold';
        if ($points >= 500) return 'silver';
        return 'bronze';
    }
}
