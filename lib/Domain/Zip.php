<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Minimal ZIP writer (method "stored", no compression: the content is PDF that is already compressed). No
 * dependency on ext-zip. File names are stored as UTF-8 (general purpose flag bit 11).
 */
final class Zip {
	/** @var list<array{name:string,data:string,crc:int,offset:int,time:int,date:int}> */
	private array $files = [];
	private string $body = '';

	public function __construct(private int $ts = 0) {
	}

	/** safe file name: no path separators, no control characters */
	public static function safeName(string $name): string {
		$n = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '_', $name) ?? '';
		$n = trim($n, " .\t");
		return $n === '' ? 'file' : mb_substr($n, 0, 120);
	}

	public function add(string $name, string $data): void {
		$name = self::safeName($name);
		$used = array_column($this->files, 'name');
		if (in_array($name, $used, true)) {
			$dot = strrpos($name, '.');
			$base = $dot === false ? $name : substr($name, 0, $dot);
			$ext = $dot === false ? '' : substr($name, $dot);
			$i = 2;
			while (in_array($base . '-' . $i . $ext, $used, true)) {
				$i++;
			}
			$name = $base . '-' . $i . $ext;
		}
		$t = $this->ts > 0 ? $this->ts : time();
		$dosTime = ((int)gmdate('H', $t) << 11) | ((int)gmdate('i', $t) << 5) | intdiv((int)gmdate('s', $t), 2);
		$dosDate = ((max(1980, (int)gmdate('Y', $t)) - 1980) << 9) | ((int)gmdate('n', $t) << 5) | (int)gmdate('j', $t);
		$crc = crc32($data);
		$offset = strlen($this->body);
		$this->body .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $dosTime, $dosDate, $crc, strlen($data), strlen($data), strlen($name), 0) . $name . $data;
		$this->files[] = ['name' => $name, 'data' => '', 'crc' => $crc, 'offset' => $offset, 'time' => $dosTime, 'date' => $dosDate, 'size' => strlen($data)];
	}

	public function count(): int {
		return count($this->files);
	}

	public function output(): string {
		$central = '';
		foreach ($this->files as $f) {
			$central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $f['time'], $f['date'], $f['crc'], $f['size'], $f['size'], strlen($f['name']), 0, 0, 0, 0, 0, $f['offset']) . $f['name'];
		}
		$n = count($this->files);
		return $this->body . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($this->body), 0);
	}

	/**
	 * Reads a stored ZIP back (used by the tests and as a self check).
	 * @return array<string,string> name => content
	 */
	public static function read(string $zip): array {
		$out = [];
		$p = 0;
		$len = strlen($zip);
		while ($p + 30 <= $len && substr($zip, $p, 4) === "PK\x03\x04") {
			$h = unpack('Vsig/vver/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen', substr($zip, $p, 30));
			$name = substr($zip, $p + 30, $h['nlen']);
			$data = substr($zip, $p + 30 + $h['nlen'] + $h['xlen'], $h['csize']);
			if ($h['method'] !== 0 || crc32($data) !== $h['crc']) {
				throw new \RuntimeException('bad zip entry ' . $name);
			}
			$out[$name] = $data;
			$p += 30 + $h['nlen'] + $h['xlen'] + $h['csize'];
		}
		return $out;
	}
}
