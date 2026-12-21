<?php
/**
 * Email Collector (#29): which employee a mailed receipt belongs to. Needs no Dolibarr and no database.
 * Run: php tests/mail-owner-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_mailowner.php';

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

// Users who may have own expense receipts, by email (as auvorechnungsimport_expense_users_by_email() would answer).
$users = array(
	'volker@club.de' => array(11),
	'thomas@club.de' => array(14),
	'twice@club.de' => array(20, 21),
);
$lookup = function ($address) use ($users) {
	return $users[$address] ?? array();
};
$owner = function ($headers, $bySender = true) use ($lookup) {
	return auvorechnungsimport_mail_receipt_owner($headers, $lookup, $bySender);
};

// Header parsing
$headers = "Return-Path: <x@y.de>\r\nFrom: \"Müller, Hans\" <Hans.Mueller@Shop.de>\r\nTo: belege@club.de,\r\n \"Volker Happ\" <Volker@Club.de>\r\nCc: =?UTF-8?Q?J=C3=BCrgen?= <juergen@club.de>\r\nSubject: Bon\r\n";
check(auvorechnungsimport_mail_header_addresses($headers, 'To') === array('belege@club.de', 'volker@club.de'), 'To over a folded line, lower case');
check(auvorechnungsimport_mail_header_addresses($headers, 'From') === array('hans.mueller@shop.de'), 'quoted name with a comma');
check(auvorechnungsimport_mail_header_addresses($headers, 'Cc') === array('juergen@club.de'), 'encoded display name');
check(auvorechnungsimport_mail_header_addresses($headers, 'Bcc') === array(), 'missing field');
check(auvorechnungsimport_mail_header_addresses("From: =?UTF-8?Q?volker=40club.de_via_Portal?= <noreply@portal.de>\r\n", 'From') === array('noreply@portal.de'), 'address inside an encoded name is not taken');
check(auvorechnungsimport_mail_header_addresses("Return-Path: <a@b.de>\r\n", 'Path') === array(), 'field name must start the line');
check(auvorechnungsimport_mail_address_variants('volker+belege@club.de') === array('volker+belege@club.de', 'volker@club.de'), 'plus address also without tag');
check(auvorechnungsimport_mail_address_variants('volker@club.de') === array('volker@club.de'), 'plain address once');

// Rule: To first, then From; Cc does not count
check($owner("From: shop@x.de\r\nTo: volker@club.de\r\n") === 11, 'mail to an employee');
check($owner("From: shop@x.de\r\nTo: belege@club.de\r\nCc: volker@club.de\r\n") === 0, 'employee only in Cc: invoice');
check($owner("From: volker@club.de\r\nTo: belege@club.de\r\nCc: thomas@club.de\r\n") === 11, 'Cc ignored, the sender decides');
check($owner("From: Volker <volker@club.de>\r\nTo: belege@club.de\r\n") === 11, 'employee sends to the shared address');
check($owner("From: thomas@club.de\r\nTo: volker@club.de\r\n") === 11, 'To wins over From');
check($owner("From: thomas@club.de\r\nTo: volker@club.de, thomas@club.de\r\n") === 14, 'two employees in To: the sender decides');
check($owner("From: shop@x.de\r\nTo: volker@club.de, thomas@club.de\r\n") === 0, 'two employees in To, sender unknown: invoice');
check($owner("From: volker@club.de\r\nTo: thomas@club.de, twice@club.de\r\n") === 11, 'ambiguous To, the sender decides');
check($owner("From: twice@club.de\r\nTo: belege@club.de\r\n") === 0, 'one address of two users: invoice');
check($owner("From: shop@x.de\r\nTo: volker+belege@club.de\r\n") === 11, 'plus address of an employee');
check($owner("From: shop@x.de\r\nTo: belege@club.de\r\n") === 0, 'no employee: invoice');
check($owner('') === 0, 'no headers');

// Without the setting only To counts
check($owner("From: volker@club.de\r\nTo: belege@club.de\r\n", false) === 0, 'sender ignored by default');
check($owner("From: thomas@club.de\r\nTo: volker@club.de\r\n", false) === 11, 'To still counts by default');

// Trace ID: the Message-ID as it is in the header
require_once __DIR__.'/../core/lib/auvorechnungsimport_trace.php';
check(auvorechnungsimport_mail_message_id("From: a@b.de\r\nMessage-ID: <DB4P250MB1030@EURP250.PROD.OUTLOOK.COM>\r\nTo: c@d.de\r\n") === '<DB4P250MB1030@EURP250.PROD.OUTLOOK.COM>', 'Message-ID with angle brackets');
check(auvorechnungsimport_mail_message_id("Message-Id:\r\n <abc@x.de>\r\n") === '<abc@x.de>', 'folded Message-Id, any case');
check(auvorechnungsimport_mail_message_id("In-Reply-To: <a@b>\r\nReferences: <c@d>\r\n") === '', 'no Message-ID, related fields not taken');
check(auvorechnungsimport_mail_message_id('') === '', 'no headers, no Message-ID');
check(auvorechnungsimport_trace_id_clean("  <abc@x.de>\r\n") === '<abc@x.de>', 'clean keeps the brackets, drops line break and space');
check(mb_strlen(auvorechnungsimport_trace_id_clean('<'.str_repeat('a', 400).'@x.de>')) === 255, 'longer than 255 is cut');
check(auvorechnungsimport_trace_id_search('<abc@x.de>') === 'abc@x.de' && auvorechnungsimport_trace_id_search('abc@x.de') === 'abc@x.de', 'search with or without brackets');

// Opt-out of receipts by email (#49): stored as a user parameter, read and written with plain SQL.
define('MAIN_DB_PREFIX', 'llx_');
class OptOutDb
{
	public $queries = array();
	public $params = array(); // "user:entity" => value
	public $failOn = '';
	public function escape($text)
	{
		return addslashes($text);
	}
	public function begin()
	{
		$this->queries[] = 'BEGIN';
	}
	public function commit()
	{
		$this->queries[] = 'COMMIT';
	}
	public function rollback()
	{
		$this->queries[] = 'ROLLBACK';
	}
	public function query($sql)
	{
		$this->queries[] = $sql;
		if ($this->failOn !== '' && strpos($sql, $this->failOn) === 0) return false;
		if (preg_match('/^SELECT value .*fk_user = (\d+) AND entity = (\d+) AND param = \'AUVORECHNUNGSIMPORT_MAIL_RECEIPTS_OFF\'/', $sql, $m)) {
			$key = $m[1].':'.$m[2];
			return (object) array('rows' => isset($this->params[$key]) ? array((object) array('value' => $this->params[$key])) : array());
		}
		if (preg_match('/^DELETE .*fk_user = (\d+) AND entity = (\d+) AND param = \'AUVORECHNUNGSIMPORT_MAIL_RECEIPTS_OFF\'/', $sql, $m)) {
			unset($this->params[$m[1].':'.$m[2]]);
			return true;
		}
		if (preg_match('/^INSERT INTO llx_user_param .*VALUES \((\d+), (\d+), \'AUVORECHNUNGSIMPORT_MAIL_RECEIPTS_OFF\', \'(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\'\)/', $sql, $m)) {
			$this->params[$m[1].':'.$m[2]] = $m[3];
			return true;
		}
		return true;
	}
	public function fetch_object($resql)
	{
		return array_shift($resql->rows);
	}
}
// Dolibarr's dol_set_user_param(), reduced to what the module relies on: an empty value removes the parameter.
$GLOBALS['optOutDb'] = null;
$GLOBALS['optOutFail'] = false;
function dol_set_user_param($db, $conf, &$user, $tab, $entity = -1)
{
	if ($GLOBALS['optOutFail']) return -1;
	$key = (int) $user->id.':'.($entity == -1 ? (int) $conf->entity : (int) $entity);
	foreach ($tab as $name => $value) {
		if ($name !== AUVORECHNUNGSIMPORT_MAIL_OPT_OUT_PARAM) return -1;
		if ($value) $db->params[$key] = $value;
		else unset($db->params[$key]);
	}
	return 1;
}
$conf = (object) array('entity' => 1);
$u11 = (object) array('id' => 11);
$u0 = (object) array('id' => 0);
$odb = new OptOutDb();
check(auvorechnungsimport_user_mail_opt_out($odb, 11, 1) === false, 'opt-out: nothing stored means receipts by email are on');
check(auvorechnungsimport_set_user_mail_opt_out($odb, $conf, $u11, true) === true, 'opt-out: switching it on is saved');
check(auvorechnungsimport_user_mail_opt_out($odb, 11, 1) === true, 'opt-out: the stored choice is read');
check(auvorechnungsimport_user_mail_opt_out($odb, 14, 1) === false, 'opt-out: another employee is not affected');
check(auvorechnungsimport_user_mail_opt_out($odb, 11, 2) === false, 'opt-out: another entity is not affected');
check(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $odb->params['11:1']) === 1, 'opt-out: the acknowledgement time is stored with the choice');
check(auvorechnungsimport_set_user_mail_opt_out($odb, $conf, $u11, true) === true && count($odb->params) === 1, 'opt-out: saving twice keeps one row');
check(auvorechnungsimport_set_user_mail_opt_out($odb, $conf, $u11, false) === true && auvorechnungsimport_user_mail_opt_out($odb, 11, 1) === false, 'opt-out: switching it off removes the choice');
check(auvorechnungsimport_set_user_mail_opt_out($odb, $conf, $u0, true) === false, 'opt-out: no user, no choice');
$GLOBALS['optOutFail'] = true;
check(auvorechnungsimport_set_user_mail_opt_out($odb, $conf, $u11, true) === false, 'opt-out: a failed save is reported');
$GLOBALS['optOutFail'] = false;
$odb = new OptOutDb();
$odb->params['11:1'] = '';
check(auvorechnungsimport_user_mail_opt_out($odb, 11, 1) === false, 'opt-out: an empty value is not an opt-out');
$odb = new OptOutDb();
$odb->failOn = 'SELECT';
check(auvorechnungsimport_user_mail_opt_out($odb, 11, 1) === null, 'opt-out: a failed read is unknown (null), not "not opted out"');

// The decision for a mail: the employee in To decides, never the sender, and an unknown choice stays unknown.
$optedOut = array(11 => true, 14 => false);
$optOut = function ($userId) use ($optedOut) {
	return $optedOut[$userId] ?? false;
};
check(auvorechnungsimport_mail_opted_out("To: volker@club.de\r\nFrom: x@y.de", $lookup, $optOut) === true, 'mail: addressed to an employee who opted out is not imported');
check(auvorechnungsimport_mail_opted_out("To: thomas@club.de\r\nFrom: x@y.de", $lookup, $optOut) === false, 'mail: addressed to an employee who did not opt out is imported');
check(auvorechnungsimport_mail_opted_out("To: info@club.de\r\nFrom: volker@club.de", $lookup, $optOut) === false, 'mail: sent by an employee who opted out, to nobody of them, is imported (the sender is not the addressee)');
check(auvorechnungsimport_mail_opted_out("To: twice@club.de", $lookup, $optOut) === false, 'mail: two employees in To, no owner, nothing skipped');
check(auvorechnungsimport_mail_receipt_owner("To: volker@club.de, info@club.de", $lookup) === 0, 'owner: a colleague of the same domain in To means no owner (goes to accounting)');
check(auvorechnungsimport_mail_header_addresses("To: Alex <alex@firma.de> (office@firma.de)", 'To') === array('alex@firma.de'), 'header: an address in a comment is no recipient');
check(auvorechnungsimport_mail_opted_out("To: Alex <volker@club.de> (info@club.de)", $lookup, $optOut) === true, 'mail: a comment with a colleague address does not undo the opt-out');
check(auvorechnungsimport_mail_receipt_owner("To: nina@gmail.com, friend@gmail.com", function ($a) { return $a === 'nina@gmail.com' ? array(21) : array(); }) === 21, 'owner: another recipient at a public mail provider is no colleague');
check(auvorechnungsimport_mail_receipt_owner("To: volker@club.de, rechnung@lieferant.de", $lookup) === 11, 'owner: a recipient of another domain does not matter');
check(auvorechnungsimport_mail_receipt_owner("To: volker@club.de, volker+x@club.de", $lookup) === 11, 'owner: the employee twice is still alone');
check(auvorechnungsimport_mail_opted_out("To: volker@club.de, info@club.de", $lookup, $optOut) === false, 'mail: a colleague of the same domain in To means probably not private, imported');
check(auvorechnungsimport_mail_opted_out("To: volker@club.de, rechnung@lieferant.de", $lookup, $optOut) === true, 'mail: another recipient of a different domain does not stop the opt-out');
check(auvorechnungsimport_mail_opted_out("To: volker+belege@club.de, volker@club.de", $lookup, $optOut) === true, 'mail: the same employee twice (plus address) is still alone');
check(auvorechnungsimport_mail_opted_out("To: volker@club.de", $lookup, function ($userId) { return null; }) === null, 'mail: an unreadable choice is passed on as unknown');
check(auvorechnungsimport_mail_opted_out("To: info@club.de", $lookup, function ($userId) { return null; }) === false, 'mail: the choice is only read when a mail belongs to an employee');

// Same mail again (Message-ID already on an import).
function getEntity($element)
{
	return '1';
}
class TraceDb
{
	public $rows = array();
	public $fail = false;
	public $sql = '';
	public $columns = array('rowid', 'trace_id');
	public function DDLDescTable($table)
	{
		$rows = array();
		foreach ($this->columns as $c) $rows[] = (object) array('Field' => $c);
		return (object) array('rows' => $rows);
	}
	public function escape($text)
	{
		return addslashes($text);
	}
	public function plimit($n)
	{
		return ' LIMIT '.(int) $n;
	}
	public function query($sql)
	{
		$this->sql = $sql;
		if ($this->fail) return false;
		$hit = array();
		foreach ($this->rows as $id => $trace) {
			if (preg_match("/trace_id IN \\('([^']*)', '([^']*)'\\)/", $sql, $q) && in_array($trace, array($q[1], $q[2]), true)) $hit[] = (object) array('rowid' => $id);
		}
		return (object) array('rows' => $hit);
	}
	public function fetch_object($resql)
	{
		return array_shift($resql->rows) ?: false;
	}
}
$tdb = new TraceDb();
$tdb->rows = array(7 => '<same@x.de>');
check(auvorechnungsimport_find_import_by_trace_id($tdb, '<same@x.de>') === 7, 'same mail: an import with this Message-ID is found');
check(auvorechnungsimport_find_import_by_trace_id($tdb, 'same@x.de') === 7, 'same mail: found with or without angle brackets');
check(auvorechnungsimport_find_import_by_trace_id($tdb, '<other@x.de>') === 0, 'same mail: another Message-ID is a new mail');
check(auvorechnungsimport_find_import_by_trace_id($tdb, '') === 0 && strpos($tdb->sql, '<other@x.de>') !== false, 'same mail: no Message-ID, no lookup (a mail without one is always imported)');
check(strpos($tdb->sql, 'entity IN (1)') !== false, 'same mail: only the current entity');
$tdb->fail = true;
check(auvorechnungsimport_find_import_by_trace_id($tdb, '<same@x.de>') === null, 'same mail: a failed lookup is null, the mail is imported as before');
$tdb->fail = false;
check(auvorechnungsimport_find_import_by_trace_id($tdb, '<'.str_repeat('a', 253)) === 0 && strpos($tdb->sql, "'<".str_repeat('a', 253)."'") !== false, 'same mail: the value cut at the column length is searched as it is stored');
// The schema check caches the columns of a table per request: forget them to test a table without the column.
$cache = new ReflectionProperty('AuvoRechnungsimportSchemaCheck', 'columns');
$cache->setAccessible(true);
$cache->setValue(null, array());
$tdb->columns = array('rowid');
check(auvorechnungsimport_find_import_by_trace_id($tdb, '<same@x.de>') === 0, 'same mail: without the trace_id column nothing is looked up');

if ($failures) {
	echo "mail-owner-tests: $failures of $checks checks FAILED\n";
	exit(1);
}
echo "mail-owner-tests: $checks checks passed\n";
