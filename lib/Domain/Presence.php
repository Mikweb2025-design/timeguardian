<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Live presence board (who is in, on a break, working remotely, absent, gone) and the emergency roll call: the list
 * of people who are physically on site right now. No I/O.
 *
 * Person input: ['uid','name','state','since','pauseSince','location','absence'(kind|null)]
 * Managers get the detailed board; a kiosk account only names and a neutral "absent" (no reason, no uid).
 */
final class Presence {
	public const STATUSES = ['in', 'pause', 'remote', 'absent', 'done', 'out'];

	public static function status(array $p): string {
		$state = (string)($p['state'] ?? PunchMachine::NONE);
		$remote = ($p['location'] ?? null) !== null && $p['location'] !== '';
		if ($state === PunchMachine::WORKING) {
			return $remote ? 'remote' : 'in';
		}
		if ($state === PunchMachine::ON_PAUSE) {
			return 'pause';
		}
		if (($p['absence'] ?? null) !== null) {
			return 'absent';
		}
		return $state === PunchMachine::DONE ? 'done' : 'out';
	}

	/** physically on site: working or on a break, and not clocked in remotely */
	public static function onSite(array $p): bool {
		$s = self::status($p);
		return $s === 'in' || ($s === 'pause' && (($p['location'] ?? null) === null || $p['location'] === ''));
	}

	/**
	 * @param list<array> $people
	 * @return array{counts:array<string,int>,total:int,onSite:int,people:list<array>}
	 */
	public static function board(array $people, bool $detailed): array {
		$counts = array_fill_keys(self::STATUSES, 0);
		$rows = [];
		$onSite = 0;
		foreach ($people as $p) {
			$st = self::status($p);
			$counts[$st]++;
			$site = self::onSite($p);
			if ($site) {
				$onSite++;
			}
			$since = match ($st) {
				'pause' => $p['pauseSince'] ?? $p['since'] ?? null,
				'in', 'remote', 'done' => $p['since'] ?? null,
				default => null,
			};
			$row = [
				'key' => substr(hash('sha256', 'tg-presence|' . (string)$p['uid']), 0, 12),
				'name' => (string)$p['name'],
				'initials' => self::initials((string)$p['name']),
				'status' => $st,
				'since' => $since,
				'onSite' => $site,
			];
			if ($detailed) {
				$row['uid'] = (string)$p['uid'];
				$row['location'] = $p['location'] ?? null;
				$row['absence'] = $p['absence'] ?? null;
			}
			$rows[] = $row;
		}
		$order = array_flip(self::STATUSES);
		usort($rows, static fn ($a, $b) => [$order[$a['status']], mb_strtolower($a['name'])] <=> [$order[$b['status']], mb_strtolower($b['name'])]);
		return ['counts' => $counts, 'total' => count($rows), 'onSite' => $onSite, 'people' => $rows];
	}

	/** @return list<array> the people of a board who must be accounted for in an evacuation */
	public static function rollCall(array $board): array {
		return array_values(array_filter($board['people'], static fn ($r) => $r['onSite'] === true));
	}

	public static function initials(string $name): string {
		$p = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
		if ($p === []) {
			return '?';
		}
		$a = mb_substr($p[0], 0, 1);
		$b = count($p) > 1 ? mb_substr($p[count($p) - 1], 0, 1) : '';
		return mb_strtoupper($a . $b);
	}
}
