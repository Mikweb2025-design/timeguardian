<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** 0.11.0: overtime carried into a year, set by a manager (minutes, may be negative, null = not set). */
class Version0004Date20261229000000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('tg_vac_year');
		if ($t->hasColumn('ot_carry')) {
			return null;
		}
		$t->addColumn('ot_carry', Types::INTEGER, ['notnull' => false]);
		return $schema;
	}
}
