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
		if ($this->columns === null) return false;
		$this->rows = $this->columns;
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
check(!AuvoRechnungsimportSchemaCheck::failed($db), 'complete schema: no failure');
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

// Extra fields.
check(AuvoRechnungsimportSchemaCheck::missingExtraFields('expensereport', AuvoRechnungsimportSchemaCheck::EXTRAFIELDS['expensereport']) === array(), 'all expense report extra fields present: nothing missing');
check(AuvoRechnungsimportSchemaCheck::missingExtraFields('expensereport', array('auvori_kind', 'auvori_title')) === array('auvori_soc', 'auvori_project', 'auvori_contact', 'auvori_destination'), 'missing expense report extra fields are listed');
check(AuvoRechnungsimportSchemaCheck::missingExtraFields('societe', array('other')) === array('auvori_customer_no'), 'a missing customer number field');
check(AuvoRechnungsimportSchemaCheck::missingExtraFields('unknown', array()) === array(), 'an unknown element type has nothing to check');
$moduleDescriptor = (string) file_get_contents(__DIR__.'/../core/modules/modAuvoRechnungsimport.class.php');
foreach (AuvoRechnungsimportSchemaCheck::EXTRAFIELDS as $elementType => $names) {
	foreach ($names as $name) check(strpos($moduleDescriptor, "'".$name."'") !== false, "extra field $name is created by the module descriptor");
}

// A failed query is not a missing column.
AuvoRechnungsimportSchemaCheck::reset();
$db = new SchemaStubDb(null);
check(AuvoRechnungsimportSchemaCheck::failed($db), 'failed query is reported as failed');
check(AuvoRechnungsimportSchemaCheck::missingColumns($db) === array(), 'a failed query lists no missing columns');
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
	check(isset(AuvoRechnungsimportSchemaCheck::UPDATE_COLUMNS[$column]), "update column $column ($file) is registered in the schema check");
	check(AuvoRechnungsimportSchemaCheck::UPDATE_COLUMNS[$column] === $file, "update column $column is attributed to $file");
}
foreach (AuvoRechnungsimportSchemaCheck::UPDATE_COLUMNS as $column => $file) {
	check(isset($added[$column]), "registered column $column exists in an update script");
}

echo "OK: $checks schema check checks passed.\n";
