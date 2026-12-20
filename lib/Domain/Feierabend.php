<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * "Feierabend calculator": when may today lawfully end, and when is the
 * contract target reached - given today's segments and the ArbZG numbers
 * already configured in Rules / LiveWarnings (no divergent constants here).
 *
 * Pure and deterministic, minutes of one reference day (may exceed 1440 for
 * night shifts, like Rules rows). Pauses already taken count: declared
 * pauseMin per segment plus gaps of Rules::MIN_GAP_BREAK or more (via
 * Rules::dayMap); a running pause counts from its start. The result holds
 * numbers and warning keys only - wording is the client's job.
 *
 * Input segments: list of ['startMin'=>int,'endMin'=>?int,'pauseMin'=>int]
 * (endMin null = still running). $state is working|pause|done|none.
 *
 * @return array{status:string,state:string,netMin:int,pauseMin:int,targetMin:int,creditMin:int,deltaMin:int,deltaContractMin:int,requiredPauseNowMin:int,requiredPauseContractMin:int,breakNeededNowMin:int,breakNeededContractMin:int,earliestMin:?int,contractMin:?int,workRemainingContractMin:int,limitMin:int,progressPct:int,warnings:list<string>}
 */
final class Feierabend {
	public const STATUS_NODATA = 'nodata';
	public const STATUS_LIVE = 'live';
	public const STATUS_FINAL = 'final';

	public const WARN_BREAK_DUE = 'break_due';
	public const WARN_BREAK_SOON = 'break_soon';
	public const WARN_BREAK_TOO_SHORT = 'break_too_short';
	public const WARN_DAY10_NEAR = 'day10_near';
	public const WARN_DAY10_OVER = 'day10_over';
	public const WARN_TARGET_REACHED = 'target_reached';
	public const WARN_TARGET_OVER_LIMIT = 'target_over_limit';

	public const WARNINGS = [self::WARN_BREAK_DUE, self::WARN_BREAK_SOON, self::WARN_BREAK_TOO_SHORT, self::WARN_DAY10_NEAR, self::WARN_DAY10_OVER, self::WARN_TARGET_REACHED, self::WARN_TARGET_OVER_LIMIT];

	/** reference day for the reused Rules::dayMap aggregation */
	private const DAY = '2026-01-05';

	/**
	 * @param list<array{startMin:int,endMin:?int,pauseMin:int}> $segments
	 */
	public static function calculate(array $segments, int $nowMin, int $targetMin, string $state, ?int $pauseSinceMin = null, int $creditMin = 0): array {
		$rows = [];
		$hasOpen = false;
		$closedLastEnd = null;
		foreach ($segments as $sg) {
			$s = (int)($sg['startMin'] ?? 0);
			$e = isset($sg['endMin']) ? (int)$sg['endMin'] : null;
			$p = max(0, (int)($sg['pauseMin'] ?? 0));
			if ($e === null) {
				$hasOpen = true;
				// a running pause clips the working block to the pause start, like StatusService::clip
				$e = ($state === PunchMachine::ON_PAUSE && $pauseSinceMin !== null) ? $pauseSinceMin : $nowMin;
			} elseif ($e > $s) {
				$closedLastEnd = $closedLastEnd === null ? $e : max($closedLastEnd, $e);
			}
			if ($e <= $s) {
				continue;
			}
			$rows[] = ['uid' => 'x', 'day' => self::DAY, 'startMin' => $s, 'endMin' => $e, 'pauseMin' => $p];
		}

		$agg = Rules::dayMap($rows, true)['x'][self::DAY] ?? ['net' => 0, 'pause' => 0, 'first' => 0, 'last' => 0];
		$netNow = max(0, (int)$agg['net']);
		// a running pause counts from its start
		$runningPause = ($state === PunchMachine::ON_PAUSE && $pauseSinceMin !== null) ? max(0, $nowMin - $pauseSinceMin) : 0;
		$pauseNow = max(0, (int)$agg['pause']) + $runningPause;

		$status = $rows === [] ? self::STATUS_NODATA : (!$hasOpen ? self::STATUS_FINAL : self::STATUS_LIVE);
		$finalEndMin = $closedLastEnd ?? (int)$agg['last'];

		$requiredNow = Rules::requiredPause($netNow);
		$finalNetContract = $targetMin > 0 ? max($netNow, $targetMin) : $netNow;
		$requiredContract = Rules::requiredPause($finalNetContract);
		$breakNeededNow = max(0, $requiredNow - $pauseNow);
		$breakNeededContract = max(0, $requiredContract - $pauseNow);
		$workRemaining = $targetMin > 0 ? max(0, $targetMin - $netNow) : 0;

		$earliestMin = null;
		if ($status === self::STATUS_FINAL) {
			$earliestMin = $finalEndMin;
		} elseif ($status === self::STATUS_LIVE && $netNow <= Rules::DAY_LIMIT) {
			$earliestMin = $nowMin + $breakNeededNow;
		}

		$contractMin = null;
		if ($status === self::STATUS_FINAL) {
			$contractMin = $finalEndMin;
		} elseif ($status === self::STATUS_LIVE && $targetMin > 0) {
			$contractMin = $nowMin + $workRemaining + $breakNeededContract;
		}

		$deltaNow = $netNow + $creditMin - $targetMin;
		$deltaContract = $status === self::STATUS_LIVE && $targetMin > 0 ? $finalNetContract + $creditMin - $targetMin : $deltaNow;

		$warnings = [];
		if ($netNow > Rules::DAY_LIMIT) {
			$warnings[] = self::WARN_DAY10_OVER;
		} elseif ($status !== self::STATUS_NODATA && $netNow >= LiveWarnings::DAY10_AT) {
			$warnings[] = self::WARN_DAY10_NEAR;
		}
		if ($targetMin > Rules::DAY_LIMIT) {
			$warnings[] = self::WARN_TARGET_OVER_LIMIT;
		}
		if ($status === self::STATUS_LIVE && $state === PunchMachine::WORKING) {
			if ($pauseNow < $requiredNow) {
				$warnings[] = self::WARN_BREAK_DUE;
			} elseif (($requiredNow === 0 && $netNow <= Rules::BREAK30_AT && Rules::BREAK30_AT - $netNow <= 30 && $pauseNow < Rules::BREAK30_MIN)
				|| ($requiredNow === Rules::BREAK30_MIN && $netNow <= Rules::BREAK45_AT && Rules::BREAK45_AT - $netNow <= 30 && $pauseNow < Rules::BREAK45_MIN)) {
				$warnings[] = self::WARN_BREAK_SOON;
			}
		}
		if ($status === self::STATUS_FINAL && $pauseNow < $requiredNow) {
			$warnings[] = self::WARN_BREAK_TOO_SHORT;
		}
		if ($targetMin > 0 && $netNow >= $targetMin) {
			$warnings[] = self::WARN_TARGET_REACHED;
		}

		$progressBase = $targetMin > 0 ? $targetMin : Rules::DAY_LIMIT;
		$progressPct = $progressBase > 0 ? max(0, min(100, (int)round($netNow * 100 / $progressBase))) : 0;

		return [
			'status' => $status,
			'state' => $state,
			'netMin' => $netNow,
			'pauseMin' => $pauseNow,
			'targetMin' => max(0, $targetMin),
			'creditMin' => max(0, $creditMin),
			'deltaMin' => $deltaNow,
			'deltaContractMin' => $deltaContract,
			'requiredPauseNowMin' => $requiredNow,
			'requiredPauseContractMin' => $requiredContract,
			'breakNeededNowMin' => $breakNeededNow,
			'breakNeededContractMin' => $breakNeededContract,
			'earliestMin' => $earliestMin,
			'contractMin' => $contractMin,
			'workRemainingContractMin' => $workRemaining,
			'limitMin' => Rules::DAY_LIMIT,
			'progressPct' => $progressPct,
			'warnings' => $warnings,
		];
	}
}
