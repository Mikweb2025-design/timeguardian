<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Controller;

use OCA\TimeGuardian\Service\AccessService;
use OCA\TimeGuardian\Service\CoverageService;
use OCA\TimeGuardian\Service\UserConfService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Coverage radar. Managers only; employees and kiosk accounts get 403. */
class CoverageController extends BaseController {
	public function __construct(
		IRequest $request,
		AccessService $access,
		UserConfService $userConf,
		LoggerInterface $logger,
		private CoverageService $coverage,
	) {
		parent::__construct($request, $access, $userConf, $logger);
	}

	#[NoAdminRequired]
	public function index(): Response {
		return $this->answer(fn (string $uid): array => $this->coverage->overview($uid, $this->body()));
	}

	#[NoAdminRequired]
	public function slot(): Response {
		return $this->answer(fn (string $uid): array => $this->coverage->slot($uid, $this->body()));
	}

	/** @param callable(string):array $fn */
	private function answer(callable $fn): Response {
		return $this->run(function () use ($fn) {
			$r = new JSONResponse($fn($this->access->requireChef()));
			$r->addHeader('Cache-Control', 'no-store');
			return $r;
		});
	}
}
