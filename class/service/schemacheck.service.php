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

	/** @var array<string,bool>|false|null column (lower case) => true; false: the read failed; null: not read yet */
	private static $columns = null;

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
		self::load($db);
		return is_array(self::$columns) && isset(self::$columns[strtolower($column)]);
	}

	/**
	 * The update columns the database lacks.
	 *
	 * @param DoliDB $db
	 * @return array<string,string>|null column => update file; null when the structure could not be read (a database error)
	 */
	public static function missingColumns($db)
	{
		self::load($db);
		return is_array(self::$columns) ? array_diff_key(self::UPDATE_COLUMNS, self::$columns) : null;
	}

	/**
	 * The extra fields of the expense report that Dolibarr does not know (the module creates them when it is activated).
	 *
	 * @param DoliDB $db
	 * @return array<int,string>
	 */
	public static function missingExpenseReportExtraFields($db)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($db);
		$extrafields->fetch_name_optionals_label('expensereport');
		return array_values(array_diff(self::EXPENSE_REPORT_EXTRAFIELDS, array_keys($extrafields->attributes['expensereport']['label'] ?? array())));
	}

	/**
	 * Forget what was read (tests).
	 *
	 * @return void
	 */
	public static function reset()
	{
		self::$columns = null;
	}

	/**
	 * @param DoliDB $db
	 * @return void
	 */
	private static function load($db)
	{
		if (self::$columns !== null) return;
		$resql = $db->DDLDescTable(MAIN_DB_PREFIX.self::TABLE);
		if (!$resql) {
			self::$columns = false;
			return;
		}
		self::$columns = array();
		while ($row = $db->fetch_object($resql)) {
			// MySQL answers with "Field", PostgreSQL with "attname".
			$name = strtolower((string) ($row->Field ?? $row->attname ?? ''));
			if ($name !== '') self::$columns[$name] = true;
		}
	}
}
