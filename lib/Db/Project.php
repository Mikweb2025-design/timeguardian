<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method ?string getCode()
 * @method void setCode(?string $code)
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method int getActive()
 * @method void setActive(int $active)
 * @method ?int getCreatedAt()
 * @method void setCreatedAt(?int $createdAt)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class Project extends Entity {
	protected ?string $code = null;
	protected ?string $name = null;
	protected int $active = 1;
	protected ?int $createdAt = null;
	protected ?int $updatedAt = null;

	public function __construct() {
		$this->addType('code', 'string');
		$this->addType('name', 'string');
		$this->addType('active', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function toArray(): array {
		return ['id' => (int)$this->getId(), 'code' => (string)$this->code, 'name' => (string)$this->name, 'active' => $this->active === 1];
	}
}
