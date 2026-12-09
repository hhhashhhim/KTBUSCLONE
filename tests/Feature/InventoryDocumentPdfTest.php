<?php

namespace Tests\Feature;

use App\Support\Pdf\InventoryDocumentPdf;
use Tests\TestCase;

class InventoryDocumentPdfTest extends TestCase
{
    public function test_repeating_header_and_footer_reserve_space_on_multiple_pages(): void
    {
        $pdf = new InventoryDocumentPdf('Goods Receive Note (GRN)', 'GRN #123',
            'Inventory Supervisor - Rawalpindi Main Terminal', '24-Nov-2026 03:30 PM');
        $pdf->setCompression(false);
        $pdf->AddPage();
        $html = '<table border="1" cellpadding="5"><thead><tr><th>Product</th><th>Quantity</th></tr></thead><tbody>';
        for ($i = 1; $i <= 85; $i++) $html .= '<tr><td>Test product ' . $i . '</td><td>10</td></tr>';
        $pdf->writeHTML($html . '</tbody></table>');
        $pages = $pdf->getNumPages();
        $this->assertGreaterThanOrEqual(3, $pages);
        $content = $pdf->Output('', 'S');
        $this->assertSame($pages, substr_count($content, '(KAINAT TRAVELS)'));
        $this->assertSame($pages, substr_count($content, '(Printed by: Inventory Supervisor - Rawalpindi Main Terminal)'));
        $this->assertSame($pages, substr_count($content, '(Printed on: 24-Nov-2026 03:30 PM PKT)'));
        $this->assertStringContainsString('/Subtype /Image', $content);
        if ($directory = getenv('INVENTORY_PDF_PREVIEW_DIR')) file_put_contents($directory . '/multipage.pdf', $content);
    }
}
