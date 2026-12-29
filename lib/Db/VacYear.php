<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Carry-over of one person into one year, set by a manager: vacation days (carry) and overtime minutes (otCarry).
 *
 * @method ?string getUid()
 * @method void setUid(?string $uid)
 * @method ?int getYear()
 * @method void setYear(?int $year)
 * @method ?int getCarry()
 * @method void setCarry(?int $carry)
 * @method ?int getOtCarry()
 * @method void setOtCarry(?int $otCarry)
 * @method ?string getUpdatedBy()
 * @method void setUpdatedBy(?string $updatedBy)
 * @method ?int getUpdatedAt()
 * @method void setUpdatedAt(?int $updatedAt)
 */
class VacYear extends Entity {
	protected ?string $uid = null;
	protected ?int $year = null;
	protected ?int $carry = null;
	protected ?int $otCarry = null;
	protected ?string $updatedBy = null;
	protected ?int $updatedAt = null;

	public function __construct() {
		$this->addType('uid', 'string');
		$this->addType('year', 'integer');
		$this->addType('carry', 'integer');
		$this->addType('otCarry', 'integer');
		$this->addType('updatedBy', 'string');
		$this->addType('updatedAt', 'integer');
	}
}
