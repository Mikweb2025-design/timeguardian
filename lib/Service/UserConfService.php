<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\UserConf;
use OCA\TimeGuardian\Db\UserConfMapper;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Messages;
use OCA\TimeGuardian\Domain\RemotePunch;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Vacation;
use OCA\TimeGuardian\Domain\Validator;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/** Per user settings: weekly target, working days, punch mode, language, remote punching, vacation data. Defaults come from the admin settings. */
class UserConfService {
	public function __construct(
		private UserConfMapper $mapper,
		private ConfigService $config,
		private IUserManager $users,
		private IFactory $l10n,
		private AuditService $audit,
	) {
	}

	/** @return array{weeklyMin:int,daysMask:int,mode:string,lang:?string,remoteOk:bool,vacDays:?int,entryDay:?string,exitDay:?string,state:?string} */
	private function shape(?UserConf $c): array {
		return $c === null
			? ['weeklyMin' => $this->config->defaultWeeklyMin(), 'daysMask' => $this->config->defaultDaysMask(), 'mode' => 'simple', 'lang' => null,
				'remoteOk' => false, 'vacDays' => null, 'entryDay' => null, 'exitDay' => null, 'state' => null]
			: ['weeklyMin' => $c->getWeeklyMin(), 'daysMask' => $c->getDaysMask(), 'mode' => $c->getMode(), 'lang' => $c->getLang(),
				'remoteOk' => $c->getRemoteOk() === 1, 'vacDays' => $c->getVacDays(), 'entryDay' => $c->getEntryDay(), 'exitDay' => $c->getExitDay(),
				'state' => ($c->getState() !== null && in_array($c->getState(), Holidays::STATES, true)) ? $c->getState() : null];
	}

	/** @return array{weeklyMin:int,daysMask:int,mode:string,lang:?string,remoteOk:bool,vacDays:?int,entryDay:?string,exitDay:?string,state:?string} */
	public function get(string $uid): array {
		return $this->shape($this->mapper->findByUid($uid));
	}

	/** federal state for the public holidays of this person (own setting, else the company's) */
	public function stateOf(string $uid): string {
		return $this->get($uid)['state'] ?? $this->config->state();
	}

	/** may this person clock in without the kiosk (global switch AND personal switch) */
	public function remoteAllowed(string $uid): bool {
		return RemotePunch::allowed($this->config->remotePunch(), $this->get($uid)['remoteOk']);
	}

	/**
	 * @param list<string> $uids
	 * @return array<string,array{weeklyMin:int,daysMask:int,mode:string,lang:?string}>
	 */
	public function getMany(array $uids): array {
		$rows = $this->mapper->findByUids($uids);
		$out = [];
		foreach ($uids as $uid) {
			$out[$uid] = $this->shape($rows[$uid] ?? null);
		}
		return $out;
	}

	private function row(string $uid): UserConf {
		$c = $this->mapper->findByUid($uid);
		if ($c === null) {
			$c = new UserConf();
			$c->setUid($uid);
			$c->setWeeklyMin($this->config->defaultWeeklyMin());
			$c->setDaysMask($this->config->defaultDaysMask());
			$c->setMode('simple');
			/** @var UserConf $c */
			$c = $this->mapper->insert($c);
		}
		return $c;
	}

	/** user changes their own mode / language */
	public function updateOwn(string $uid, array $in): array {
		$bad = [];
		$c = $this->row($uid);
		if (array_key_exists('mode', $in)) {
			if (Validator::mode($in['mode'])) {
				$c->setMode($in['mode']);
			} else {
				$bad[] = 'mode';
			}
		}
		if (array_key_exists('lang', $in)) {
			if ($in['lang'] === null || $in['lang'] === '') {
				$c->setLang(null);
			} elseif (Validator::lang($in['lang'])) {
				$c->setLang($in['lang']);
			} else {
				$bad[] = 'lang';
			}
		}
		if ($bad !== []) {
			throw new TgException('validation', $bad);
		}
		$this->mapper->update($c);
		return $this->get($uid);
	}

	/**
	 * Manager sets the person settings of somebody: target, working days, remote punching, vacation entitlement,
	 * join/leave dates, federal state. Missing keys keep their value; null clears the optional ones.
	 */
	public function setTarget(string $uid, array $in, ?string $actor = null): array {
		$bad = [];
		$before = $this->get($uid);
		$c = $this->row($uid);
		if (array_key_exists('remoteOk', $in)) {
			$v = $in['remoteOk'];
			if (is_bool($v) || in_array($v, [0, 1, '0', '1'], true)) {
				$c->setRemoteOk($v ? 1 : 0);
			} else {
				$bad[] = 'remoteOk';
			}
		}
		if (array_key_exists('vacDays', $in)) {
			$v = $in['vacDays'];
			if ($v === null || $v === '') {
				$c->setVacDays(null);
			} else {
				if (is_string($v) && ctype_digit($v)) {
					$v = (int)$v;
				}
				(is_int($v) && $v >= 0 && $v <= Vacation::MAX_DAYS) ? $c->setVacDays($v) : $bad[] = 'vacDays';
			}
		}
		foreach (['entryDay' => 'setEntryDay', 'exitDay' => 'setExitDay'] as $k => $set) {
			if (array_key_exists($k, $in)) {
				$v = $in[$k];
				if ($v === null || $v === '') {
					$c->$set(null);
				} elseif (Dates::validDay($v)) {
					$c->$set($v);
				} else {
					$bad[] = $k;
				}
			}
		}
		if ($c->getEntryDay() !== null && $c->getExitDay() !== null && $c->getExitDay() < $c->getEntryDay()) {
			$bad[] = 'exitDay';
		}
		if (array_key_exists('state', $in)) {
			$v = $in['state'];
			if ($v === null || $v === '') {
				$c->setState(null);
			} elseif (is_string($v) && in_array(strtoupper($v), Holidays::STATES, true)) {
				$c->setState(strtoupper($v));
			} else {
				$bad[] = 'state';
			}
		}
		if (array_key_exists('weeklyMin', $in)) {
			$v = Validator::weeklyMin($in['weeklyMin']);
			$v === null ? $bad[] = 'weeklyMin' : $c->setWeeklyMin($v);
		}
		if (array_key_exists('daysMask', $in)) {
			$v = Validator::daysMask($in['daysMask']);
			$v === null ? $bad[] = 'daysMask' : $c->setDaysMask($v);
		}
		if ($bad !== []) {
			throw new TgException('validation', array_values(array_unique($bad)));
		}
		$this->mapper->update($c);
		$after = $this->get($uid);
		if ($actor !== null && $after !== $before) {
			$keys = ['weeklyMin', 'daysMask', 'remoteOk', 'vacDays', 'entryDay', 'exitDay', 'state'];
			$this->audit->log($actor, $uid, 'conf.update', 'conf', null, array_intersect_key($before, array_flip($keys)), array_intersect_key($after, array_flip($keys)));
		}
		return $after;
	}

	/** language for texts addressed to this user: own setting, else the Nextcloud language, else de */
	public function langOf(string $uid): string {
		$c = $this->get($uid)['lang'];
		if ($c !== null && $c !== '') {
			return Messages::lang($c);
		}
		$u = $this->users->get($uid);
		return Messages::lang($u === null ? null : $this->l10n->getUserLanguage($u));
	}

	/** state cache (JSON) used for the live warning dedupe */
	public function stateCache(string $uid): array {
		$c = $this->mapper->findByUid($uid);
		$j = $c === null ? null : json_decode((string)$c->getStateCache(), true);
		return is_array($j) ? $j : [];
	}

	public function saveStateCache(string $uid, array $cache): void {
		$c = $this->row($uid);
		$c->setStateCache(json_encode($cache));
		$this->mapper->update($c);
	}

	public function deleteUser(string $uid): void {
		$this->mapper->deleteByUid($uid);
	}
}
