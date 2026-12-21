<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Which action is possible in which status of an import: one table instead of status lists spread over the card.
 * Pure (no Dolibarr, no permissions: who may do it stays with the caller), so it can be tested on its own.
 * The numbers are those of ImportedInvoice::STATUS_*; tests/status-rules-tests.php compares them with the class.
 */
class AuvoRechnungsimportImportStatusRules
{
	const PROCESSING = 0;
	const NEEDS_REVIEW = 1;
	const IMPORTED = 2;
	const MATCHED = 3;
	const QUEUED = 4;
	const SPAM_REVIEW = 5;
	const DUPLICATE = 6;
	const SPAM_CONFIRMED = 7;
	const REJECTED = 8;
	const ERROR = 9;

	/** Still open, nothing created from it yet: can be forwarded to an employee or given back. */
	const FORWARDABLE = array(self::NEEDS_REVIEW, self::MATCHED, self::ERROR);

	/** @var array<string,array<int,int>> Action => statuses in which it is possible */
	const ACTIONS = array(
		'reprocess' => array(self::PROCESSING, self::NEEDS_REVIEW, self::MATCHED, self::QUEUED, self::ERROR),
		'confirmspam' => array(self::SPAM_REVIEW),
		'releasespam' => array(self::SPAM_REVIEW),
		'reject' => array(self::SPAM_REVIEW, self::NEEDS_REVIEW, self::MATCHED, self::ERROR),
		'confirmduplicate' => self::FORWARDABLE,
		'forward' => self::FORWARDABLE,
	);

	/**
	 * Whether an action is possible in this status.
	 *
	 * @param string $action Action name (a key of ACTIONS)
	 * @param int    $status Status of the import
	 * @return bool
	 */
	public static function allows($action, $status)
	{
		return isset(self::ACTIONS[$action]) && in_array((int) $status, self::ACTIONS[$action], true);
	}

	/**
	 * Whether the status is one of the spam, duplicate and rejected ones, from which no invoice is made (and nothing is
	 * processed again or attached).
	 *
	 * @param int $status Status of the import
	 * @return bool
	 */
	public static function isSpamDuplicateOrRejected($status)
	{
		return in_array((int) $status, array(self::SPAM_REVIEW, self::DUPLICATE, self::SPAM_CONFIRMED, self::REJECTED), true);
	}

	/**
	 * Whether the review can be saved or an invoice created: not while it is queued, being analysed, spam, duplicate or rejected, and not once it
	 * is linked to a supplier invoice (a replayed POST must not create a second invoice).
	 *
	 * @param int $status          Status of the import
	 * @param int $supplierInvoice Id of the linked supplier invoice, 0 if none
	 * @return bool
	 */
	public static function canSaveReview($status, $supplierInvoice)
	{
		$status = (int) $status;
		if ($status === self::QUEUED || $status === self::PROCESSING || self::isSpamDuplicateOrRejected($status)) {
			return false;
		}
		return !($status === self::IMPORTED && (int) $supplierInvoice > 0);
	}

	/**
	 * Whether the page shows a status panel (done, queued, spam, duplicate, rejected) instead of the review form.
	 *
	 * @param int  $status      Status of the import
	 * @param bool $hasResult   An imported import has its invoice or expense report
	 * @return bool
	 */
	public static function hasStatusPanel($status, $hasResult)
	{
		$status = (int) $status;
		if ($status === self::IMPORTED) {
			return (bool) $hasResult;
		}
		return $status === self::QUEUED || $status === self::PROCESSING || self::isSpamDuplicateOrRejected($status);
	}
}
