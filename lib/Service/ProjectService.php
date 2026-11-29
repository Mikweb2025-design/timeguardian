<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\Project;
use OCA\TimeGuardian\Db\ProjectMapper;
use OCA\TimeGuardian\Domain\Projects;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;

/** Projects / cost centres maintained by managers. Entries store the code. */
class ProjectService {
	/** @var list<Project>|null */
	private ?array $cache = null;

	public function __construct(
		private ProjectMapper $mapper,
		private AuditService $audit,
		private ITimeFactory $time,
	) {
	}

	/** @return list<Project> */
	private function all(): array {
		return $this->cache ??= $this->mapper->findAll();
	}

	/** @return list<array{id:int,code:string,name:string,active:bool}> */
	public function list(bool $activeOnly): array {
		$out = [];
		foreach ($this->all() as $p) {
			if (!$activeOnly || $p->getActive() === 1) {
				$out[] = $p->toArray();
			}
		}
		return $out;
	}

	/** codes that may be chosen for new bookings (empty = no projects defined: free text stays allowed) */
	public function allowedCodes(): array {
		return array_column($this->list(true), 'code');
	}

	/** @return array<string,string> code => name of every project (also inactive ones, for reports) */
	public function names(): array {
		$out = [];
		foreach ($this->all() as $p) {
			$out[(string)$p->getCode()] = (string)$p->getName();
		}
		return $out;
	}

	/**
	 * Resolves a project given by code (or by name) for a booking.
	 * @param ?string $keep a project the booking already has: stays valid even when it was deactivated since
	 * @return string|null|false code, null = none, false = not allowed
	 */
	public function resolve(mixed $v, ?string $keep = null): string|null|false {
		if ($v === null || $v === '') {
			return null;
		}
		if (!is_string($v)) {
			return false;
		}
		$v = trim($v);
		if ($keep !== null && $v === $keep) {
			return $keep;
		}
		$active = $this->list(true);
		if ($active === []) {
			// no managed projects: free text as in 0.1.x
			return Validator::project($v, []);
		}
		foreach ($active as $p) {
			if ($p['code'] === $v) {
				return $p['code'];
			}
		}
		foreach ($active as $p) {
			if (mb_strtolower($p['code']) === mb_strtolower($v) || mb_strtolower($p['name']) === mb_strtolower($v)) {
				return $p['code'];
			}
		}
		return false;
	}

	public function hasActive(): bool {
		return $this->allowedCodes() !== [];
	}

	private function codeTaken(string $code, ?int $exceptId): bool {
		foreach ($this->all() as $p) {
			if (mb_strtolower((string)$p->getCode()) === mb_strtolower($code) && (int)$p->getId() !== $exceptId) {
				return true;
			}
		}
		return false;
	}

	public function create(string $actor, array $in): array {
		$code = Projects::validCode($in['code'] ?? null);
		$name = Projects::validName($in['name'] ?? ($in['code'] ?? null));
		$bad = [];
		if ($code === null) {
			$bad[] = 'code';
		} elseif ($this->codeTaken($code, null)) {
			$bad[] = 'code_taken';
		}
		if ($name === null) {
			$bad[] = 'name';
		}
		if (count($this->all()) >= Projects::MAX) {
			$bad[] = 'range';
		}
		if ($bad !== []) {
			throw new TgException('validation', $bad);
		}
		$now = $this->time->getTime();
		$p = new Project();
		$p->setCode($code);
		$p->setName($name);
		$p->setActive(array_key_exists('active', $in) && !$in['active'] ? 0 : 1);
		$p->setCreatedAt($now);
		$p->setUpdatedAt($now);
		/** @var Project $p */
		$p = $this->mapper->insert($p);
		$this->cache = null;
		$this->audit->log($actor, $actor, 'project.create', 'project', (int)$p->getId(), null, $p->toArray());
		return $p->toArray();
	}

	/** name and active flag can change; the code is fixed once entries refer to it */
	public function update(string $actor, int $id, array $in): array {
		try {
			$p = $this->mapper->find($id);
		} catch (DoesNotExistException) {
			throw new TgException('not_found');
		}
		$before = $p->toArray();
		$bad = [];
		if (array_key_exists('name', $in)) {
			$n = Projects::validName($in['name']);
			$n === null ? $bad[] = 'name' : $p->setName($n);
		}
		if (array_key_exists('active', $in)) {
			$a = $in['active'];
			if (is_bool($a) || in_array($a, [0, 1, '0', '1'], true)) {
				$p->setActive($a ? 1 : 0);
			} else {
				$bad[] = 'active';
			}
		}
		if ($bad !== []) {
			throw new TgException('validation', $bad);
		}
		$p->setUpdatedAt($this->time->getTime());
		$this->mapper->update($p);
		$this->cache = null;
		$this->audit->log($actor, $actor, 'project.update', 'project', $id, $before, $p->toArray());
		return $p->toArray();
	}
}
