<?php
defined('APP') or exit;
require_once __DIR__ . '/fpdf/fpdf.php';

class NachweisPDF extends FPDF {
    public string $footerText = '';
    public string $created = '';
    public string $banner = '';
    public float $bannerMaxH = 30;
    public array $cols = [];          // [key => [label, width, align]]
    public bool $repeatHeader = false;
    private float $bannerBottom = 15;
    private int $section = 0;
    private int $sectionStart = 1;
    private array $sectionPages = [];   // Platzhalter => Seitenzahl je Abschnitt

    // Neuer Abschnitt (eigener Nachweis) mit eigener Seitenzählung
    function startSection(): void {
        $this->closeSection();
        $this->AddPage();          // zeichnet noch die Fußzeile des alten Abschnitts
        $this->section++;
        $this->sectionStart = $this->PageNo();
    }
    function closeSection(): void {
        if ($this->section) $this->sectionPages['{sp' . $this->section . '}'] = $this->PageNo() - $this->sectionStart + 1;
    }
    protected function _putpages() {
        $this->closeSection();
        foreach ($this->pages as $n => $content) $this->pages[$n] = strtr($content, $this->sectionPages);
        parent::_putpages();
    }

    function __construct() {
        parent::__construct('P', 'mm', 'A4');
        $this->SetMargins(15, 15, 15);
        $this->SetAutoPageBreak(true, 22);
        $this->AliasNbPages('{nb}');
        $this->SetFont('Helvetica', '', 10);
    }

    static function t(string $s): string {
        $r = @iconv('UTF-8', 'windows-1252//TRANSLIT', $s);
        return $r === false ? mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8') : $r;
    }

    function Header(): void {
        $y = 10;
        if ($this->banner && is_file($this->banner)) {
            [$pw, $ph] = getimagesize($this->banner);
            $w = 180; $h = $w * $ph / max(1, $pw);
            if ($h > $this->bannerMaxH) { $h = $this->bannerMaxH; $w = $h * $pw / max(1, $ph); }
            $x = 15 + (180 - $w) / 2;
            $this->Image($this->banner, $x, $y, $w, $h);
            $this->bannerBottom = $y + $h + 6;
        } else {
            $this->bannerBottom = 15;
        }
        $this->SetY($this->bannerBottom);
        if ($this->repeatHeader && $this->PageNo() > 1) $this->tableHeader();
    }

    function Footer(): void {
        $this->SetY(-16);
        $this->SetDrawColor(200, 200, 200);
        $this->Line(15, $this->GetY(), 195, $this->GetY());
        $this->Ln(1.5);
        $this->SetFont('Helvetica', '', 7.5);
        $this->SetTextColor(110, 110, 110);
        $this->Cell(120, 4, self::t($this->footerText), 0, 0, 'L');
        $this->Cell(60, 4, self::t('Seite ' . ($this->PageNo() - $this->sectionStart + 1) . ' von {sp' . $this->section . '}'), 0, 1, 'R');
        $this->Cell(180, 4, self::t($this->created), 0, 0, 'L');
        $this->SetTextColor(0, 0, 0);
    }

    function fits(float $h): bool { return $this->GetY() + $h <= $this->PageBreakTrigger; }

    function tableHeader(): void {
        $this->SetFont('Helvetica', 'B', 9);
        $this->SetFillColor(232, 238, 236);
        $this->SetDrawColor(190, 200, 196);
        foreach ($this->cols as [$label, $w, $al]) $this->Cell($w, 7, self::t($label), 'TB', 0, $al, true);
        $this->Ln();
        $this->SetFont('Helvetica', '', 9);
    }

    // Anzahl Zeilen, die ein Text in einer MultiCell der Breite $w benötigt
    function nbLines(float $w, string $txt): int {
        $cw = $this->CurrentFont['cw'];
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', $txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] === "\n") $nb--;
        $sep = -1; $i = 0; $j = 0; $l = 0; $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c === "\n") { $i++; $sep = -1; $j = $i; $l = 0; $nl++; continue; }
            if ($c === ' ') $sep = $i;
            $l += $cw[$c] ?? 500;
            if ($l > $wmax) {
                if ($sep === -1) { if ($i === $j) $i++; }
                else $i = $sep + 1;
                $sep = -1; $j = $i; $l = 0; $nl++;
            } else $i++;
        }
        return $nl;
    }

    // Eine Tabellenzeile; $cells: [key => text]; $style: '' | 'sub' | 'total'
    function row(array $cells, string $style = ''): void {
        $lh = 4.6;
        $this->SetFont('Helvetica', $style ? 'B' : '', 9);
        $lines = 1;
        foreach ($this->cols as $k => [$label, $w, $al]) {
            $lines = max($lines, $this->nbLines($w, self::t((string)($cells[$k] ?? ''))));
        }
        $h = $lines * $lh + 2;
        if ($this->GetY() + $h > $this->PageBreakTrigger) {
            $this->AddPage();
        }
        $x = $this->GetX(); $y = $this->GetY();
        if ($style) {
            $this->SetFillColor($style === 'total' ? 214 : 244, $style === 'total' ? 228 : 246, $style === 'total' ? 222 : 245);
            $this->Rect($x, $y, 180, $h, 'F');
        }
        foreach ($this->cols as $k => [$label, $w, $al]) {
            $this->SetXY($x, $y + 1);
            $this->MultiCell($w, $lh, self::t((string)($cells[$k] ?? '')), 0, $al);
            $x += $w;
        }
        $this->SetDrawColor(220, 224, 222);
        $this->Line(15, $y + $h, 195, $y + $h);
        $this->SetXY(15, $y + $h);
    }
}

/**
 * Erzeugt den Stundennachweis.
 * $sections: Liste von ['title' => Fachbereichsname oder '', 'rows' => [entries...]]
 * $opt: person, period, from, to, combined (bool)
 */
function build_nachweis(array $sections, array $opt): string {
    $pdf = new NachweisPDF();
    $pdf->banner = banner_path();
    $pdf->bannerMaxH = (float)setting('pdf_banner_height') ?: 30;
    $pdf->footerText = setting('pdf_footer') ?: setting('org_name');
    $pdf->created = 'Erstellt am ' . date('d.m.Y') . ' mit ' . setting('app_title');
    $pdf->SetTitle(setting('pdf_title') . ' ' . $opt['period'], true);
    $pdf->SetAuthor($opt['person'], true);
    $pdf->SetCreator(setting('app_title'), true);

    $showTimes = setting('pdf_show_times') === '1';
    $showNotes = setting('pdf_show_notes') === '1';
    $monthTotals = setting('pdf_month_totals') === '1';
    $amap = area_map();

    foreach ($sections as $sec) {
        $combined = !empty($opt['combined']);
        $cols = ['day' => ['Datum', 26, 'L']];
        $textW = 180 - 26 - 20 - ($showTimes ? 24 : 0) - ($combined ? 38 : 0);
        $cols['text'] = ['Tätigkeit', $textW, 'L'];
        if ($combined) $cols['area'] = ['Fachbereich', 38, 'L'];
        if ($showTimes) $cols['time'] = ['Uhrzeit', 24, 'L'];
        $cols['hours'] = ['Stunden', 20, 'R'];
        $pdf->cols = $cols;
        $pdf->repeatHeader = false;
        $pdf->startSection();

        // Titelblock
        $pdf->SetFont('Helvetica', 'B', 16);
        $title = setting('pdf_title') . ($sec['title'] !== '' ? ' – ' . $sec['title'] : '');
        $pdf->MultiCell(180, 8, NachweisPDF::t($title), 0, 'L');
        $pdf->Ln(1);
        $pdf->SetFont('Helvetica', '', 10);
        $meta = [
            ['Organisation', setting('org_name')],
            ['Mitarbeiter/in', $opt['person']],
            ['Fachbereich', $sec['title'] !== '' ? $sec['title'] : $sec['subtitle']],
            ['Zeitraum', $opt['period']],
        ];
        foreach ($meta as [$k, $v]) {
            if ($v === '') continue;
            $pdf->SetFont('Helvetica', '', 9.5); $pdf->SetTextColor(100, 100, 100);
            $pdf->Cell(32, 5.5, NachweisPDF::t($k . ':'));
            $pdf->SetTextColor(0, 0, 0); $pdf->SetFont('Helvetica', 'B', 9.5);
            $pdf->MultiCell(148, 5.5, NachweisPDF::t($v), 0, 'L');
        }
        if (setting('pdf_intro') !== '') {
            $pdf->Ln(2);
            $pdf->SetFont('Helvetica', '', 9.5);
            $pdf->MultiCell(180, 5, NachweisPDF::t(setting('pdf_intro')), 0, 'L');
        }
        $pdf->Ln(4);
        $pdf->tableHeader();
        $pdf->repeatHeader = true;

        $total = 0.0; $monthSum = 0.0; $curMonth = null; $count = 0;
        $flushMonth = function () use (&$monthSum, &$curMonth, $pdf) {
            if ($curMonth === null) return;
            [$yy, $mm] = explode('-', $curMonth);
            $pdf->row(['text' => 'Summe ' . MONATE[(int)$mm] . ' ' . $yy, 'hours' => fmt_h($monthSum)], 'sub');
        };
        foreach ($sec['rows'] as $e) {
            $mon = substr($e['day'], 0, 7);
            if ($monthTotals && $curMonth !== null && $mon !== $curMonth) { $flushMonth(); $monthSum = 0.0; }
            $curMonth = $mon;
            $text = $e['text'];
            if (!empty($e['group_name'])) $text .= "\n(Anteil aus Gruppe „" . $e['group_name'] . "“: " . fmt_h($e['total_hours']) . ' h auf ' . $e['share_count'] . ' Fachbereiche)';
            if ($showNotes && $e['note'] !== '') $text .= "\n" . $e['note'];
            $a = $amap[$e['area_id']] ?? null;
            $pdf->row([
                'day' => date('d.m.Y', strtotime($e['day'])),
                'text' => $text,
                'area' => $a ? $a['name'] : '',
                'time' => $e['t_from'] ? $e['t_from'] . '–' . $e['t_to'] : '',
                'hours' => fmt_h($e['hours']),
            ]);
            $total += (float)$e['hours']; $monthSum += (float)$e['hours']; $count++;
        }
        if ($monthTotals && $count) $flushMonth();
        if (!$count) $pdf->row(['text' => 'Keine Einträge im gewählten Zeitraum.']);
        $pdf->row(['text' => 'Gesamtstunden' . ($count ? " ($count Einträge)" : ''), 'hours' => fmt_h($total, false) ?: '0'], 'total');
        $pdf->repeatHeader = false;

        // Unterschriften (abschaltbar; ein leeres Feld wird weggelassen)
        $signs = array_values(array_filter([setting('pdf_sign_left'), setting('pdf_sign_right')], fn($x) => trim($x) !== ''));
        if (!empty($opt['signatures']) && $signs) {
            if (!$pdf->fits(30)) $pdf->AddPage();
            $pdf->Ln(18);
            $y = $pdf->GetY();
            $pdf->SetDrawColor(120, 120, 120);
            $pdf->SetFont('Helvetica', '', 8.5);
            foreach ($signs as $i => $label) {
                $x = 15 + $i * 100;
                $pdf->Line($x, $y, $x + 80, $y);
                $pdf->SetXY($x, $y + 1);
                $pdf->Cell(80, 4, NachweisPDF::t($label));
            }
        }
    }
    return $pdf->Output('S');
}
