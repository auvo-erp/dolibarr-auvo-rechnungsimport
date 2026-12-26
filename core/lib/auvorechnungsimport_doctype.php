<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Document type of an import (#29): a supplier invoice (everything up to now) or an employee's expense receipt.
 * This part only stores the type; every invoice page, list and service works on invoices only, so nothing changes
 * while expense receipts are not used. The pure helpers need no Dolibarr, so tests can load this file; the database
 * helpers below only run inside Dolibarr.
 */

require_once dirname(__DIR__, 2).'/class/service/schemacheck.service.php';

if (!defined('AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE')) define('AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE', 'invoice');
if (!defined('AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE')) define('AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE', 'expense');

/**
 * A stored or submitted document type, invoice when empty or unknown.
 *
 * @param mixed $docType
 * @return string invoice or expense
 */
function auvorechnungsimport_normalize_doc_type($docType)
{
	return (string) $docType === AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE ? AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE : AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE;
}

/**
 * SQL condition that limits a query on the import table to supplier invoices, for the invoice list, the review queue,
 * reminders and the REST API list. Empty when the column does not exist yet (module not deactivated and activated
 * after the update): then every import is an invoice anyway, and the query must not fail.
 *
 * @param bool $hasColumn Whether the doc_type column exists
 * @param string $alias Table alias with dot, e.g. "t.", or empty
 * @return string Condition without a leading AND, or empty
 */
function auvorechnungsimport_invoice_doc_type_condition($hasColumn, $alias = '')
{
	if (!$hasColumn) return '';
	return '('.$alias."doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE."' OR ".$alias.'doc_type IS NULL)';
}

/**
 * Whether the import table has the doc_type column (#29). Missing until the module is deactivated and activated after
 * the update; checked once per request.
 *
 * @param DoliDB $db
 * @return bool
 */
function auvorechnungsimport_has_doc_type_column($db)
{
	return AuvoRechnungsimportSchemaCheck::hasColumn($db, 'doc_type');
}

/**
 * SQL condition (without leading AND) that limits a query on the import table to supplier invoices, or empty.
 *
 * @param DoliDB $db
 * @param string $alias Table alias with dot, e.g. "t.", or empty
 * @return string
 */
function auvorechnungsimport_invoice_doc_type_sql($db, $alias = '')
{
	return auvorechnungsimport_invoice_doc_type_condition(auvorechnungsimport_has_doc_type_column($db), $alias);
}

/**
 * SQL condition (without leading AND) for the expense receipts of one employee ("My receipts"). Matches nothing while
 * the column does not exist yet.
 *
 * @param DoliDB $db
 * @param int    $userId Employee (Dolibarr user)
 * @param string $alias  Table alias with dot, e.g. "t.", or empty
 * @return string
 */
function auvorechnungsimport_own_expense_sql($db, $userId, $alias = '')
{
	return auvorechnungsimport_own_expense_condition(auvorechnungsimport_has_doc_type_column($db), $userId, $alias);
}

/**
 * The condition of auvorechnungsimport_own_expense_sql() without the database (testable).
 *
 * @param bool   $hasColumn Whether the doc_type column exists
 * @param int    $userId    Employee
 * @param string $alias     Table alias with dot, or empty
 * @return string
 */
function auvorechnungsimport_own_expense_condition($hasColumn, $userId, $alias = '')
{
	if (!$hasColumn || (int) $userId <= 0) return '1 = 0';
	return '('.$alias."doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."' AND ".$alias.'fk_user_expense = '.((int) $userId).')';
}

/**
 * Whether the REST API serves an import of this document type. It hands out invoices only: the list already filters on them, the
 * single calls (read, file, delete) must not hand out an expense receipt the list hides.
 *
 * @param string $docType Document type of the import
 * @return bool
 */
function auvorechnungsimport_api_serves_doc_type($docType)
{
	return auvorechnungsimport_normalize_doc_type($docType) === AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE;
}

/**
 * Document type of a stored import: invoice or expense (invoice when the column does not exist yet).
 *
 * @param DoliDB $db
 * @param int $id Import id
 * @return string
 */
function auvorechnungsimport_import_doc_type($db, $id)
{
	return auvorechnungsimport_import_expense_data($db, $id)['doc_type'];
}

/**
 * Document type, employee and expense report of a stored import in one query. Before update_003.sql (no columns) it is an
 * invoice without employee and report; before update_004.sql there is no report.
 *
 * @param DoliDB $db
 * @param int    $importId
 * @return array{doc_type:string,owner:int,report:int} doc_type invoice or expense; owner = fk_user_expense; report = fk_expensereport (0 when none)
 */
function auvorechnungsimport_import_expense_data($db, $importId)
{
	$data = array('doc_type' => AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE, 'owner' => 0, 'report' => 0);
	if ((int) $importId <= 0 || !auvorechnungsimport_has_doc_type_column($db)) return $data;
	$from = " FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE rowid = ".((int) $importId);
	// Before update_004.sql there is no fk_expensereport and the first query fails: ask again without it, so a current
	// installation pays for one query and no schema probe.
	$resql = $db->query("SELECT doc_type, fk_user_expense, fk_expensereport, entity".$from);
	if (!$resql) $resql = $db->query("SELECT doc_type, fk_user_expense, entity".$from);
	$obj = $resql ? $db->fetch_object($resql) : null;
	if ($obj) {
		$data['doc_type'] = auvorechnungsimport_normalize_doc_type($obj->doc_type);
		$data['report'] = (int) ($obj->fk_expensereport ?? 0);
		// The employee only of an import of this entity (as the owner lookup was before): another entity's receipt is nobody's here.
		$visible = in_array((int) ($obj->entity ?? 0), array_map('intval', explode(',', getEntity('importedinvoice'))), true);
		$data['owner'] = $visible ? (int) ($obj->fk_user_expense ?? 0) : 0;
	}
	return $data;
}


/**
 * May the user see this import and its file? Readers of the invoice import may; an employee only their own expense
 * receipt, with expense receipts on and the right for own receipts (#29).
 *
 * @param DoliDB $db
 * @param User   $user
 * @param int    $importId
 * @return bool
 */
function auvorechnungsimport_user_can_view_import($db, $user, $importId)
{
	if ($user->hasRight('auvorechnungsimport', 'imports', 'read')) return true;
	if (!function_exists('auvorechnungsimport_expense_enabled') || !auvorechnungsimport_expense_enabled()) return false;
	if (!$user->hasRight('auvorechnungsimport', 'expense', 'own') || !auvorechnungsimport_has_doc_type_column($db)) return false;
	$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE rowid = ".((int) $importId);
	$sql .= " AND entity IN (".getEntity('importedinvoice').") AND ".auvorechnungsimport_own_expense_condition(true, (int) $user->id);
	$resql = $db->query($sql);
	return $resql && $db->num_rows($resql) > 0;
}

/**
 * Makes an import the expense receipt of an employee (doc_type expense, fk_user_expense), e.g. after an upload in
 * "My receipts" or a mail to the employee. Before update_003.sql there is no column: false, nothing is done.
 *
 * @param DoliDB $db
 * @param int    $importId
 * @param int    $userId
 * @return bool  false when the update failed
 */
function auvorechnungsimport_set_expense_owner($db, $importId, $userId)
{
	if (!auvorechnungsimport_has_doc_type_column($db)) return false;
	return (bool) $db->query("UPDATE ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice SET doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."', fk_user_expense = ".((int) $userId)
		." WHERE rowid = ".((int) $importId)." AND entity IN (".getEntity('importedinvoice').")");
}

/**
 * Active users of this entity with this email who may have own expense receipts (Email Collector, #29).
 *
 * @param DoliDB $db
 * @param string $email
 * @return array<int,int>|null user ids; null when the database could not answer (the caller must not take that for "no user")
 */
function auvorechnungsimport_expense_users_by_email($db, $email)
{
	$email = trim((string) $email);
	if ($email === '' || strpos($email, '@') === false) return array();
	$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE statut = 1 AND entity IN (0, ".getEntity('user').")"
		." AND LOWER(email) = '".$db->escape(strtolower($email))."'");
	if (!$resql) return null;
	$ids = array();
	while ($obj = $db->fetch_object($resql)) {
		$candidate = new User($db);
		$fetched = $candidate->fetch((int) $obj->rowid);
		if ($fetched < 0) return null;
		if ($fetched === 0) continue;
		$candidate->loadRights('auvorechnungsimport');
		if (!$candidate->hasRight('auvorechnungsimport', 'expense', 'own')) continue;
		// Dolibarr gives admins every right of a module on activation: an admin counts only with the right from a group.
		if (!empty($candidate->admin)) {
			$groupRight = auvorechnungsimport_user_has_group_expense_right($db, (int) $obj->rowid);
			if ($groupRight === null) return null;
			if (!$groupRight) continue;
		}
		$ids[] = (int) $obj->rowid;
	}
	return $ids;
}

/**
 * Whether one of the user's groups gives the right "own expense receipts".
 *
 * @param DoliDB $db
 * @param int    $userId
 * @return bool|null null when the database could not answer
 */
function auvorechnungsimport_user_has_group_expense_right($db, $userId)
{
	global $conf;
	$resql = $db->query("SELECT ugu.fk_user FROM ".MAIN_DB_PREFIX."usergroup_user as ugu"
		." INNER JOIN ".MAIN_DB_PREFIX."usergroup_rights as ugr ON ugr.fk_usergroup = ugu.fk_usergroup"
		." INNER JOIN ".MAIN_DB_PREFIX."rights_def as rd ON rd.id = ugr.fk_id"
		." WHERE ugu.fk_user = ".((int) $userId)." AND rd.module = 'auvorechnungsimport' AND rd.perms = 'expense' AND rd.subperms = 'own'"
		." AND rd.entity = ".((int) $conf->entity)." AND ugr.entity = ".((int) $conf->entity));
	if (!$resql) return null;
	return $db->num_rows($resql) > 0;
}
