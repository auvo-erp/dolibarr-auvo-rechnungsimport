<?php
/**
 * An employee deletes an expense receipt of their own (#49 point 4): the rule, the origin note and where it goes away.
 * Needs no Dolibarr and no database (stubs below). Run: php tests/expense-delete-tests.php
 */

define('MAIN_DB_PREFIX', 'llx_');
/** Stub of the persisted status values (the settings read them). */
class ImportedInvoice
{
	const STATUS_PROCESSING = 0;
	const STATUS_NEEDS_REVIEW = 1;
	const STATUS_IMPORTED = 2;
	const STATUS_MATCHED = 3;
	const STATUS_QUEUED = 4;
	const STATUS_SPAM_REVIEW = 5;
	const STATUS_DUPLICATE = 6;
	const STATUS_SPAM_CONFIRMED = 7;
	const STATUS_REJECTED = 8;
	const STATUS_ERROR = 9;
}
$stubSettings = array('AUVORECHNUNGSIMPORT_EXPENSE_ENABLED' => '1', 'AUVORECHNUNGSIMPORT_EXPENSE_OWN_DELETE' => '1');
function getDolGlobalInt($name, $default = 0)
{
	global $stubSettings;
	return isset($stubSettings[$name]) ? (int) $stubSettings[$name] : (int) $default;
}
function getDolGlobalString($name, $default = '')
{
	global $stubSettings;
	return isset($stubSettings[$name]) ? (string) $stubSettings[$name] : (string) $default;
}
function getEntity($element)
{
	return '1';
}

/** Stub database for the facts of one import (changeable between two calls) and for forward(). */
class StubDb
{
	public $queries = array();
	/** @var array<string,mixed> The row of the import as the database holds it now */
	public $row = array();
	public $employeeActive = true;
	public function query($sql)
	{
		$this->queries[] = $sql;
		return array('sql' => $sql);
	}
	public function num_rows($resql)
	{
		if (strpos($resql['sql'], MAIN_DB_PREFIX.'user ') !== false) return $this->employeeActive ? 1 : 0;
		return $resql['sql'] === 'describe' ? 1 : 0;
	}
	public $describeRows = array();
	public function fetch_object($resql)
	{
		if ($resql['sql'] === 'describe') return array_shift($this->describeRows);
		return $this->row ? (object) $this->row : false;
	}
	public function DDLDescTable($table, $field = '')
	{
		$this->describeRows = array((object) array('Field' => 'rowid'), (object) array('Field' => 'doc_type'));
		return array('sql' => 'describe');
	}
	public function escape($text)
	{
		return addslashes($text);
	}
	public function affected_rows($resql)
	{
		return 1;
	}
}
/** The current user. */
class StubUser
{
	public $id = 5;
	public $rights = array('expense/own');
	public function hasRight($module, $group, $perm)
	{
		return in_array($group.'/'.$perm, $this->rights, true);
	}
}
/** Dolibarr's User for the employee a receipt is forwarded to. */
class User
{
	public function __construct($db)
	{
	}
	public function fetch($id)
	{
		return 1;
	}
	public function loadRights()
	{
	}
	public function hasRight($module, $group, $perm)
	{
		return $group === 'expense' && $perm === 'own';
	}
}

require_once __DIR__.'/../class/service/expensedelete.service.php';
require_once __DIR__.'/../class/service/expenseforward.service.php';
require_once __DIR__.'/../class/service/expensereceipt.service.php';

$failures = 0;
$checks = 0;
function check($condition, $label)
{
	global $failures, $checks;
	$checks++;
	if (!$condition) {
		$failures++;
		echo "FAIL: $label\n";
	}
}

const UID = 5;
/** Facts of an open receipt of employee 5 that they uploaded themselves (marker `upload`); $changes overrides single facts. */
function facts(array $changes = array())
{
	return array_merge(array('doc_type' => 'expense', 'owner' => UID, 'status' => 1, 'supplier_invoice' => 0, 'report' => 0, 'extracted' => AuvoRechnungsimportExpenseDeleteService::withOriginMarker(array(), UID, 'upload')), $changes);
}
function refusal(array $facts, $own = true, $enabled = true, $ownDelete = true, array $blocked = array())
{
	return AuvoRechnungsimportExpenseDeleteService::refusal($facts, UID, $own, $enabled, $ownDelete, $blocked);
}
$direct = AuvoRechnungsimportExpenseDeleteService::withOriginMarker(array('supplier_name' => 'X'), UID, 'direct');

// 1. Own upload, still open.
foreach (array(1, 3, 9) as $status) check(refusal(facts(array('status' => $status))) === '', "own upload in status $status may be deleted");
// 2. Delivered directly, also after a new recognition (the note is carried over).
check(refusal(facts(array('extracted' => $direct))) === '', 'a receipt delivered directly may be deleted');
$again = auvorechnungsimport_carry_over_expense_origin(array('supplier_name' => 'Y', 'lines' => array()), json_encode($direct));
check(refusal(facts(array('extracted' => $again))) === '', 'still after a new recognition');
check(isset($again['supplier_name']) && $again['supplier_name'] === 'Y', 'the new recognition keeps its own values');
check(!isset(auvorechnungsimport_carry_over_expense_origin(array('a' => 1), '{"supplier_name":"X"}')['expense_origin']), 'nothing is made up when there was no note');
check(auvorechnungsimport_carry_over_expense_origin(array('a' => 1), '') === array('a' => 1), 'an empty stored value is fine');
// 3. Forwarded by the accounting: no note, uploaded by someone else.
check(refusal(facts(array('extracted' => array()))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'a receipt without the note (forwarded by the accounting, or from before the feature) is refused');
check(refusal(facts(array('extracted' => array('expense_origin' => array('mode' => 'forward', 'owner' => UID))))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'an unknown origin gives nothing');
check(refusal(facts(array('extracted' => array('expense_origin' => 'upload')))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'a malformed note gives nothing');
// 4. Delivered to someone else first, forwarded later: the note of the earlier employee gives nothing.
$forOther = AuvoRechnungsimportExpenseDeleteService::withOriginMarker(array(), 8, 'upload');
check(refusal(facts(array('extracted' => $forOther))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'a note for another employee gives nothing');
$db = new StubDb();
$stubSettings['AUVORECHNUNGSIMPORT_EXPENSE_ENABLED'] = '1';
$import = (object) array('id' => 42, 'status' => 1, 'fk_facture_fourn' => 0, 'extracted_data' => json_encode($forOther));
$db->row = array('doc_type' => 'expense', 'fk_user_expense' => 8, 'entity' => 1);
check(AuvoRechnungsimportExpenseForwardService::forward($db, $import, 5, new StubUser()) === 'NotEnoughPermissions', 'forward() needs the right to edit imports (stub user has none)');
$writer = new StubUser();
$writer->rights = array('imports/write');
check(AuvoRechnungsimportExpenseForwardService::forward($db, $import, 5, $writer) === '', 'the accounting forwards the receipt');
$update = end($db->queries);
list($setPart, $wherePart) = explode(' WHERE ', $update, 2);
check(strpos($setPart, 'extracted_data') !== false && strpos($setPart, 'expense_origin') === false, 'forwarding removes the note from extracted_data');
check(strpos($wherePart, 'extracted_data = ') !== false && strpos($wherePart, 'expense_origin') !== false, 'and only writes the data back as it was read (a change in between finds no row)');
$import->extracted_data = '{"supplier_name":"X"}';
AuvoRechnungsimportExpenseForwardService::forward($db, $import, 5, $writer);
check(strpos(end($db->queries), 'extracted_data') === false, 'without a note the data is left alone');
check(!isset(AuvoRechnungsimportExpenseReceiptService::restoreRecognized($direct)['expense_origin']), 'giving back removes the note');
check(!isset(AuvoRechnungsimportExpenseDeleteService::withoutMarker($direct)['expense_origin']), 'withoutMarker() removes it');
check(AuvoRechnungsimportExpenseDeleteService::withOriginMarker(array(), 5, 'bogus')['expense_origin']['mode'] === 'direct', 'an unknown mode is written as direct, never as a new origin');
// 5. Other states of the user, the receipt or the settings.
check(refusal(facts(array('owner' => 8))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'another employee\'s receipt is refused');
check(refusal(facts(), false) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'without the right "own expense receipts"');
check(refusal(facts(), true, false) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'with expense receipts off');
check(refusal(facts(), true, true, false) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'with the new setting off');
check(refusal(facts(array('doc_type' => 'invoice'))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'an invoice import is not a receipt');
check(refusal(facts(array('doc_type' => ''))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'an empty doc type counts as invoice');
// 6. Status and links.
foreach (array(0, 2, 4, 5, 6, 7, 8) as $status) check(refusal(facts(array('status' => $status))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', "status $status is refused");
check(refusal(facts(array('status' => 1)), true, true, true, array(1)) === 'AuvoRechnungsimportDeleteBlocked', 'a status the admin blocked is refused');
check(refusal(facts(array('report' => 12))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'linked to an expense report');
check(refusal(facts(array('supplier_invoice' => 12))) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'linked to a supplier invoice');
check(refusal(facts(array('report' => 0, 'supplier_invoice' => 0))) === '', 'links of 0 are no links');

// 7. The state changes between the page and the confirmation: the rule runs again on what the database holds.
$db = new StubDb();
$user = new StubUser();
$db->row = array('doc_type' => 'expense', 'fk_user_expense' => UID, 'status' => 1, 'fk_facture_fourn' => 0, 'fk_expensereport' => 0, 'extracted_data' => '{"expense_origin":{"mode":"upload","owner":5}}');
check(AuvoRechnungsimportExpenseDeleteService::userRefusal($db, $user, 42) === '', 'page: the receipt may be deleted');
$db->row['fk_expensereport'] = 3;
check(AuvoRechnungsimportExpenseDeleteService::userRefusal($db, $user, 42, true) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'confirmation: taken into an expense report meanwhile, refused');
check(strpos(end($db->queries), 'FOR UPDATE') !== false, 'the confirmation reads the row under lock');
$db->row['fk_expensereport'] = 0;
$db->row['fk_user_expense'] = 8;
check(AuvoRechnungsimportExpenseDeleteService::userRefusal($db, $user, 42, true) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'confirmation: forwarded to someone else meanwhile, refused');
check(strpos((string) $db->queries[0], 'FOR UPDATE') === false, 'the page reads without lock');
check(AuvoRechnungsimportExpenseDeleteService::userRefusal($db, $user, 0) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'no import id: refused');
$db->row = array();
check(AuvoRechnungsimportExpenseDeleteService::userRefusal($db, $user, 42) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'an import that is gone: refused');
$stubSettings['AUVORECHNUNGSIMPORT_EXPENSE_OWN_DELETE'] = '0';
$db->row = array('doc_type' => 'expense', 'fk_user_expense' => UID, 'status' => 1, 'fk_facture_fourn' => 0, 'fk_expensereport' => 0, 'extracted_data' => '{"expense_origin":{"mode":"upload","owner":5}}');
check(AuvoRechnungsimportExpenseDeleteService::userRefusal($db, $user, 42) === 'AuvoRechnungsimportOwnDeleteNotAllowed', 'the setting off refuses on the live state too');
unset($stubSettings['AUVORECHNUNGSIMPORT_EXPENSE_OWN_DELETE']);
check(auvorechnungsimport_expense_own_delete() === false, 'the setting is off by default (switched on in the setup on purpose)');

// markOrigin(): writes the note next to the other data.
$db = new StubDb();
$db->row = array('doc_type' => 'expense', 'fk_user_expense' => UID, 'status' => 4, 'fk_facture_fourn' => 0, 'fk_expensereport' => 0, 'extracted_data' => '{"a":1}');
check(AuvoRechnungsimportExpenseDeleteService::markOrigin($db, 42, UID, 'upload') === true, 'markOrigin() writes');
$sql = end($db->queries);
check(strpos(stripslashes($sql), '"a":1') !== false && strpos($sql, 'expense_origin') !== false && strpos($sql, 'WHERE rowid = 42') !== false, 'the note joins the stored data of this import');

echo $failures === 0 ? "expense-delete-tests: $checks checks passed\n" : "expense-delete-tests: $failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
