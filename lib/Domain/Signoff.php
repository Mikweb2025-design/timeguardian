<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Month sign-off: the employee confirms the timesheet, a manager approves it. An approved month is locked: own
 * bookings and absences of that month can no longer be changed directly, a correction request is needed, and
 * approving that correction reopens the month. Every step is written to the append-only audit log.
 *
 * Row: ['confirmedBy','confirmedAt','approvedBy','approvedAt','reopenedBy','reopenedAt','reopenReason'] (times unix) or null.
 */
final class Signoff {
	public const OPEN = 'open';
	public const CONFIRMED = 'confirmed';
	public const APPROVED = 'approved';

	public static function state(?array $row): string {
		if ($row === null) {
			return self::OPEN;
		}
		if (!empty($row['approvedAt'])) {
			return self::APPROVED;
		}
		return !empty($row['confirmedAt']) ? self::CONFIRMED : self::OPEN;
	}

	public static function locked(?array $row): bool {
		return self::state($row) === self::APPROVED;
	}

	public static function validYm(mixed $ym): bool {
		return Dates::monthRange($ym) !== null;
	}

	/** the month is over (sign-off only for finished months) */
	public static function ended(string $ym, string $today): bool {
		$r = Dates::monthRange($ym);
		return $r !== null && $today > $r[1];
	}

	/** @throws TgException */
	public static function assertCanConfirm(?array $row, string $ym, string $today, bool $hasOpenEntry): void {
		if (!self::ended($ym, $today)) {
			throw new TgException('month_not_ended');
		}
		if ($hasOpenEntry) {
			throw new TgException('month_open_entry');
		}
		$st = self::state($row);
		if ($st !== self::OPEN) {
			throw new TgException('already_decided', [], ['state' => $st]);
		}
	}

	/** a manager may approve with or without the employee's confirmation; the sheet shows which */
	public static function assertCanApprove(?array $row, string $ym, string $today, bool $hasOpenEntry): void {
		if (!self::ended($ym, $today)) {
			throw new TgException('month_not_ended');
		}
		if ($hasOpenEntry) {
			throw new TgException('month_open_entry');
		}
		if (self::state($row) === self::APPROVED) {
			throw new TgException('already_decided', [], ['state' => self::APPROVED]);
		}
	}

	public static function assertCanReopen(?array $row): void {
		if (self::state($row) === self::OPEN) {
			throw new TgException('invalid_transition', [], ['state' => self::OPEN]);
		}
	}

	/**
	 * Months touched by a change of [$fromDay, $toDay].
	 * @return list<string>
	 */
	public static function months(string $fromDay, string $toDay): array {
		$out = [];
		for ($ym = substr($fromDay, 0, 7); $ym <= substr($toDay, 0, 7); $ym = self::nextYm($ym)) {
			$out[] = $ym;
		}
		return $out;
	}

	public static function nextYm(string $ym): string {
		$y = (int)substr($ym, 0, 4);
		$m = (int)substr($ym, 5, 2) + 1;
		if ($m > 12) {
			$m = 1;
			$y++;
		}
		return sprintf('%04d-%02d', $y, $m);
	}

	/** @param list<string> $lockedMonths @throws TgException month_locked */
	public static function assertUnlocked(array $lockedMonths, string $fromDay, string $toDay): void {
		foreach (self::months($fromDay, $toDay) as $ym) {
			if (in_array($ym, $lockedMonths, true)) {
				throw new TgException('month_locked', [], ['ym' => $ym]);
			}
		}
	}

	/** API view; names are resolved by the caller */
	public static function view(string $uid, string $ym, ?array $row): array {
		return [
			'uid' => $uid,
			'ym' => $ym,
			'state' => self::state($row),
			'confirmedBy' => $row['confirmedBy'] ?? null,
			'confirmedAt' => isset($row['confirmedAt']) && $row['confirmedAt'] ? Dates::iso((int)$row['confirmedAt']) : null,
			'approvedBy' => $row['approvedBy'] ?? null,
			'approvedAt' => isset($row['approvedAt']) && $row['approvedAt'] ? Dates::iso((int)$row['approvedAt']) : null,
			'reopenedBy' => $row['reopenedBy'] ?? null,
			'reopenedAt' => isset($row['reopenedAt']) && $row['reopenedAt'] ? Dates::iso((int)$row['reopenedAt']) : null,
			'reopenReason' => $row['reopenReason'] ?? null,
			'locked' => self::locked($row),
		];
	}
}
