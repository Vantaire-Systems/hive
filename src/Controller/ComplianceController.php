<?php
declare(strict_types=1);

namespace Hive\POS\Controller;

use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use TCPDF;

class ComplianceController
{
    // ── OMMA COMPLIANCE REPORT ──
    public function ommaReport(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $params = $request->getQueryParams();
        $startDate = $params['start'] ?? date('Y-m-01');
        $endDate = $params['end'] ?? date('Y-m-t');
        $format = $params['format'] ?? 'json';

        // Sales summary
        $sales = Database::fetch(
            "SELECT
                COUNT(*) as total_transactions,
                COALESCE(SUM(subtotal), 0) as total_subtotal,
                COALESCE(SUM(tax_total), 0) as total_tax,
                COALESCE(SUM(total), 0) as total_revenue,
                COUNT(DISTINCT contact_id) as unique_customers
             FROM \"transaction\"
             WHERE company_id = :cid AND status = 'completed'
             AND DATE(created_at) BETWEEN :start AND :end",
            ['cid' => $cid, 'start' => $startDate, 'end' => $endDate]
        );

        // Daily breakdown
        $daily = Database::fetchAll(
            "SELECT
                DATE(created_at) as date,
                COUNT(*) as transactions,
                COALESCE(SUM(total), 0) as revenue
             FROM \"transaction\"
             WHERE company_id = :cid AND status = 'completed'
             AND DATE(created_at) BETWEEN :start AND :end
             GROUP BY DATE(created_at)
             ORDER BY date",
            ['cid' => $cid, 'start' => $startDate, 'end' => $endDate]
        );

        // Product breakdown
        $products = Database::fetchAll(
            "SELECT
                p.name, p.sku,
                SUM(ti.quantity) as total_quantity,
                SUM(ti.total) as total_revenue
             FROM transaction_item ti
             JOIN product p ON p.id = ti.product_id
             JOIN \"transaction\" t ON t.id = ti.transaction_id
             WHERE t.company_id = :cid AND t.status = 'completed'
             AND DATE(t.created_at) BETWEEN :start AND :end
             GROUP BY p.name, p.sku
             ORDER BY total_revenue DESC
             LIMIT 50",
            ['cid' => $cid, 'start' => $startDate, 'end' => $endDate]
        );

        // Patient purchase limits
        $patients = Database::fetchAll(
            "SELECT
                c.first_name, c.last_name, c.omma_card_number, c.omma_card_expires,
                COUNT(t.id) as visit_count,
                COALESCE(SUM(t.total), 0) as total_spent
             FROM contact c
             JOIN \"transaction\" t ON t.contact_id = c.id
             WHERE c.company_id = :cid AND t.status = 'completed'
             AND DATE(t.created_at) BETWEEN :start AND :end
             GROUP BY c.id, c.first_name, c.last_name, c.omma_card_number, c.omma_card_expires
             ORDER BY total_spent DESC
             LIMIT 100",
            ['cid' => $cid, 'start' => $startDate, 'end' => $endDate]
        );

        // Expiring cards
        $expiringCards = Database::fetchAll(
            "SELECT first_name, last_name, omma_card_number, omma_card_expires
             FROM contact
             WHERE company_id = :cid AND is_active = true
             AND omma_card_expires IS NOT NULL
             AND omma_card_expires <= NOW() + INTERVAL '30 days'
             ORDER BY omma_card_expires",
            ['cid' => $cid]
        );

        $report = [
            'period' => ['start' => $startDate, 'end' => $endDate],
            'sales' => $sales,
            'daily' => $daily,
            'products' => $products,
            'patients' => $patients,
            'expiring_cards' => $expiringCards,
        ];

        if ($format === 'pdf') {
            return $this->generatePDFReport($response, $report);
        }

        return $this->json($response, $report);
    }

    // ── PURCHASE LIMITS CHECK ──
    public function checkLimits(Request $request, Response $response, array $args): Response
    {
        $cid = $request->getAttribute('company_id');
        $contactId = $args['id'];

        $contact = Database::fetch(
            'SELECT id, first_name, last_name, omma_card_number, omma_card_expires, date_of_birth
             FROM contact WHERE id = :id AND company_id = :cid',
            ['id' => $contactId, 'cid' => $cid]
        );

        if (!$contact) {
            return $this->json($response, ['error' => 'Patient not found'], 404);
        }

        $today = date('Y-m-d');
        $monthStart = date('Y-m-01');

        // Today's purchases
        $todayPurchases = Database::fetch(
            "SELECT COALESCE(SUM(ti.quantity), 0) as flower_grams
             FROM transaction_item ti
             JOIN \"transaction\" t ON t.id = ti.transaction_id
             JOIN product p ON p.id = ti.product_id
             JOIN product_type pt ON pt.id = p.product_type_id
             WHERE t.contact_id = :cid AND t.status = 'completed'
             AND DATE(t.created_at) = :today
             AND pt.name ILIKE '%flower%'",
            ['cid' => $contactId, 'today' => $today]
        );

        // This month's purchases
        $monthPurchases = Database::fetch(
            "SELECT COALESCE(SUM(ti.quantity), 0) as flower_grams
             FROM transaction_item ti
             JOIN \"transaction\" t ON t.id = ti.transaction_id
             JOIN product p ON p.id = ti.product_id
             JOIN product_type pt ON pt.id = p.product_type_id
             WHERE t.contact_id = :cid AND t.status = 'completed'
             AND DATE(t.created_at) >= :month
             AND pt.name ILIKE '%flower%'",
            ['cid' => $contactId, 'month' => $monthStart]
        );

        // OK limits: 3oz flower/day (84.75g), 1oz concentrate/day (28.25g), 750mg THC edibles/day
        $limits = [
            'flower_daily_grams' => 84.75,
            'flower_daily_used' => (float)($todayPurchases['flower_grams'] ?? 0),
            'flower_daily_remaining' => max(0, 84.75 - (float)($todayPurchases['flower_grams'] ?? 0)),
            'flower_monthly_grams' => 226.8,
            'flower_monthly_used' => (float)($monthPurchases['flower_grams'] ?? 0),
            'flower_monthly_remaining' => max(0, 226.8 - (float)($monthPurchases['flower_grams'] ?? 0)),
        ];

        $age = (new \DateTime($contact['date_of_birth']))->diff(new \DateTime())->y;
        $cardValid = $contact['omma_card_expires'] ? new \DateTime($contact['omma_card_expires']) >= new \DateTime() : false;

        return $this->json($response, [
            'contact' => [
                'name' => $contact['first_name'] . ' ' . $contact['last_name'],
                'age' => $age,
                'is_adult' => $age >= 18,
                'card_number' => $contact['omma_card_number'],
                'card_expires' => $contact['omma_card_expires'],
                'card_valid' => $cardValid,
            ],
            'limits' => $limits,
            'can_purchase' => $age >= 18 && $cardValid,
        ]);
    }

    // ── AUDIT LOG ──
    public function auditLog(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $params = $request->getQueryParams();
        $limit = min((int)($params['limit'] ?? 50), 200);
        $offset = (int)($params['offset'] ?? 0);
        $action = $params['action'] ?? null;

        $sql = "SELECT a.*, u.display_name as user_name
                FROM audit_log a
                LEFT JOIN \"user\" u ON u.id = a.user_id
                WHERE a.company_id = :cid";
        $sqlParams = ['cid' => $cid];

        if ($action) {
            $sql .= " AND a.action = :action";
            $sqlParams['action'] = $action;
        }

        $sql .= " ORDER BY a.created_at DESC LIMIT :limit OFFSET :offset";
        $sqlParams['limit'] = $limit;
        $sqlParams['offset'] = $offset;

        $logs = Database::fetchAll($sql, $sqlParams);

        $total = Database::fetch(
            "SELECT COUNT(*) as cnt FROM audit_log WHERE company_id = :cid" . ($action ? " AND action = :action" : ''),
            $action ? ['cid' => $cid, 'action' => $action] : ['cid' => $cid]
        );

        return $this->json($response, [
            'logs' => $logs,
            'total' => (int)$total['cnt'],
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    // ── METRC SYNC STATUS ──
    public function metrcStatus(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');

        // Get unsynced transactions
        $unsynced = Database::fetch(
            "SELECT COUNT(*) as cnt FROM \"transaction\"
             WHERE company_id = :cid AND status = 'completed'
             AND (metrc_sales_id IS NULL OR metrc_sales_id = '')",
            ['cid' => $cid]
        );

        // Get last sync time
        $lastSync = Database::fetch(
            "SELECT MAX(created_at) as last_sync FROM \"transaction\"
             WHERE company_id = :cid AND metrc_sales_id IS NOT NULL",
            ['cid' => $cid]
        );

        // Get API key status
        $apiKey = Database::fetch(
            "SELECT name, last_used_at, is_active FROM api_key
             WHERE company_id = :cid AND name = 'Metrc'
             LIMIT 1",
            ['cid' => $cid]
        );

        return $this->json($response, [
            'unsynced_transactions' => (int)$unsynced['cnt'],
            'last_sync' => $lastSync['last_sync'],
            'api_key_configured' => !empty($apiKey),
            'api_key_active' => $apiKey['is_active'] ?? false,
            'api_key_last_used' => $apiKey['last_used_at'] ?? null,
        ]);
    }

    // ── PDF REPORT GENERATION ──
    private function generatePDFReport(Response $response, array $report): Response
    {
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(true, 10);
        $pdf->AddPage();

        // Header
        $pdf->SetFont('helvetica', 'B', 16);
        $pdf->Cell(0, 8, 'OMMA Compliance Report', 0, 1, 'C');
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 5, 'Period: ' . $report['period']['start'] . ' to ' . $report['period']['end'], 0, 1, 'C');
        $pdf->Ln(5);

        // Sales Summary
        $pdf->SetFont('helvetica', 'B', 12);
        $pdf->Cell(0, 6, 'Sales Summary', 0, 1);
        $pdf->SetFont('helvetica', '', 10);
        $s = $report['sales'];
        $pdf->Cell(90, 5, 'Total Transactions:', 0, 0);
        $pdf->Cell(0, 5, $s['total_transactions'], 0, 1);
        $pdf->Cell(90, 5, 'Total Revenue:', 0, 0);
        $pdf->Cell(0, 5, '$' . number_format((float)$s['total_revenue'], 2), 0, 1);
        $pdf->Cell(90, 5, 'Total Tax:', 0, 0);
        $pdf->Cell(0, 5, '$' . number_format((float)$s['total_tax'], 2), 0, 1);
        $pdf->Cell(90, 5, 'Unique Customers:', 0, 0);
        $pdf->Cell(0, 5, $s['unique_customers'], 0, 1);
        $pdf->Ln(3);

        // Expiring Cards
        if (!empty($report['expiring_cards'])) {
            $pdf->SetFont('helvetica', 'B', 12);
            $pdf->Cell(0, 6, 'Expiring OMMA Cards (30 days)', 0, 1);
            $pdf->SetFont('helvetica', '', 9);
            foreach ($report['expiring_cards'] as $c) {
                $pdf->Cell(60, 4, $c['first_name'] . ' ' . $c['last_name'], 0, 0);
                $pdf->Cell(40, 4, $c['omma_card_number'], 0, 0);
                $pdf->Cell(0, 4, 'Expires: ' . $c['omma_card_expires'], 0, 1);
            }
        }

        $pdf->Output('omma-report-' . $report['period']['start'] . '.pdf', 'S');

        $response->getBody()->write($pdf->Output('omma-report.pdf', 'S'));
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="omma-report.pdf"');
    }

    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }
}
