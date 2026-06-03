<?php
declare(strict_types=1);
namespace Hive\POS\Service;

use Hive\POS\Config\Database;
use TCPDF;

class ReceiptService
{
    public function generatePDF(string $transactionId): string
    {
        $txn = Database::fetch(
            'SELECT t.*, c.first_name, c.last_name, c.omma_card_number, co.name as company_name, co.license_number, co.address_line1, co.city, co.state, co.zip, co.phone
             FROM "transaction" t
             LEFT JOIN contact c ON c.id = t.contact_id
             JOIN company co ON co.id = t.company_id
             WHERE t.id = :id',
            ['id' => $transactionId]
        );

        if (!$txn) throw new \Exception('Transaction not found');

        $items = Database::fetchAll(
            'SELECT ti.*, p.name, p.sku FROM transaction_item ti JOIN product p ON p.id = ti.product_id WHERE ti.transaction_id = :tid',
            ['tid' => $transactionId]
        );

        $pdf = new TCPDF('P', 'mm', [80, 200], true, 'UTF-8', false);
        $pdf->SetMargins(4, 4, 4);
        $pdf->SetAutoPageBreak(true, 4);
        $pdf->SetPrintHeader(false);
        $pdf->SetPrintFooter(false);
        $pdf->AddPage();

        // Header
        $pdf->SetFont('helvetica', 'B', 12);
        $pdf->Cell(0, 6, $txn['company_name'], 0, 1, 'C');
        $pdf->SetFont('helvetica', '', 8);
        $pdf->Cell(0, 4, $txn['address_line1'] . ', ' . $txn['city'] . ', ' . $txn['state'] . ' ' . $txn['zip'], 0, 1, 'C');
        $pdf->Cell(0, 4, 'Tel: ' . ($txn['phone'] ?: 'N/A'), 0, 1, 'C');
        $pdf->Cell(0, 4, 'License: ' . $txn['license_number'], 0, 1, 'C');
        $pdf->Ln(2);

        // Divider
        $pdf->Line(4, $pdf->GetY(), 76, $pdf->GetY());
        $pdf->Ln(2);

        // Receipt info
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->Cell(0, 5, 'RECEIPT: ' . $txn['receipt_number'], 0, 1);
        $pdf->SetFont('helvetica', '', 8);
        $pdf->Cell(0, 4, 'Date: ' . date('m/d/Y h:i A', strtotime($txn['completed_at'] ?: $txn['created_at'])), 0, 1);
        if ($txn['first_name']) {
            $pdf->Cell(0, 4, 'Customer: ' . $txn['first_name'] . ' ' . $txn['last_name'], 0, 1);
        }
        if ($txn['omma_card_number']) {
            $pdf->Cell(0, 4, 'Card: ' . $txn['omma_card_number'], 0, 1);
        }
        $pdf->Ln(1);
        $pdf->Line(4, $pdf->GetY(), 76, $pdf->GetY());
        $pdf->Ln(1);

        // Items
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->Cell(35, 4, 'ITEM', 0, 0);
        $pdf->Cell(10, 4, 'QTY', 0, 0, 'R');
        $pdf->Cell(15, 4, 'PRICE', 0, 0, 'R');
        $pdf->Cell(12, 4, 'TOTAL', 0, 1, 'R');

        $pdf->SetFont('helvetica', '', 8);
        foreach ($items as $item) {
            $pdf->Cell(35, 4, substr($item['name'], 0, 25), 0, 0);
            $pdf->Cell(10, 4, (string)$item['quantity'], 0, 0, 'R');
            $pdf->Cell(15, 4, '$' . number_format((float)$item['price_unit'], 2), 0, 0, 'R');
            $pdf->Cell(12, 4, '$' . number_format((float)$item['total'], 2), 0, 1, 'R');
        }

        $pdf->Ln(1);
        $pdf->Line(4, $pdf->GetY(), 76, $pdf->GetY());
        $pdf->Ln(2);

        // Totals
        $pdf->SetFont('helvetica', '', 8);
        $pdf->Cell(50, 4, 'Subtotal:', 0, 0, 'R');
        $pdf->Cell(22, 4, '$' . number_format((float)$txn['subtotal'], 2), 0, 1, 'R');
        $pdf->Cell(50, 4, 'Tax:', 0, 0, 'R');
        $pdf->Cell(22, 4, '$' . number_format((float)$txn['tax_total'], 2), 0, 1, 'R');
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell(50, 5, 'TOTAL:', 0, 0, 'R');
        $pdf->Cell(22, 5, '$' . number_format((float)$txn['total'], 2), 0, 1, 'R');
        $pdf->SetFont('helvetica', '', 8);
        $pdf->Cell(50, 4, 'Payment:', 0, 0, 'R');
        $pdf->Cell(22, 4, ucfirst($txn['payment_type']), 0, 1, 'R');

        $pdf->Ln(2);
        $pdf->Line(4, $pdf->GetY(), 76, $pdf->GetY());
        $pdf->Ln(2);

        // Compliance disclosure
        if ($txn['omma_disclosure_printed']) {
            $pdf->SetFont('helvetica', 'B', 7);
            $pdf->MultiCell(0, 3, 'OMMA PATIENTS 18+ ONLY', 0, 'C');
            $pdf->SetFont('helvetica', '', 7);
            $pdf->MultiCell(0, 3, 'This product is for use by qualified patients only. Must be 18+ with valid OMMA card.', 0, 'C');
        }

        $pdf->Ln(2);
        $pdf->SetFont('helvetica', '', 7);
        $pdf->Cell(0, 3, 'Thank you for your purchase!', 0, 1, 'C');
        $pdf->Cell(0, 3, 'Powered by Hive POS', 0, 1, 'C');

        return $pdf->Output('receipt_' . $txn['receipt_number'] . '.pdf', 'S');
    }

    public function getReceiptText(string $transactionId): array
    {
        $txn = Database::fetch(
            'SELECT t.*, c.first_name, c.last_name, co.name as company_name, co.license_number, co.city, co.state
             FROM "transaction" t
             LEFT JOIN contact c ON c.id = t.contact_id
             JOIN company co ON co.id = t.company_id
             WHERE t.id = :id',
            ['id' => $transactionId]
        );

        $items = Database::fetchAll(
            'SELECT ti.*, p.name FROM transaction_item ti JOIN product p ON p.id = ti.product_id WHERE ti.transaction_id = :tid',
            ['tid' => $transactionId]
        );

        return ['transaction' => $txn, 'items' => $items];
    }
}
