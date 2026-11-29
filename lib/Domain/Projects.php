<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Projects / cost centres: validation and the hour reports. An entry stores the project code; the name is looked
 * up for display. Inactive projects stay valid for existing entries but cannot be chosen for new ones.
 */
final class Projects {
	public const MAX = 500;

	/** code: 1..32 characters, letters, digits and . _ - / (as in typical cost centre numbers) */
	public static function validCode(mixed $v): ?string {
		if (!is_string($v)) {
			return null;
		}
		$v = trim($v);
		return preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._\/-]{0,31}$/Du', $v) === 1 ? $v : null;
	}

	public static function validName(mixed $v): ?string {
		$n = Sanitize::text($v ?? '', 64);
		return $n === '' ? null : $n;
	}

	/**
	 * Legacy import: the free text project list of 0.1.x becomes managed projects (code = name, cut to 32).
	 * @param list<string> $names
	 * @return list<array{code:string,name:string}>
	 */
	public static function fromLegacy(array $names): array {
		$out = [];
		$seen = [];
		foreach ($names as $n) {
			$name = Sanitize::text($n, 64);
			if ($name === '') {
				continue;
			}
			$code = mb_substr($name, 0, 32);
			if (self::validCode($code) === null) {
				$code = 'P' . (count($out) + 1);
			}
			if (isset($seen[mb_strtolower($code)])) {
				continue;
			}
			$seen[mb_strtolower($code)] = true;
			$out[] = ['code' => $code, 'name' => $name];
		}
		return $out;
	}

	/**
	 * Net minutes per person and project over closed and running entries (running ones clipped to $now).
	 * @param list<array> $entries rows with uid, project, startTs, endTs, pauseMin
	 * @return array<string,array<string,int>> uid => project code ('' = none) => minutes
	 */
	public static function minutesByPerson(array $entries, int $now): array {
		$o = [];
		foreach ($entries as $e) {
			$p = (string)($e['project'] ?? '');
			$min = max(0, intdiv((int)($e['endTs'] ?? $now) - (int)$e['startTs'], 60) - (int)$e['pauseMin']);
			$o[(string)$e['uid']][$p] = ($o[(string)$e['uid']][$p] ?? 0) + $min;
		}
		return $o;
	}

	/**
	 * Flat report rows sorted by project then person.
	 * @param array<string,array<string,int>> $byPerson
	 * @param array<string,string> $names project code => name
	 * @param array<string,string> $people uid => display name
	 * @return array{rows:list<array{project:string,projectName:string,uid:string,name:string,netMin:int}>,totals:list<array{project:string,projectName:string,netMin:int}>}
	 */
	public static function report(array $byPerson, array $names, array $people): array {
		$rows = [];
		$tot = [];
		foreach ($byPerson as $uid => $per) {
			foreach ($per as $code => $min) {
				if ($min <= 0) {
					continue;
				}
				$code = (string)$code;
				$rows[] = ['project' => $code, 'projectName' => $code === '' ? '' : ($names[$code] ?? $code), 'uid' => (string)$uid, 'name' => $people[$uid] ?? (string)$uid, 'netMin' => $min];
				$tot[$code] = ($tot[$code] ?? 0) + $min;
			}
		}
		usort($rows, static fn ($a, $b) => [$a['project'] === '' ? 1 : 0, $a['project'], $a['name']] <=> [$b['project'] === '' ? 1 : 0, $b['project'], $b['name']]);
		$totals = [];
		foreach ($tot as $code => $min) {
			$code = (string)$code;
			$totals[] = ['project' => $code, 'projectName' => $code === '' ? '' : ($names[$code] ?? $code), 'netMin' => $min];
		}
		usort($totals, static fn ($a, $b) => $b['netMin'] <=> $a['netMin']);
		return ['rows' => $rows, 'totals' => $totals];
	}
}
