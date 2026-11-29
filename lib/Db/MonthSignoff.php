<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method ?string getUid()
 * @method void setUid(?string $uid)
 * @method ?string getYm()
 * @method void setYm(?string $ym)
 * @method ?string getConfirmedBy()
 * @method void setConfirmedBy(?string $confirmedBy)
 * @method ?int getConfirmedAt()
 * @method void setConfirmedAt(?int $confirmedAt)
 * @method ?string getApprovedBy()
 * @method void setApprovedBy(?string $approvedBy)
 * @method ?int getApprovedAt()
 * @method void setApprovedAt(?int $approvedAt)
 * @method ?string getReopenedBy()
 * @method void setReopenedBy(?string $reopenedBy)
 * @method ?int getReopenedAt()
 * @method void setReopenedAt(?int $reopenedAt)
 * @method ?string getReopenReason()
 * @method void setReopenReason(?string $reopenReason)
 */
class MonthSignoff extends Entity {
	protected ?string $uid = null;
	protected ?string $ym = null;
	protected ?string $confirmedBy = null;
	protected ?int $confirmedAt = null;
	protected ?string $approvedBy = null;
	protected ?int $approvedAt = null;
	protected ?string $reopenedBy = null;
	protected ?int $reopenedAt = null;
	protected ?string $reopenReason = null;

	public function __construct() {
		$this->addType('uid', 'string');
		$this->addType('ym', 'string');
		$this->addType('confirmedBy', 'string');
		$this->addType('confirmedAt', 'integer');
		$this->addType('approvedBy', 'string');
		$this->addType('approvedAt', 'integer');
		$this->addType('reopenedBy', 'string');
		$this->addType('reopenedAt', 'integer');
		$this->addType('reopenReason', 'string');
	}

	/** the shape used by OCA\TimeGuardian\Domain\Signoff */
	public function toRow(): array {
		return [
			'confirmedBy' => $this->confirmedBy, 'confirmedAt' => $this->confirmedAt, 'approvedBy' => $this->approvedBy, 'approvedAt' => $this->approvedAt,
			'reopenedBy' => $this->reopenedBy, 'reopenedAt' => $this->reopenedAt, 'reopenReason' => $this->reopenReason,
		];
	}
}
