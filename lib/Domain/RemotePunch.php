<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Clocking in without the kiosk QR code (home office, at a customer, on a business trip). Off by default: a manager
 * switches it on globally AND for each person. Authentication stays the same (paired device token or a logged in
 * session), only the scanned code is replaced by a declared location. All ArbZG rules apply unchanged.
 */
final class RemotePunch {
	public const LOCATIONS = ['home', 'customer', 'trip'];
	/** remote punches per person and hour (on top of the device limit and the 2 minute gap) */
	public const LIMIT_PER_HOUR = 12;

	public static function allowed(bool $globalOn, bool $personOn): bool {
		return $globalOn && $personOn;
	}

	/** @return string|null|false location, null = not given, false = invalid */
	public static function location(mixed $v): string|null|false {
		if ($v === null || $v === '') {
			return null;
		}
		return (is_string($v) && in_array($v, self::LOCATIONS, true)) ? $v : false;
	}

	/**
	 * Decides how a punch is authorised.
	 * - with a kiosk code: a normal scan (any location field is ignored)
	 * - without a code, for an action that needs one ('in' or the toggle that resolves to 'in'): only as a remote
	 *   punch, which must be allowed and must name a valid location
	 * - other actions (pause, resume, out, switch) never need a code; the location of the running entry is kept
	 * @return array{remote:bool,location:?string}
	 * @throws TgException code_required | disabled | validation(location)
	 */
	public static function authorise(bool $hasCode, bool $needsCode, bool $remoteRequested, mixed $location, bool $globalOn, bool $personOn): array {
		if ($hasCode || !$needsCode) {
			return ['remote' => false, 'location' => null];
		}
		if (!$remoteRequested) {
			throw new TgException('code_required');
		}
		if (!self::allowed($globalOn, $personOn)) {
			throw new TgException('remote_disabled');
		}
		$loc = self::location($location);
		if ($loc === null || $loc === false) {
			throw new TgException('validation', ['location']);
		}
		return ['remote' => true, 'location' => $loc];
	}

	public static function checkRate(int $remoteLastHour): void {
		if ($remoteLastHour >= self::LIMIT_PER_HOUR) {
			throw new TgException('rate_limited');
		}
	}
}
