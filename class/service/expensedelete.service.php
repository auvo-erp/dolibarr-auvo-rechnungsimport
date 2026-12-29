<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_doctype.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_settings.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_text.php';
require_once __DIR__.'/importstatus.service.php';

/**
 * An employee deletes an expense receipt of their own (#49 point 4), without the right to edit the invoice import.
 *
 * Allowed only for a receipt the employee brought in themselves: uploaded under "My receipts", or delivered to them
 * directly by the email collector. A receipt that the accounting forwarded to them is theirs to give back, not to delete.
 * Both origins are one marker in extracted_data (`expense_origin`: mode `upload` or `direct`, and the employee; no new
 * column). Nothing else counts: the source and the creator of the import prove nothing once the accounting forwarded it.
 * Forwarding or giving back removes the marker, a recognition carries it over, and a marker for another employee gives nothing.
 */
class AuvoRechnungsimportExpenseDeleteService
{
	/** Key of the origin marker in extracted_data. */
	const ORIGIN_KEY = AUVORECHNUNGSIMPORT_EXPENSE_ORIGIN_KEY;

	/** Translation key of the general refusal. */
	const NOT_ALLOWED = 'AuvoRechnungsimportOwnDeleteNotAllowed';

	/** Origins that let an employee delete: uploaded under "My receipts", or delivered to them directly by the email collector. */
	const ORIGINS = array('upload', 'direct');

	/**
	 * Did the employee bring the receipt in themselves (marker in extracted_data, for this employee)?
	 *
	 * @param array<string,mixed> $extracted Decoded extracted_data
	 * @param int                 $ownerId   Employee the receipt belongs to now
	 * @return bool
	 */
	public static function ownOrigin(array $extracted, $ownerId)
	{
		$marker = $extracted[self::ORIGIN_KEY] ?? null;
		return $ownerId > 0 && is_array($marker) && in_array($marker['mode'] ?? '', self::ORIGINS, true) && (int) ($marker['owner'] ?? 0) === (int) $ownerId;
	}

	/**
	 * @param array<string,mixed> $extracted
	 * @param int                 $ownerId Employee who uploaded it or the mail was delivered to
	 * @param string              $mode    `upload` or `direct`
	 * @return array<string,mixed>
	 */
	public static function withOriginMarker(array $extracted, $ownerId, $mode)
	{
		$extracted[self::ORIGIN_KEY] = array('mode' => in_array($mode, self::ORIGINS, true) ? $mode : 'direct', 'owner' => (int) $ownerId);
		return $extracted;
	}

	/**
	 * @param array<string,mixed> $extracted
	 * @return array<string,mixed>
	 */
	public static function withoutMarker(array $extracted)
	{
		unset($extracted[self::ORIGIN_KEY]);
		return $extracted;
	}

	/**
	 * Why the employee may not delete the receipt, or '' when they may. Pure: every fact comes in as an argument, so the
	 * rule can be tested without Dolibarr, and run again on the facts read under lock when the deletion happens.
	 *
	 * @param array{doc_type:string,owner:int,status:int,supplier_invoice:int,report:int,extracted:array<string,mixed>} $facts State of the import
	 * @param int        $userId           The employee
	 * @param bool       $hasOwnRight      Right "own expense receipts"
	 * @param bool       $expenseEnabled   Setting AUVORECHNUNGSIMPORT_EXPENSE_ENABLED
	 * @param bool       $ownDeleteEnabled Setting AUVORECHNUNGSIMPORT_EXPENSE_OWN_DELETE
	 * @param array<int,int> $blockedStatuses Statuses the admin blocked for deletion
	 * @return string Translation key of the reason, or ''
	 */
	public static function refusal(array $facts, $userId, $hasOwnRight, $expenseEnabled, $ownDeleteEnabled, array $blockedStatuses)
	{
		if (!$expenseEnabled || !$ownDeleteEnabled || !$hasOwnRight || $userId <= 0) return self::NOT_ALLOWED;
		if (auvorechnungsimport_normalize_doc_type($facts['doc_type']) !== AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE || (int) $facts['owner'] !== (int) $userId) return self::NOT_ALLOWED;
		if (in_array((int) $facts['status'], $blockedStatuses, true)) return 'AuvoRechnungsimportDeleteBlocked';
		// Still open and nothing created from it: the same states in which it can be forwarded or given back.
		if (!AuvoRechnungsimportImportStatusRules::allows('forward', (int) $facts['status'])) return self::NOT_ALLOWED;
		if ((int) $facts['supplier_invoice'] > 0 || (int) $facts['report'] > 0) return self::NOT_ALLOWED;
		if (!self::ownOrigin($facts['extracted'], (int) $userId)) return self::NOT_ALLOWED;
		return '';
	}

	/**
	 * The facts of the import that the rule needs, from the database.
	 *
	 * @param DoliDB $db
	 * @param int    $importId
	 * @param bool   $lock     Read with FOR UPDATE (inside the transaction of the deletion)
	 * @return array{doc_type:string,owner:int,status:int,supplier_invoice:int,report:int,extracted:array<string,mixed>}|null null: not found here or not readable (the caller refuses)
	 */
	public static function facts($db, $importId, $lock = false)
	{
		if ((int) $importId <= 0) return null;
		$sql = "SELECT doc_type, fk_user_expense, status, fk_facture_fourn, fk_expensereport, extracted_data";
		$sql .= " FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE rowid = ".((int) $importId);
		$sql .= " AND entity IN (".getEntity('importedinvoice').")".($lock ? ' FOR UPDATE' : '');
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;
		if (!$obj) return null;
		$extracted = json_decode((string) $obj->extracted_data, true);
		return array(
			'doc_type' => (string) $obj->doc_type,
			'owner' => (int) $obj->fk_user_expense,
			'status' => (int) $obj->status,
			'supplier_invoice' => (int) $obj->fk_facture_fourn,
			'report' => (int) $obj->fk_expensereport,
			'extracted' => is_array($extracted) ? $extracted : array(),
		);
	}

	/**
	 * Why the user may not delete this import as an employee, or '' when they may (reads the current state).
	 *
	 * @param DoliDB $db
	 * @param User   $user
	 * @param int    $importId
	 * @param bool   $lock     Inside the transaction of the deletion
	 * @return string Translation key of the reason, or ''
	 */
	public static function userRefusal($db, $user, $importId, $lock = false)
	{
		$facts = self::facts($db, $importId, $lock);
		if ($facts === null) return self::NOT_ALLOWED;
		return self::refusal($facts, (int) $user->id, (bool) $user->hasRight('auvorechnungsimport', 'expense', 'own'), auvorechnungsimport_expense_enabled(),
			auvorechnungsimport_expense_own_delete(), auvorechnungsimport_delete_blocked_statuses());
	}

	/**
	 * Note that the employee brought the receipt in: uploaded it (`upload`) or got the mail delivered directly (`direct`). Called
	 * once the receipt is assigned to the employee, by the upload (in its transaction) and by the email collector.
	 *
	 * @param DoliDB $db
	 * @param int    $importId
	 * @param int    $ownerId
	 * @param string $mode     `upload` or `direct`
	 * @return bool false when it could not be written (the employee then cannot delete the receipt, nothing else changes)
	 */
	public static function markOrigin($db, $importId, $ownerId, $mode)
	{
		$facts = self::facts($db, $importId);
		if ($facts === null) return false;
		$json = auvorechnungsimport_encode_extracted(self::withOriginMarker($facts['extracted'], (int) $ownerId, $mode));
		return (bool) $db->query("UPDATE ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice SET extracted_data = '".$db->escape($json)."'"
			." WHERE rowid = ".((int) $importId)." AND entity IN (".getEntity('importedinvoice').")");
	}
}
