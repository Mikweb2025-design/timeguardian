<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Presence;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Tz;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Live presence board for managers (everyone they may see, with absence reasons and the roll call) and, when the
 * administration switched it on, for kiosk accounts (names and a neutral status only).
 */
class PresenceService {
	public function __construct(
		private AccessService $access,
		private StatusService $status,
		private AbsenceMapper $absences,
		private ConfigService $config,
		private ITimeFactory $time,
	) {
	}

	public function board(string $uid): array {
		$chef = $this->access->isChef($uid);
		if (!$chef && !($this->access->canKiosk($uid) && $this->config->kioskBoard())) {
			throw new TgException('forbidden');
		}
		$uids = $chef
			? array_values(array_filter($this->access->memberUids(), fn ($u) => $this->access->policy()->canView($uid, $u)))
			: $this->access->memberUids();
		$now = $this->time->getTime();
		$today = Tz::day($now, $this->config->tz());
		$abs = [];
		foreach ($this->absences->findOverlapping($uids, $today, $today, 'approved') as $a) {
			if ($a->getFlexMin() === null) {
				$abs[(string)$a->getUid()] = (string)$a->getKind();
			}
		}
		$people = [];
		foreach ($uids as $u) {
			$st = $this->status->state($u);
			$people[] = ['uid' => $u, 'name' => $this->access->displayName($u), 'state' => $st['state'], 'since' => $st['since'],
				'pauseSince' => $st['pauseSince'], 'location' => $st['location'], 'absence' => $abs[$u] ?? null];
		}
		$b = Presence::board($people, $chef);
		return $b + ['detailed' => $chef, 'rollCall' => $chef ? count(Presence::rollCall($b)) : null, 'asOf' => Dates::iso($now)];
	}
}
