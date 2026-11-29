<?php

namespace App\Reports\Pdf;

use TCPDF;

/** TCPDF page with the ShopPilot running header and footer (see PdfRenderer). */
class ShopPilotPdf extends TCPDF
{
    /** UTF-8 font bundled with TCPDF (covers English, Swahili and accented product names). */
    public const FONT = 'dejavusans';

    /** @var array{company: string, title: string, scope: string, generated: string} */
    public array $meta = ['company' => '', 'title' => '', 'scope' => '', 'generated' => ''];

    public function __construct(...$args)
    {
        parent::__construct(...$args);
        $this->tcpdflink = false;          // no "Powered by TCPDF" line on the last page (set by the parent constructor)
    }

    public function Header(): void
    {
        $m = $this->getMargins();
        $w = $this->getPageWidth() - $m['left'] - $m['right'];
        $this->SetY(7);
        $this->SetFont(self::FONT, 'B', 9);
        $this->SetTextColor(4, 120, 87);
        $this->Cell($w * 0.5, 5, $this->meta['company'], 0, 0, 'L', false, '', 1);
        $this->SetFont(self::FONT, '', 8);
        $this->SetTextColor(71, 85, 105);
        $this->Cell($w * 0.5, 5, mb_strtoupper($this->meta['title']).' · '.$this->meta['scope'], 0, 0, 'R', false, '', 1);
        $this->SetDrawColor(203, 213, 225);
        $this->Line($m['left'], 13.5, $m['left'] + $w, 13.5);
        $this->SetTextColor(15, 23, 42);
    }

    public function Footer(): void
    {
        $m = $this->getMargins();
        $w = $this->getPageWidth() - $m['left'] - $m['right'];
        $this->SetY(-10);
        $this->SetDrawColor(203, 213, 225);
        $this->Line($m['left'], $this->GetY() - 1, $m['left'] + $w, $this->GetY() - 1);
        $this->SetFont(self::FONT, '', 8);
        $this->SetTextColor(100, 116, 139);
        $this->Cell($w * 0.75, 4, $this->meta['generated'], 0, 0, 'L', false, '', 1);
        $this->Cell($w * 0.25, 4, __('Page :n of :total', ['n' => $this->getAliasNumPage(), 'total' => $this->getAliasNbPages()]), 0, 0, 'R');
    }
}
