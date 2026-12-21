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
	 * Extra fields the module creates when it is activated: element type => names. The expense report fields are only needed with
	 * expense receipts switched on, the customer number field only when the customer number goes to an extra field.
	 */
	const EXTRAFIELDS = array(
		'expensereport' => array('auvori_kind', 'auvori_title', 'auvori_soc', 'auvori_project', 'auvori_contact', 'auvori_destination'),
		'societe' => array('auvori_customer_no'),
	);

	/** @var array<string,bool>|null column (lower case) => true, null: not read yet */
	private static $columns = null;

	/** @var bool The last read failed */
	private static $failed = false;

	/**
	 * The update columns that are not among the existing ones (pure).
	 *
	 * @param array<int,string> $existing Names of the existing columns
	 * @return array<string,string> column => update file
	 */
	public static function missing(array $existing)
	{
		$existing = array_flip(array_map('strtolower', $existing));
		$missing = array();
		foreach (self::UPDATE_COLUMNS as $column => $file) {
			if (!isset($existing[$column])) $missing[$column] = $file;
		}
		return $missing;
	}

	/**
	 * Whether the import table has the column; read once per request. False when the column is missing and when the query failed
	 * (see failed()).
	 *
	 * @param DoliDB $db
	 * @param string $column Column name
	 * @return bool
	 */
	public static function hasColumn($db, $column)
	{
		self::load($db);
		return isset(self::$columns[strtolower($column)]);
	}

	/**
	 * Whether the structure of the table could not be read (a database error, not a missing column).
	 *
	 * @param DoliDB $db
	 * @return bool
	 */
	public static function failed($db)
	{
		self::load($db);
		return self::$failed;
	}

	/**
	 * The update columns the database lacks, empty when it is complete or could not be read (see failed()).
	 *
	 * @param DoliDB $db
	 * @return array<string,string> column => update file
	 */
	public static function missingColumns($db)
	{
		self::load($db);
		return self::$failed ? array() : self::missing(array_keys(self::$columns));
	}

	/**
	 * The extra fields of an element type that do not exist (pure).
	 *
	 * @param string            $elementType Element type, a key of EXTRAFIELDS
	 * @param array<int,string> $existing    Names of the existing extra fields of that element type
	 * @return array<int,string>
	 */
	public static function missingExtraFields($elementType, array $existing)
	{
		return array_values(array_diff(self::EXTRAFIELDS[$elementType] ?? array(), $existing));
	}

	/**
	 * The module's extra fields of an element type that Dolibarr does not know (the module creates them when it is activated).
	 *
	 * @param DoliDB $db
	 * @param string $elementType Element type, a key of EXTRAFIELDS
	 * @return array<int,string>
	 */
	public static function missingExtraFieldsOf($db, $elementType)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($db);
		$extrafields->fetch_name_optionals_label($elementType);
		return self::missingExtraFields($elementType, array_keys($extrafields->attributes[$elementType]['label'] ?? array()));
	}

	/**
	 * Forget what was read (tests).
	 *
	 * @return void
	 */
	public static function reset()
	{
		self::$columns = null;
		self::$failed = false;
	}

	/**
	 * @param DoliDB $db
	 * @return void
	 */
	private static function load($db)
	{
		if (self::$columns !== null) return;
		self::$columns = array();
		$resql = $db->DDLDescTable(MAIN_DB_PREFIX.self::TABLE);
		if (!$resql) {
			self::$failed = true;
			return;
		}
		while ($row = $db->fetch_object($resql)) {
			// MySQL answers with "Field", PostgreSQL with "attname".
			$name = strtolower((string) ($row->Field ?? $row->attname ?? ''));
			if ($name !== '') self::$columns[$name] = true;
		}
	}
}
