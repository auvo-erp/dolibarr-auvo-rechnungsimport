<?php
/*
 * ImportedInvoice::delete() for an employee (#49 point 4) against Dolibarr's real CommonObject::deleteCommon(), with a small
 * in-memory stand-in for the database. Proves: the delete succeeds only if begin(), the check and the outer commit succeed;
 * a failing begin() or commit() gives -1 with a message, rolls back, and leaves the row and the import file alone.
 * Not part of CI because it needs the Dolibarr core next to the module. Run with: php tests/importedinvoice-delete-tests.php (outside htdocs: DOLIBARR_HTDOCS=/path/to/htdocs php ...)
 */

if (PHP_SAPI !== 'cli') exit(1);

$coreRoot = realpath(getenv('DOLIBARR_HTDOCS') ?: __DIR__.'/../../../');
if ($coreRoot === false || !is_file($coreRoot.'/core/class/commonobject.class.php')) {
	fwrite(STDERR, "SKIP: Dolibarr core not found next to the module.\n");
	exit(0);
}
define('DOL_DOCUMENT_ROOT', $coreRoot);
define('MAIN_DB_PREFIX', 'llx_');
define('DOL_DATA_ROOT', sys_get_temp_dir().'/auvo-delete-test-'.getmypid());

$conf = new stdClass();
$conf->global = new stdClass();
$conf->global->AUVORECHNUNGSIMPORT_EXPENSE_ENABLED = '1';
$conf->global->AUVORECHNUNGSIMPORT_EXPENSE_OWN_DELETE = '1';
$conf->entity = 1;
$conf->entities = array('importedinvoice' => 1);
$conf->importedinvoice = new stdClass();
$conf->importedinvoice->enabled = 1;
$conf->modules = array();
$langs = new class {
	public function trans($key)
	{
		return '['.$key.']';
	}
	public function load($file)
	{
	}
	public function loadLangs($files)
	{
	}
	public function transnoentities($key)
	{
		return '['.$key.']';
	}
};
$user = null;

require_once $coreRoot.'/core/lib/functions.lib.php';
require_once $coreRoot.'/core/class/commonobject.class.php';
require_once $coreRoot.'/user/class/user.class.php';

/** Row of the one import, the transaction state and failures that can be switched on. */
class MemoryDb
{
	public $row = null;
	public $failBegin = false;
	public $failCommit = false;
	public $log = array();
	public $open = 0;
	public $rolledBack = 0;
	public $committed = 0;
	public $lasterror = '';
	private $backup = null;

	public function prefix()
	{
		return MAIN_DB_PREFIX;
	}
	public function sanitize($s)
	{
		return preg_replace('/[^a-z0-9_]/i', '', $s);
	}
	public function escape($s)
	{
		return addslashes($s);
	}
	public function lasterror()
	{
		return $this->lasterror;
	}
	public function begin($textinlog = '')
	{
		$this->log[] = 'BEGIN';
		if ($this->failBegin) return 0;
		if ($this->open === 0) $this->backup = $this->row;
		$this->open++;
		return 1;
	}
	public function commit($log = '')
	{
		$this->log[] = 'COMMIT';
		if ($this->open > 1) {
			$this->open--;
			return 1;
		}
		if ($this->failCommit) {
			return 0; // still open: the caller has to roll back
		}
		$this->open = 0;
		$this->committed++;
		$this->backup = null;
		return 1;
	}
	public function rollback($log = '')
	{
		$this->log[] = 'ROLLBACK';
		if ($this->open > 1) {
			$this->open--;
			return 1;
		}
		$this->open = 0;
		$this->rolledBack++;
		$this->row = $this->backup;
		$this->backup = null;
		return 1;
	}
	public function query($sql)
	{
		$this->log[] = $sql;
		if (stripos($sql, 'DELETE FROM '.MAIN_DB_PREFIX.'auvorechnungsimport_importedinvoice') === 0) {
			$this->row = null;
			return array('sql' => $sql);
		}
		return array('sql' => $sql);
	}
	public function num_rows($resql)
	{
		return $this->row ? 1 : 0;
	}
	public function fetch_object($resql)
	{
		if ($resql === 'describe') return false;
		if (strpos($resql['sql'], 'SELECT doc_type') === 0) return $this->row ? (object) $this->row : false;
		return false;
	}
	public function free($resql)
	{
	}
	public function DDLDescTable($table, $field = '')
	{
		return 'describe';
	}
	public function idate($t)
	{
		return date('Y-m-d H:i:s', (int) $t);
	}
}

require_once __DIR__.'/../class/importedinvoice.class.php';

/** Employee 5 with the right for own receipts only (no right to edit imports). */
class EmployeeUser extends User
{
	public function __construct()
	{
		$this->id = 5;
	}
	public function hasRight($module, $group, $perm = '', $perm2 = '')
	{
		return $group === 'expense' && $perm === 'own';
	}
}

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

$file = DOL_DATA_ROOT.'/auvorechnungsimport/77/receipt.pdf';
function fresh_case(MemoryDb $db)
{
	global $file;
	@mkdir(dirname($file), 0777, true);
	file_put_contents($file, '%PDF-1.4 synthetic');
	$db->row = array(
		'doc_type' => 'expense', 'fk_user_expense' => 5, 'status' => 1, 'fk_facture_fourn' => 0, 'fk_expensereport' => 0,
		'extracted_data' => json_encode(array('expense_origin' => array('mode' => 'upload', 'owner' => 5))),
	);
	$db->log = array();
	$db->open = 0;
	$db->rolledBack = 0;
	$db->committed = 0;
	$db->failBegin = false;
	$db->failCommit = false;
	$import = new ImportedInvoice($db);
	$import->id = 77;
	$import->rowid = 77;
	return $import;
}
/** What the card does with the result: remove the import file only after a successful delete. */
function card_like_delete(ImportedInvoice $import, $user)
{
	global $file;
	$result = $import->delete($user, 1); // triggers need a full Dolibarr environment and are not what is tested here
	if ($result > 0 && is_file($file)) unlink($file);
	return $result;
}

$db = new MemoryDb();
$employee = new EmployeeUser();

// Control case: everything works, the row and the file go.
$import = fresh_case($db);
$result = card_like_delete($import, $employee);
check($result > 0, 'control: delete succeeds');
check($db->row === null, 'control: the row is gone');
check(!is_file($file), 'control: the file is removed by the card');
check($db->committed === 1 && $db->rolledBack === 0, 'control: committed once, no rollback');
check(in_array(true, array_map(function ($q) { return strpos($q, 'FOR UPDATE') !== false; }, $db->log), true), 'control: the row is read under lock');

// begin() fails: nothing is read or deleted, a message is set.
$import = fresh_case($db);
$db->failBegin = true;
$result = card_like_delete($import, $employee);
check($result === -1, 'begin fails: returns -1');
check($import->error !== '' && $import->errors !== array(), 'begin fails: error message set');
check($db->row !== null, 'begin fails: the row stays');
check(is_file($file), 'begin fails: the file stays');
check(count(array_filter($db->log, function ($q) { return strpos($q, 'DELETE FROM') === 0; })) === 0, 'begin fails: no DELETE was sent');
check($db->committed === 0, 'begin fails: nothing committed');

// The outer commit fails: -1, rolled back, row and file stay.
$import = fresh_case($db);
$db->failCommit = true;
$result = card_like_delete($import, $employee);
check($result === -1, 'commit fails: returns -1');
check($import->error !== '' && $import->errors !== array(), 'commit fails: error message set');
check($db->rolledBack === 1, 'commit fails: rolled back');
check($db->row !== null, 'commit fails: the row is back');
check(is_file($file), 'commit fails: the file stays');
check($db->open === 0, 'commit fails: no transaction left open');

// A refused receipt (forwarded: marker removed) is not deleted and rolls back too.
$import = fresh_case($db);
$db->row['extracted_data'] = '{}';
$result = card_like_delete($import, $employee);
check($result === -1 && $db->row !== null && is_file($file), 'refused receipt: -1, row and file stay');
check($db->rolledBack === 1 && $db->open === 0, 'refused receipt: rolled back');

@unlink($file);
@rmdir(dirname($file));
@rmdir(dirname(dirname($file)));
@rmdir(DOL_DATA_ROOT);
echo "importedinvoice-delete-tests: $checks checks, $failures failed\n";
exit($failures ? 1 : 0);
