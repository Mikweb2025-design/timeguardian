<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Controller;

use OCA\TimeGuardian\Service\AccessService;
use OCA\TimeGuardian\Service\HeadroomService;
use OCA\TimeGuardian\Service\UserConfService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Headroom of the logged in person (no uid parameter) and, for managers only, the team they may see anyway. */
class HeadroomController extends BaseController {
	public function __construct(
		IRequest $request,
		AccessService $access,
		UserConfService $userConf,
		LoggerInterface $logger,
		private HeadroomService $headroom,
	) {
		parent::__construct($request, $access, $userConf, $logger);
	}

	#[NoAdminRequired]
	public function index(): Response {
		return $this->run(fn () => $this->headroom->own($this->access->requireMember()));
	}

	#[NoAdminRequired]
	public function team(): Response {
		return $this->run(function () {
			$r = new JSONResponse($this->headroom->team($this->access->requireChef()));
			$r->addHeader('Cache-Control', 'no-store');
			return $r;
		});
	}
}
