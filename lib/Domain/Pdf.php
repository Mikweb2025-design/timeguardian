<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Minimal PDF 1.4 writer without dependencies: A4 pages, the standard fonts Helvetica and Helvetica-Bold
 * (WinAnsiEncoding, so German umlauts, § and the en dash work), text, lines, rectangles and grey/colour fills.
 * Coordinates are in millimetres from the top left corner of the page. Enough for printable forms such as the
 * monthly timesheet; not a general layout engine.
 */
final class Pdf {
	public const W = 210.0;
	public const H = 297.0;
	private const K = 72 / 25.4; // points per millimetre

	/** @var list<string> content stream of every page */
	private array $pages = [];
	private string $cur = '';
	private string $font = 'F1';
	private float $size = 10.0;
	private string $title;
	private string $author;
	private int $created;

	public function __construct(string $title = '', string $author = '', ?int $createdTs = null) {
		$this->title = $title;
		$this->author = $author;
		$this->created = $createdTs ?? time();
	}

	public function addPage(): void {
		if ($this->cur !== '' || $this->pages !== []) {
			$this->pages[] = $this->cur;
		}
		$this->cur = '';
	}

	public function pageCount(): int {
		return count($this->pages) + 1;
	}

	public function setFont(bool $bold, float $size): void {
		$this->font = $bold ? 'F2' : 'F1';
		$this->size = $size;
	}

	private static function n(float $v): string {
		$s = number_format($v, 2, '.', '');
		return rtrim(rtrim($s, '0'), '.') ?: '0';
	}

	private function x(float $mm): string {
		return self::n($mm * self::K);
	}

	private function y(float $mm): string {
		return self::n((self::H - $mm) * self::K);
	}

	/** RGB 0..1 for strokes and fills */
	public function setColor(float $r, float $g, float $b): void {
		$this->cur .= self::n($r) . ' ' . self::n($g) . ' ' . self::n($b) . " rg\n" . self::n($r) . ' ' . self::n($g) . ' ' . self::n($b) . " RG\n";
	}

	public function setLineWidth(float $mm): void {
		$this->cur .= self::n($mm * self::K) . " w\n";
	}

	public function line(float $x1, float $y1, float $x2, float $y2): void {
		$this->cur .= $this->x($x1) . ' ' . $this->y($y1) . ' m ' . $this->x($x2) . ' ' . $this->y($y2) . " l S\n";
	}

	/** $style: 'S' stroke, 'F' fill, 'B' both */
	public function rect(float $x, float $y, float $w, float $h, string $style = 'S'): void {
		$op = ['S' => 'S', 'F' => 'f', 'B' => 'B'][$style] ?? 'S';
		$this->cur .= $this->x($x) . ' ' . $this->y($y + $h) . ' ' . self::n($w * self::K) . ' ' . self::n($h * self::K) . ' re ' . $op . "\n";
	}

	/**
	 * Text with its baseline at ($x, $y). $align: L, R (x is the right edge) or C (x is the centre).
	 */
	public function text(float $x, float $y, string $s, string $align = 'L'): void {
		$enc = self::encode($s);
		if ($align === 'R') {
			$x -= $this->widthOfEncoded($enc);
		} elseif ($align === 'C') {
			$x -= $this->widthOfEncoded($enc) / 2;
		}
		$this->cur .= 'BT /' . $this->font . ' ' . self::n($this->size) . ' Tf ' . $this->x($x) . ' ' . $this->y($y) . ' Td (' . self::escape($enc) . ") Tj ET\n";
	}

	/** text cut to $maxW millimetres (with an ellipsis) */
	public function textFit(float $x, float $y, string $s, float $maxW, string $align = 'L'): void {
		$this->text($x, $y, $this->fit($s, $maxW), $align);
	}

	public function fit(string $s, float $maxW): string {
		if ($this->width($s) <= $maxW) {
			return $s;
		}
		$chars = mb_str_split($s);
		while ($chars !== [] && $this->width(implode('', $chars) . '…') > $maxW) {
			array_pop($chars);
		}
		return implode('', $chars) . '…';
	}

	/**
	 * Wraps $s to lines of at most $maxW millimetres in the current font.
	 * @return list<string>
	 */
	public function wrap(string $s, float $maxW): array {
		$out = [];
		foreach (preg_split('/\r?\n/', $s) ?: [] as $para) {
			$line = '';
			foreach (preg_split('/\s+/', trim($para)) ?: [] as $word) {
				$try = $line === '' ? $word : $line . ' ' . $word;
				if ($line !== '' && $this->width($try) > $maxW) {
					$out[] = $line;
					$line = $word;
				} else {
					$line = $try;
				}
			}
			$out[] = $line;
		}
		return $out;
	}

	/** width of a UTF-8 string in millimetres in the current font */
	public function width(string $s): float {
		return $this->widthOfEncoded(self::encode($s));
	}

	private function widthOfEncoded(string $enc): float {
		$w = 0;
		$bold = $this->font === 'F2';
		$len = strlen($enc);
		for ($i = 0; $i < $len; $i++) {
			$w += self::charWidth(ord($enc[$i]), $bold);
		}
		return $w * $this->size / 1000 / self::K;
	}

	/** UTF-8 to Windows-1252 (WinAnsiEncoding); characters outside become '?' */
	public static function encode(string $s): string {
		$s = str_replace(["\r", "\n", "\t"], ' ', $s);
		$out = '';
		foreach (mb_str_split($s) as $ch) {
			if (strlen($ch) === 1) {
				$out .= ord($ch) >= 32 ? $ch : ' ';
				continue;
			}
			$c = self::CP1252[$ch] ?? null;
			if ($c === null) {
				$cp = mb_ord($ch, 'UTF-8');
				$c = ($cp >= 0xA0 && $cp <= 0xFF) ? chr($cp) : '?';
			}
			$out .= $c;
		}
		return $out;
	}

	public static function escape(string $s): string {
		return strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
	}

	/** characters of Windows-1252 0x80..0x9F that differ from Latin-1 */
	private const CP1252 = [
		'€' => "\x80", '‚' => "\x82", 'ƒ' => "\x83", '„' => "\x84", '…' => "\x85", '†' => "\x86", '‡' => "\x87", 'ˆ' => "\x88", '‰' => "\x89",
		'Š' => "\x8A", '‹' => "\x8B", 'Œ' => "\x8C", 'Ž' => "\x8E", '‘' => "\x91", '’' => "\x92", '“' => "\x93", '”' => "\x94", '•' => "\x95",
		'–' => "\x96", '—' => "\x97", '˜' => "\x98", '™' => "\x99", 'š' => "\x9A", '›' => "\x9B", 'œ' => "\x9C", 'ž' => "\x9E", 'Ÿ' => "\x9F",
		'−' => '-', '→' => '>', '✓' => 'x', '⚠' => '!',
	];

	/** Helvetica / Helvetica-Bold widths (1/1000 em) for ASCII 32..126 */
	private const W_REG = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
		278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667,
		944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500,
		278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
	private const W_BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
		333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667,
		944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556,
		333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];
	/** accented Latin-1 letters measured like their base letter */
	private const BASE = "\xC0\xC1\xC2\xC3\xC4\xC5\xC7\xC8\xC9\xCA\xCB\xCC\xCD\xCE\xCF\xD1\xD2\xD3\xD4\xD5\xD6\xD8\xD9\xDA\xDB\xDC\xDD\xE0\xE1\xE2\xE3\xE4\xE5\xE7\xE8\xE9\xEA\xEB\xEC\xED\xEE\xEF\xF1\xF2\xF3\xF4\xF5\xF6\xF8\xF9\xFA\xFB\xFC\xFD\xFF";
	private const BASE_TO = 'AAAAAACEEEEIIIINOOOOOOUUUUYaaaaaaceeeeiiiinoooooouuuuyy';

	private static function charWidth(int $c, bool $bold): int {
		if ($c >= 32 && $c <= 126) {
			return ($bold ? self::W_BOLD : self::W_REG)[$c - 32];
		}
		$p = strpos(self::BASE, chr($c));
		if ($p !== false) {
			return self::charWidth(ord(self::BASE_TO[$p]), $bold);
		}
		return match ($c) {
			0xDF => 611, 0x96 => 556, 0x97 => 1000, 0x85 => 1000, 0xB7, 0x92, 0x91 => 278, 0xB0 => 400, 0x84, 0x93, 0x94 => $bold ? 500 : 333,
			default => 556,
		};
	}

	/** the finished document */
	public function output(bool $compress = true): string {
		$pages = $this->pages;
		$pages[] = $this->cur;
		$compress = $compress && function_exists('gzcompress');
		$n = count($pages);
		// object numbers: 1 catalog, 2 pages, 3 F1, 4 F2, 5 info, then per page: page object, content object
		$objs = [];
		$kids = [];
		for ($i = 0; $i < $n; $i++) {
			$kids[] = (6 + 2 * $i) . ' 0 R';
		}
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
		$objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$objs[5] = '<< /Title (' . self::escape(self::encode($this->title)) . ') /Author (' . self::escape(self::encode($this->author)) . ') /Producer (TimeGuardian)'
			. ' /CreationDate (D:' . gmdate('YmdHis', $this->created) . "Z) >>";
		$mb = '[0 0 ' . self::n(self::W * self::K) . ' ' . self::n(self::H * self::K) . ']';
		foreach ($pages as $i => $content) {
			$p = 6 + 2 * $i;
			$objs[$p] = '<< /Type /Page /Parent 2 0 R /MediaBox ' . $mb . ' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($p + 1) . ' 0 R >>';
			$data = $compress ? (string)gzcompress($content) : $content;
			$objs[$p + 1] = '<< /Length ' . strlen($data) . ($compress ? ' /Filter /FlateDecode' : '') . " >>\nstream\n" . $data . "\nendstream";
		}
		$out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = [];
		ksort($objs);
		foreach ($objs as $num => $body) {
			$offsets[$num] = strlen($out);
			$out .= $num . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen($out);
		$count = count($objs) + 1;
		$out .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
		for ($i = 1; $i < $count; $i++) {
			$out .= sprintf('%010d 00000 n ', $offsets[$i]) . "\n";
		}
		$out .= "trailer\n<< /Size " . $count . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $out;
	}
}
