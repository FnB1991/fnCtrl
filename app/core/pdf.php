<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/**
 * Small dependency-free PDF writer for Helvetica text and simple vector lines.
 * Coordinates passed to text() use millimetres from the top-left corner.
 */
final class MiniPDF
{
    /** @var array<mixed> */ private array $pages = [];
    private string $content = '';
    private float $w;
    private float $h;
    /** @var array<mixed> */ private array $images = [];
    public function __construct(float $w = 210, float $h = 297)
    {
        $this->w = $w;
        $this->h = $h;
        $this->addPage();
    }
    private function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }
    private function esc(string $s): string
    {
        $s = str_replace('≈', '__APPROX__', $s);
        $s = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s) ?: $s;
        $s = str_replace('__APPROX__', chr(0x88), $s);
        return str_replace(['\\','(',')',"\r","\n"], ['\\\\','\\(','\\)',' ',' '], $s);
    }
    public function addPage(): void
    {
        if ($this->content !== '') {
            $this->pages[] = $this->content;
        } $this->content = '';
    }
    public function repeatCurrentPage(int $copies): void
    {
        if ($copies < 2 || $this->content === '') {
            return;
        }
        $page = $this->content;
        for ($i = 1;$i < $copies;$i++) {
            $this->pages[] = $page;
        }
    }
    public function text(float $x, float $y, string $text, float $size = 9, bool $bold = false, string $align = 'left', float $maxWidth = 0): void
    {
        if ($text === '') {
            return;
        }
        $font = $bold ? 'F2' : 'F1';
        $width = strlen($this->esc($text)) * $size * 0.50;
        while ($maxWidth > 0 && $width > $maxWidth * 72 / 25.4 && $size > 5) {
            $size -= 0.3;
            $width = strlen($this->esc($text)) * $size * 0.50;
        }
        $px = $x * 72 / 25.4;
        if ($align === 'center') {
            $px -= $width / 2;
        } elseif ($align === 'right') {
            $px -= $width;
        }
        $py = ($this->h - $y) * 72 / 25.4;
        $this->content .= "BT /$font ".$this->n($size)." Tf 1 0 0 1 ".$this->n($px)." ".$this->n($py)." Tm (".$this->esc($text).") Tj ET\n";
    }
    /**
     * 2.9.0: text in a colour (RGB 0-1), for the copy marks of a plain-paper CMR.
     * @param array{0:float,1:float,2:float} $rgb
     */
    public function colorText(float $x, float $y, string $text, array $rgb, float $size = 9, bool $bold = false, string $align = 'left'): void
    {
        $this->content .= "q ".$this->n($rgb[0])." ".$this->n($rgb[1])." ".$this->n($rgb[2])." rg\n";
        $this->text($x, $y, $text, $size, $bold, $align);
        $this->content .= "Q\n";
    }
    /**
     * 2.9.0: a filled rectangle in a colour (RGB 0-1).
     * @param array{0:float,1:float,2:float} $rgb
     */
    public function fillRect(float $x, float $y, float $w, float $h, array $rgb): void
    {
        $this->content .= "q ".$this->n($rgb[0])." ".$this->n($rgb[1])." ".$this->n($rgb[2])." rg ".$this->n($x * 72 / 25.4)." ".$this->n(($this->h - $y - $h) * 72 / 25.4)." ".$this->n($w * 72 / 25.4)." ".$this->n($h * 72 / 25.4)." re f Q\n";
    }
    /** 2.9.0: a JPEG image (signature, delivery photo) placed at x/y with width w; the height follows the image ratio */
    public function jpeg(float $x, float $y, float $w, string $bytes, float $maxH = 0): float
    {
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || $info[2] !== IMAGETYPE_JPEG || !in_array($info['channels'] ?? 3, [1, 3], true)) {
            return 0.0;
        }
        $h = $w * $info[1] / max(1, $info[0]);
        if ($maxH > 0 && $h > $maxH) {
            $w = $w * $maxH / $h;
            $h = $maxH;
        }
        $name = 'Im' . (count($this->images) + 1);
        $this->images[] = ['name' => $name, 'width' => $info[0], 'height' => $info[1], 'bytes' => $bytes, 'cs' => ($info['channels'] ?? 3) === 1 ? 'DeviceGray' : 'DeviceRGB'];
        $this->content .= 'q ' . $this->n($w * 72 / 25.4) . ' 0 0 ' . $this->n($h * 72 / 25.4) . ' ' . $this->n($x * 72 / 25.4) . ' ' . $this->n(($this->h - $y - $h) * 72 / 25.4) . ' cm /' . $name . " Do Q\n";
        return $h;
    }
    /** 2.9.0: number of finished pages plus the one being drawn */
    public function pageCount(): int
    {
        return count($this->pages) + ($this->content !== '' ? 1 : 0);
    }
    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.2): void
    {
        $this->content .= $this->n($width)." w ".$this->n($x1 * 72 / 25.4)." ".$this->n(($this->h - $y1) * 72 / 25.4)." m ".$this->n($x2 * 72 / 25.4)." ".$this->n(($this->h - $y2) * 72 / 25.4)." l S\n";
    }
    public function rect(float $x, float $y, float $w, float $h, float $line = 0.2): void
    {
        $this->content .= $this->n($line)." w ".$this->n($x * 72 / 25.4)." ".$this->n(($this->h - $y - $h) * 72 / 25.4)." ".$this->n($w * 72 / 25.4)." ".$this->n($h * 72 / 25.4)." re S\n";
    }
    public function output(string $filename = 'document.pdf'): never
    {
        $pdf = $this->bytes();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="'.basename($filename).'"');
        header('Content-Length: '.strlen($pdf));
        echo $pdf;
        exit;
    }
    /** 2.8.0: the finished document as bytes (e-mail attachment, API download) */
    public function bytes(): string
    {
        if ($this->content !== '') {
            $this->pages[] = $this->content;
            $this->content = '';
        }
        $objs = [];
        $add = function (string $s) use (&$objs): int {
            $objs[] = $s;
            return count($objs);
        };
        $catalog = $add('');
        $pagesObj = $add('');
        $font1 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $font2 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
        $imageRefs = [];
        foreach ($this->images as $im) {
            $im = to_arr($im);
            $obj = $add('<< /Type /XObject /Subtype /Image /Width '.to_str($im['width']).' /Height '.to_str($im['height']).' /ColorSpace /'.to_str($im['cs'] ?? 'DeviceRGB').' /BitsPerComponent 8 /Filter /DCTDecode /Length '.(strlen(to_str($im['bytes'])))." >>\nstream\n".to_str($im['bytes'])."\nendstream");
            $imageRefs[] = '/'.to_str($im['name']).' '.$obj.' 0 R';
        }
        $xobjects = $imageRefs ? '/XObject << '.implode(' ', $imageRefs).' >>' : '';
        $kids = [];
        foreach ($this->pages as $p) {
            $stream = $add('<< /Length '.(strlen(to_str($p)))." >>\nstream\n".to_str($p)."endstream");
            $page = $add('<< /Type /Page /Parent '.$pagesObj.' 0 R /MediaBox [0 0 '.($this->w * 72 / 25.4).' '.($this->h * 72 / 25.4).'] /Resources << /Font << /F1 '.$font1.' 0 R /F2 '.$font2.' 0 R >> '.$xobjects.' >> /Contents '.$stream.' 0 R >>');
            $kids[] = $page.' 0 R';
        }
        $objs[$pagesObj - 1] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        $objs[$catalog - 1] = '<< /Type /Catalog /Pages '.$pagesObj.' 0 R >>';
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$o."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
        for ($i = 1;$i <= count($objs);$i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size ".(count($objs) + 1)." /Root ".$catalog." 0 R >>\nstartxref\n".$xref."\n%%EOF";
        return $pdf;
    }
}
