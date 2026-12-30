<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/** Takes a period out of another one (sick days out of a vacation). No I/O. */
final class DayCut {
	/**
	 * What is left of [from, to] without [cutFrom, cutTo]: nothing, one part or two parts.
	 * @return list<array{0:string,1:string}>
	 */
	public static function without(string $from, string $to, string $cutFrom, string $cutTo): array {
		if ($cutTo < $from || $cutFrom > $to) {
			return [[$from, $to]];
		}
		$out = [];
		if ($cutFrom > $from) {
			$out[] = [$from, Dates::add($cutFrom, -1)];
		}
		if ($cutTo < $to) {
			$out[] = [Dates::add($cutTo, 1), $to];
		}
		return $out;
	}
}
