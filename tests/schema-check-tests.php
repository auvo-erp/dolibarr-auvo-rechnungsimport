<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * CLI test of the schema check: missing columns, a failed query, one query per request, and the list of update columns against
 * sql/update_*.sql. Needs no Dolibarr: php tests/schema-check-tests.php
 */

define('MAIN_DB_PREFIX', 'llx_');
require_once __DIR__.'/../class/service/schemacheck.service.php';

$checks = 0;

/**
 * @param bool   $condition
 * @param string $message
 * @return void
 */
function check($condition, $message)
{
	global $checks;
	$checks++;
	if (!$condition) {
		fwrite(STDERR, "FAIL: $message\n");
		exit(1);
	}
}

/** Database stub: DDLDescTable() answers with the given columns, or fails. */
class SchemaStubDb
{
	public $queries = 0;
	private $columns;
	private $rows = array();
	/** @var array<int,string>|null Columns of llx_expensereport_extrafields, null: the query fails */
	public $extraColumns = array();

	/**
	 * @param array<int,string>|null $columns Columns, null: the query fails
	 */
	public function __construct($columns)
	{
		$this->columns = $columns;
	}

	public function DDLDescTable($table, $field = '')
	{
		$this->queries++;
		$columns = $table === MAIN_DB_PREFIX.'expensereport_extrafields' ? $this->extraColumns : $this->columns;
		if ($columns === null) return false;
		$this->rows = $columns;
		return true;
	}

	/** @var string Name of the column property: MySQL "Field", PostgreSQL "attname" */
	public $property = 'Field';

	public function fetch_object($resql)
	{
		$field = array_shift($this->rows);
		return $field === null ? false : (object) array($this->property => $field);
	}
}

$all = array_merge(array('rowid', 'ref', 'status'), array_keys(AuvoRechnungsimportSchemaCheck::UPDATE_COLUMNS));

// Complete schema.
AuvoRechnungsimportSchemaCheck::reset();
$db = new SchemaStubDb($all);
check(AuvoRechnungsimportSchemaCheck::missingColumns($db) === array(), 'complete schema: nothing missing');
check(AuvoRechnungsimportSchemaCheck::hasColumn($db, 'doc_type') && AuvoRechnungsimportSchemaCheck::hasColumn($db, 'TRACE_ID'), 'columns are found, in any case');
check($db->queries === 1, 'one query per request, not one per column');

// PostgreSQL answers with "attname" instead of "Field".
AuvoRechnungsimportSchemaCheck::reset();
$db = new SchemaStubDb($all);
$db->property = 'attname';
check(AuvoRechnungsimportSchemaCheck::missingColumns($db) === array() && AuvoRechnungsimportSchemaCheck::hasColumn($db, 'doc_type'), 'PostgreSQL rows (attname) are read as well');

// One column missing.
AuvoRechnungsimportSchemaCheck::reset();
$db = new SchemaStubDb(array_values(array_diff($all, array('trace_id'))));
check(AuvoRechnungsimportSchemaCheck::missingColumns($db) === array('trace_id' => 'update_005.sql'), 'one missing column with its update file');
check(!AuvoRechnungsimportSchemaCheck::hasColumn($db, 'trace_id') && AuvoRechnungsimportSchemaCheck::hasColumn($db, 'doc_type'), 'only the missing column is reported absent');

// Several columns missing (a database from before update_003).
AuvoRechnungsimportSchemaCheck::reset();
$db = new SchemaStubDb(array_values(array_diff($all, array('doc_type', 'fk_user_expense', 'fk_expensereport', 'trace_id'))));
$missing = AuvoRechnungsimportSchemaCheck::missingColumns($db);
check(array_keys($missing) === array('doc_type', 'fk_user_expense', 'fk_expensereport', 'trace_id'), 'several missing columns are all listed');
check(array_values(array_unique($missing)) === array('update_003.sql', 'update_004.sql', 'update_005.sql'), 'with the update files that add them');

// The base table only (no update ever ran).
AuvoRechnungsimportSchemaCheck::reset();
$db = new SchemaStubDb(array('rowid', 'ref', 'status'));
check(count(AuvoRechnungsimportSchemaCheck::missingColumns($db)) === count(AuvoRechnungsimportSchemaCheck::UPDATE_COLUMNS), 'the base table lacks every update column');

// The extra fields of the expense report against the module descriptor that creates them.
$moduleDescriptor = (string) file_get_contents(__DIR__.'/../core/modules/modAuvoRechnungsimport.class.php');
foreach (AuvoRechnungsimportSchemaCheck::EXPENSE_REPORT_EXTRAFIELDS as $name) {
	check(strpos($moduleDescriptor, "'".$name."' => array(") !== false, "extra field $name is created by the module descriptor");
}
preg_match_all("/'(auvori_(?!customer_no)\\w+)' => array\\('AuvoRechnungsimportEfReport/", $moduleDescriptor, $created);
check(count($created[1]) === count(AuvoRechnungsimportSchemaCheck::EXPENSE_REPORT_EXTRAFIELDS) && !array_diff($created[1], AuvoRechnungsimportSchemaCheck::EXPENSE_REPORT_EXTRAFIELDS), 'the descriptor creates exactly the registered expense report extra fields (a new one must be registered)');

// Definition (llx_extrafields) and column (llx_expensereport_extrafields) are two levels.
$all6 = AuvoRechnungsimportSchemaCheck::EXPENSE_REPORT_EXTRAFIELDS;
$classify = array('AuvoRechnungsimportSchemaCheck', 'classifyExtraFields');
check(call_user_func($classify, $all6, $all6) === array('definition' => array(), 'column' => array()), 'extra fields: all defined with a column, nothing missing');
check(call_user_func($classify, array(), array()) === array('definition' => $all6, 'column' => array()), 'extra fields: no definition at all');
check(call_user_func($classify, array_diff($all6, array('auvori_title')), $all6)['definition'] === array('auvori_title'), 'extra fields: only the title lacks a definition');
check(call_user_func($classify, $all6, array_diff($all6, array('auvori_kind'))) === array('definition' => array(), 'column' => array('auvori_kind')), 'extra fields: defined, but the column is missing');
check(call_user_func($classify, array('auvori_kind'), array('auvori_kind', 'auvori_title'))['definition'] === array_values(array_diff($all6, array('auvori_kind'))), 'extra fields: a column without a definition counts as no definition');

// The reading part with a stub of Dolibarr's ExtraFields (definitions, error).
$fakeRoot = sys_get_temp_dir().'/schema-check-'.getmypid();
mkdir($fakeRoot.'/core/class', 0777, true);
file_put_contents($fakeRoot.'/core/class/extrafields.class.php', "<?php\n");
define('DOL_DOCUMENT_ROOT', $fakeRoot);
class ExtraFields
{
	public static $labels = array();
	public static $nextError = '';
	public $attributes = array();
	public $error = '';
	public function __construct($db)
	{
	}
	public function fetch_name_optionals_label($elementType)
	{
		$this->attributes[$elementType]['label'] = self::$labels;
		$this->error = self::$nextError;
		return self::$labels;
	}
}
$labels = array_fill_keys($all6, 'x');
AuvoRechnungsimportSchemaCheck::reset();
ExtraFields::$labels = $labels;
$db = new SchemaStubDb($all);
$db->extraColumns = $all6;
check(AuvoRechnungsimportSchemaCheck::missingExpenseReportExtraFields($db) === array('definition' => array(), 'column' => array()), 'reading: all six extra fields present');
AuvoRechnungsimportSchemaCheck::reset();
ExtraFields::$labels = array_diff_key($labels, array('auvori_project' => 1));
check(AuvoRechnungsimportSchemaCheck::missingExpenseReportExtraFields($db)['definition'] === array('auvori_project'), 'reading: only the project definition is missing');
AuvoRechnungsimportSchemaCheck::reset();
ExtraFields::$labels = $labels;
$db->extraColumns = array_diff($all6, array('auvori_destination'));
check(AuvoRechnungsimportSchemaCheck::missingExpenseReportExtraFields($db)['column'] === array('auvori_destination'), 'reading: definition there, column missing');
AuvoRechnungsimportSchemaCheck::reset();
ExtraFields::$labels = array();
ExtraFields::$nextError = 'DB_ERROR_NOSUCHTABLE';
$db->extraColumns = $all6;
check(AuvoRechnungsimportSchemaCheck::missingExpenseReportExtraFields($db) === null, 'reading: an error while loading the definitions is not reported as six missing fields');
AuvoRechnungsimportSchemaCheck::reset();
ExtraFields::$nextError = '';
ExtraFields::$labels = $labels;
$db->extraColumns = null;
check(AuvoRechnungsimportSchemaCheck::missingExpenseReportExtraFields($db) === null, 'reading: a failed read of the extra fields table is an error as well');
AuvoRechnungsimportSchemaCheck::reset();
unlink($fakeRoot.'/core/class/extrafields.class.php');
rmdir($fakeRoot.'/core/class');
rmdir($fakeRoot.'/core');
rmdir($fakeRoot);

// A failed query is not a missing column.
AuvoRechnungsimportSchemaCheck::reset();
$db = new SchemaStubDb(null);
check(AuvoRechnungsimportSchemaCheck::missingColumns($db) === null, 'a failed query is reported as failed (null), not as missing columns');
check(!AuvoRechnungsimportSchemaCheck::hasColumn($db, 'doc_type'), 'a failed query has no column (the callers stay on the safe side)');
check($db->queries === 1, 'a failed read is not repeated within the request');
AuvoRechnungsimportSchemaCheck::reset();

// The list against the update scripts: an update that adds a column must register it.
$added = array();
foreach (glob(__DIR__.'/../sql/update_*.sql') as $file) {
	if (preg_match_all('/ADD\s+COLUMN\s+(\w+)/i', (string) file_get_contents($file), $matches)) {
		foreach ($matches[1] as $column) $added[strtolower($column)] = basename($file);
	}
}
check($added !== array(), 'the update scripts were found');
foreach ($added as $column => $file) {
	check((AuvoRechnungsimportSchemaCheck::UPDATE_COLUMNS[$column] ?? null) === $file, "update column $column ($file) is registered in the schema check with that file");
}
foreach (AuvoRechnungsimportSchemaCheck::UPDATE_COLUMNS as $column => $file) {
	check(isset($added[$column]), "registered column $column exists in an update script");
}

echo "OK: $checks schema check checks passed.\n";
