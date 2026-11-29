<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\EmptyContentSecurityPolicy;
use OCP\AppFramework\Http\EmptyFeaturePolicy;
use OCP\AppFramework\Http\Response;

/**
 * A finished, print optimised HTML document (monthly timesheet) outside the Nextcloud layout. It carries no script
 * at all; the policy allows only its own inline style.
 */
class PrintPageResponse extends Response {
	public function __construct(private string $html) {
		parent::__construct(Http::STATUS_OK);
		$this->setContentSecurityPolicy(new EmptyContentSecurityPolicy());
		$this->setFeaturePolicy(new EmptyFeaturePolicy());
		$this->addHeader('Content-Type', 'text/html; charset=utf-8');
		$this->addHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
		$this->addHeader('Referrer-Policy', 'same-origin');
		$this->addHeader('X-Content-Type-Options', 'nosniff');
		$this->addHeader('Cache-Control', 'no-store');
	}

	public function render(): string {
		return $this->html;
	}
}
