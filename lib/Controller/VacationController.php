<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Controller;

use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Service\AccessService;
use OCA\TimeGuardian\Service\UserConfService;
use OCA\TimeGuardian\Service\VacationService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Vacation account: own (or, for managers, of a team member) and the manager's carry-over correction. */
class VacationController extends BaseController {
	public function __construct(
		IRequest $request,
		AccessService $access,
		UserConfService $userConf,
		LoggerInterface $logger,
		private VacationService $vacation,
	) {
		parent::__construct($request, $access, $userConf, $logger);
	}

	#[NoAdminRequired]
	public function show(?string $year = null, ?string $uid = null): Response {
		return $this->run(function () use ($year, $uid) {
			$actor = $this->access->requireMember();
			$target = ($uid === null || $uid === '') ? $actor : $uid;
			$this->access->assertCanView($actor, $target);
			if ($year !== null && $year !== '' && !ctype_digit($year)) {
				throw new TgException('validation', ['year']);
			}
			return ['vacation' => $this->vacation->account($target, ($year === null || $year === '') ? null : (int)$year)];
		});
	}

	#[NoAdminRequired]
	public function setCarry(string $uid): Response {
		return $this->run(function () use ($uid) {
			$actor = $this->access->requireChef();
			if (!$this->access->policy()->canSetTarget($actor, $uid)) {
				throw new TgException('not_found');
			}
			$p = $this->body();
			return ['vacation' => $this->vacation->setCarry($actor, $uid, $p['year'] ?? null, $p['carry'] ?? null)];
		});
	}
}
