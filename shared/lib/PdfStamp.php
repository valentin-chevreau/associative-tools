<?php
declare(strict_types=1);

/**
 * shared/lib/PdfStamp.php — tampon de l'association sur un PDF dérivé de TuPdf.
 * Données : suite_stamp_data() (shared/stamp.php). Même rendu que les PDF du module Documents.
 */
trait PdfStamp
{
    private bool $stampOn = false;
    private float $stampScale = 1.0;
    private ?string $stampImg = null;
    /** @var string[] */
    private array $stampLines = [];

    /** @param array{img:?string,lines:string[],scale:float}|null $data */
    protected function initStamp(?array $data): void
    {
        if (!$data) return;
        $this->stampOn = true;
        $this->stampScale = (float)$data['scale'];
        $this->stampLines = $data['lines'];
        $img = $data['img'];
        $this->stampImg = ($img !== null && in_array(strtolower(pathinfo($img, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'gif'], true)) ? $img : null;
    }

    /** Dimensions du tampon (mm). */
    protected function stampSize(): array { return [44.0 * $this->stampScale, max(22.0, 5.0 + 3.4 * count($this->stampLines)) * $this->stampScale]; }

    /** Tampon (image téléversée ou tampon vectoriel généré avec effet encre), coin supérieur gauche en (x, y). */
    protected function stamp(float $x, float $y): void
    {
        if (!$this->stampOn) return;
        [$w, $h] = $this->stampSize();
        if ($this->stampImg !== null) {
            [$iw, $ih] = getimagesize($this->stampImg) ?: [1, 1];
            $sc = min($w / $iw, $h / $ih);
            $this->Image($this->stampImg, $x + ($w - $iw * $sc) / 2, $y + ($h - $ih * $sc) / 2, $iw * $sc, $ih * $sc);
            return;
        }
        if (!$this->stampLines) return;
        $cx = $x + $w / 2; $cy = $y + $h / 2;
        $a = deg2rad(-4); $c = cos($a); $s = sin($a);
        $ox = $cx * $this->k; $oy = ($this->h - $cy) * $this->k;
        $this->_out(sprintf('q %.5F %.5F %.5F %.5F %.2F %.2F cm 1 0 0 1 %.2F %.2F cm', $c, $s, -$s, $c, $ox, $oy, -$ox, -$oy));
        $this->SetDrawColor(31, 58, 138); $this->SetTextColor(31, 58, 138); $this->SetFillColor(31, 58, 138);
        // Bords : deux passes légèrement décalées, d'opacité différente (encre irrégulière)
        $this->setAlpha(0.55); $this->SetLineWidth(0.7);  $this->Rect($x + 0.12, $y - 0.08, $w, $h, 'D');
        $this->setAlpha(0.85); $this->SetLineWidth(0.45); $this->Rect($x, $y, $w, $h, 'D');
        $this->setAlpha(0.75); $this->SetLineWidth(0.18); $this->Rect($x + 1.2, $y + 1.2, $w - 2.4, $h - 2.4, 'D');
        // Texte
        $this->setAlpha(0.88);
        $n = count($this->stampLines);
        $slot = ($h - 4.0) / max(3, $n);
        foreach ($this->stampLines as $i => $line) {
            $pt = $i === 0 ? 8.5 * $this->stampScale : 6.0 * $this->stampScale;
            $style = $i === 0 ? 'B' : '';
            $this->SetFont('LS', $style, $pt);
            while ($pt > 3.5 && $this->GetStringWidth($line) > $w - 5) { $pt -= 0.3; $this->SetFont('LS', $style, $pt); }
            $this->Text($cx - $this->GetStringWidth($line) / 2, $y + 2.0 + $slot * ($i + 0.75) + ($n < 3 ? $slot / 2 : 0), $line);
        }
        // Grains d'encre déterministes
        $seed = crc32(implode('|', $this->stampLines));
        $this->setAlpha(0.35);
        for ($i = 0; $i < 28; $i++) {
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff; $px = $x + 1 + ($seed % 1000) / 1000 * ($w - 2);
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff; $py = $y + 1 + ($seed % 1000) / 1000 * ($h - 2);
            $this->Rect($px, $py, 0.28, 0.28, 'F');
        }
        $this->_out('Q');
        $this->SetDrawColor(0, 0, 0); $this->SetTextColor(0, 0, 0); $this->SetFillColor(0, 0, 0); $this->SetLineWidth(0.2);
    }
}
