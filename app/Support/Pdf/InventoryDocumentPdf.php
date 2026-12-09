<?php

namespace App\Support\Pdf;

require_once public_path('assets/tcpdf/tcpdf.php');

/** Shared, repeating print furniture for GRNs and SINs. */
class InventoryDocumentPdf extends \TCPDF
{
    private string $documentTitle;
    private string $documentReference;
    private string $printedBy;
    private string $printedAt;

    public function __construct(string $title, string $reference, string $printedBy, string $printedAt)
    {
        parent::__construct('P', 'mm', 'A4', true, 'UTF-8', false);
        $this->documentTitle = $title;
        $this->documentReference = $reference;
        $this->printedBy = $printedBy;
        $this->printedAt = $printedAt;
        $this->SetCreator('Kainat Travels');
        $this->SetTitle($title . ' - ' . $reference);
        $this->SetMargins(14, 42, 14);
        $this->SetHeaderMargin(8);
        $this->SetFooterMargin(10);
        $this->SetAutoPageBreak(true, 28);
        $this->setPrintHeader(true);
        $this->setPrintFooter(true);
        $this->SetFont('helvetica', '', 10);
    }

    public function Header()
    {
        $logo = public_path('assets/img/kt-logo.png');
        if (is_file($logo)) $this->Image($logo, 7, 9, 58);
        $this->SetTextColor(24, 83, 66);
        $this->SetFont('helvetica', 'B', 17);
        $this->SetXY(70, 9);
        $this->Cell(126, 8, 'KAINAT TRAVELS', 0, 1, 'R');
        $this->SetTextColor(50, 62, 76);
        $this->SetFont('helvetica', 'B', 11);
        $this->SetXY(70, 18);
        $this->Cell(126, 6, $this->documentTitle, 0, 1, 'R');
        $this->SetFont('helvetica', '', 9);
        $this->SetXY(70, 25);
        $this->Cell(126, 5, $this->documentReference, 0, 1, 'R');
        $this->SetDrawColor(24, 115, 88);
        $this->SetLineWidth(0.6);
        $this->Line(14, 35, 196, 35);
        $this->SetLineWidth(0.2);
        $this->SetTextColor(30, 41, 55);
    }

    public function Footer()
    {
        $this->SetDrawColor(184, 195, 201);
        $this->SetLineWidth(0.2);
        $this->Line(14, $this->getPageHeight() - 23, 196, $this->getPageHeight() - 23);
        $this->SetTextColor(83, 97, 110);
        $this->SetFont('helvetica', '', 8);
        $this->SetXY(14, -21);
        $this->MultiCell(137, 5, 'Printed by: ' . $this->printedBy, 0, 'L', false, 0, '', '', true, 0, false, true, 9, 'T', true);
        $this->SetXY(155, -21);
        $this->Cell(41, 5, 'Page ' . $this->getAliasNumPage() . ' of ' . $this->getAliasNbPages(), 0, 0, 'R');
        $this->SetXY(14, -11);
        $this->Cell(137, 5, 'Printed on: ' . $this->printedAt . ' PKT', 0, 0, 'L');
        $this->Cell(45, 5, 'Kainat Travels | Inventory', 0, 0, 'R');
    }
}
