<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Migration;

use Closure;
use OCA\TimeGuardian\AppInfo\Application;
use OCA\TimeGuardian\Domain\Projects;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.2.0: remote punching (location of an entry, per person switch), vacation account (entitlement, join/leave
 * dates, per person federal state, carry-over corrections), managed projects / cost centres, month sign-off.
 * Existing data stays as it is: new columns are nullable or have defaults, the free text project list of 0.1.x is
 * imported into tg_project (code = name).
 */
class Version0003Date20261129000000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		$entry = $schema->getTable('tg_entry');
		if (!$entry->hasColumn('location')) {
			$entry->addColumn('location', Types::STRING, ['notnull' => false, 'length' => 16]);
			$changed = true;
		}

		$conf = $schema->getTable('tg_user_conf');
		$cols = [
			'remote_ok' => [Types::SMALLINT, ['notnull' => true, 'default' => 0]],
			'vac_days' => [Types::INTEGER, ['notnull' => false]],
			'entry_day' => [Types::STRING, ['notnull' => false, 'length' => 10]],
			'exit_day' => [Types::STRING, ['notnull' => false, 'length' => 10]],
			'state' => [Types::STRING, ['notnull' => false, 'length' => 2]],
		];
		foreach ($cols as $name => [$type, $opt]) {
			if (!$conf->hasColumn($name)) {
				$conf->addColumn($name, $type, $opt);
				$changed = true;
			}
		}

		if (!$schema->hasTable('tg_project')) {
			$t = $schema->createTable('tg_project');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['code'], 'tg_project_code');
			$changed = true;
		}

		if (!$schema->hasTable('tg_vac_year')) {
			$t = $schema->createTable('tg_vac_year');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('year', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('carry', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('updated_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['uid', 'year'], 'tg_vacyear_uid_year');
			$changed = true;
		}

		if (!$schema->hasTable('tg_signoff')) {
			$t = $schema->createTable('tg_signoff');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('ym', Types::STRING, ['notnull' => true, 'length' => 7]);
			$t->addColumn('confirmed_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('confirmed_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('approved_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('approved_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('reopened_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('reopened_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$t->addColumn('reopen_reason', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['uid', 'ym'], 'tg_signoff_uid_ym');
			$t->addIndex(['ym'], 'tg_signoff_ym');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	/** imports the free text project list of 0.1.x (app config "projects") once */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$raw = $this->appConfig->getValueString(Application::APP_ID, 'projects', '');
		if ($raw === '') {
			return;
		}
		$names = json_decode($raw, true);
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('tg_project');
		$res = $qb->executeQuery();
		$existing = (int)$res->fetchOne();
		$res->closeCursor();
		if ($existing === 0 && is_array($names)) {
			$now = time();
			foreach (Projects::fromLegacy(array_values(array_filter($names, 'is_string'))) as $p) {
				$ins = $this->db->getQueryBuilder();
				$ins->insert('tg_project')->values([
					'code' => $ins->createNamedParameter($p['code']),
					'name' => $ins->createNamedParameter($p['name']),
					'active' => $ins->createNamedParameter(1, IQueryBuilder::PARAM_INT),
					'created_at' => $ins->createNamedParameter($now, IQueryBuilder::PARAM_INT),
					'updated_at' => $ins->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				])->executeStatement();
				if ($p['code'] !== $p['name']) {
					$up = $this->db->getQueryBuilder();
					$up->update('tg_entry')->set('project', $up->createNamedParameter($p['code']))
						->where($up->expr()->eq('project', $up->createNamedParameter($p['name'])))->executeStatement();
				}
			}
			$output->info('TimeGuardian: imported the project list as managed projects');
		}
		$this->appConfig->deleteKey(Application::APP_ID, 'projects');
	}
}
