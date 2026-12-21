<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Which columns the import table has. The columns that later versions added (sql/update_*.sql) only exist after the module was
 * deactivated and activated once, so the code asks before it uses one. One query per request; the answer tells a missing column
 * apart from a failed query. The callers treat both as "no column" (the feature stays off); the setup page shows a failed read
 * as an error.
 */
class AuvoRechnungsimportSchemaCheck
{
	const TABLE = 'auvorechnungsimport_importedinvoice';

	/**
	 * Columns added after the first version: column => update file that adds it. Keep in step with sql/update_*.sql
	 * (tests/schema-check-tests.php fails when an update adds a column that is not listed here).
	 */
	const UPDATE_COLUMNS = array(
		'source' => 'update_001.sql',
		'file_hash' => 'update_001.sql',
		'reminder_count' => 'update_002.sql',
		'last_reminder' => 'update_002.sql',
		'doc_type' => 'update_003.sql',
		'fk_user_expense' => 'update_003.sql',
		'fk_expensereport' => 'update_004.sql',
		'trace_id' => 'update_005.sql',
	);

	/**
	 * Extra fields of the expense report that the module creates when it is activated (only needed with expense receipts on). The
	 * customer number field has its own check, auvorechnungsimport_customer_no_field_exists().
	 */
	const EXPENSE_REPORT_EXTRAFIELDS = array('auvori_kind', 'auvori_title', 'auvori_soc', 'auvori_project', 'auvori_contact', 'auvori_destination');

	/** @var array<string,array<string,bool>|false> table => column (lower case) => true; false: the read failed */
	private static $columns = array();

	/**
	 * Whether the import table has the column; read once per request. False when the column is missing and when the query failed
	 * (missingColumns() tells the two apart).
	 *
	 * @param DoliDB $db
	 * @param string $column Column name
	 * @return bool
	 */
	public static function hasColumn($db, $column)
	{
		$columns = self::columnsOf($db, self::TABLE);
		return is_array($columns) && isset($columns[strtolower($column)]);
	}

	/**
	 * The update columns the database lacks.
	 *
	 * @param DoliDB $db
	 * @return array<string,string>|null column => update file; null when the structure could not be read (a database error)
	 */
	public static function missingColumns($db)
	{
		$columns = self::columnsOf($db, self::TABLE);
		return is_array($columns) ? array_diff_key(self::UPDATE_COLUMNS, $columns) : null;
	}

	/**
	 * What the expense report extra fields lack. Two levels: Dolibarr's definition (llx_extrafields) and the column that holds the
	 * value (llx_expensereport_extrafields). Without the column a value is dropped without an error.
	 *
	 * @param DoliDB $db
	 * @return array{definition:array<int,string>,column:array<int,string>}|null null when Dolibarr's definitions or the table could not
	 *         be read (a database error, not a missing field)
	 */
	public static function missingExpenseReportExtraFields($db)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($db);
		$extrafields->fetch_name_optionals_label('expensereport');
		$columns = self::columnsOf($db, 'expensereport_extrafields');
		if (!empty($extrafields->error) || !is_array($columns)) return null;
		return self::classifyExtraFields(array_keys($extrafields->attributes['expensereport']['label'] ?? array()), array_keys($columns));
	}

	/**
	 * Which of the expense report extra fields have no definition and which have a definition but no column (pure).
	 *
	 * @param array<int,string> $defined Names Dolibarr knows
	 * @param array<int,string> $columns Columns of the extra fields table
	 * @return array{definition:array<int,string>,column:array<int,string>}
	 */
	public static function classifyExtraFields(array $defined, array $columns)
	{
		$noDefinition = array_values(array_diff(self::EXPENSE_REPORT_EXTRAFIELDS, $defined));
		$noColumn = array_values(array_diff(array_intersect(self::EXPENSE_REPORT_EXTRAFIELDS, $defined), $columns));
		return array('definition' => $noDefinition, 'column' => $noColumn);
	}

	/**
	 * Forget what was read (tests).
	 *
	 * @return void
	 */
	public static function reset()
	{
		self::$columns = array();
	}

	/**
	 * Columns of a table (lower case name => true), read once per request; false when the query failed.
	 *
	 * @param DoliDB $db
	 * @param string $table Table name without prefix
	 * @return array<string,bool>|false
	 */
	private static function columnsOf($db, $table)
	{
		if (isset(self::$columns[$table])) return self::$columns[$table];
		$resql = $db->DDLDescTable(MAIN_DB_PREFIX.$table);
		if (!$resql) return self::$columns[$table] = false;
		$columns = array();
		while ($row = $db->fetch_object($resql)) {
			// MySQL answers with "Field", PostgreSQL with "attname".
			$name = strtolower((string) ($row->Field ?? $row->attname ?? ''));
			if ($name !== '') $columns[$name] = true;
		}
		return self::$columns[$table] = $columns;
	}
}
