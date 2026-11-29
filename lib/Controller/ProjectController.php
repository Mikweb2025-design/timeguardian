<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Controller;

use OCA\TimeGuardian\Service\AccessService;
use OCA\TimeGuardian\Service\ConfigService;
use OCA\TimeGuardian\Service\ProjectService;
use OCA\TimeGuardian\Service\UserConfService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Projects / cost centres: everyone in the team reads the active ones, managers maintain the list. */
class ProjectController extends BaseController {
	public function __construct(
		IRequest $request,
		AccessService $access,
		UserConfService $userConf,
		LoggerInterface $logger,
		private ProjectService $projects,
		private ConfigService $config,
	) {
		parent::__construct($request, $access, $userConf, $logger);
	}

	#[NoAdminRequired]
	public function index(string $all = '0'): Response {
		return $this->run(function () use ($all) {
			$uid = $this->access->requireMember();
			$everything = $all === '1' && $this->access->isChef($uid);
			return ['projects' => $this->projects->list(!$everything), 'requireProject' => $this->config->requireProject()];
		});
	}

	#[NoAdminRequired]
	public function create(): Response {
		return $this->run(fn () => ['project' => $this->projects->create($this->access->requireChef(), $this->body())], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function update(int $id): Response {
		return $this->run(fn () => ['project' => $this->projects->update($this->access->requireChef(), $id, $this->body())]);
	}
}
