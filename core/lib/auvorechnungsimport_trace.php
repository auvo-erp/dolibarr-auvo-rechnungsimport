<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Trace ID of an import: a tracking number like a parcel's, to find an import from where it came from. For the Email
 * Collector it is the mail's Message-ID, stored as it is in the header (with angle brackets), so it can be pasted into
 * the mail server's message trace. The column comes with update_005.sql; before the module is reactivated there is
 * none and nothing is stored.
 */

/** Length of the column trace_id; longer values are cut. */
if (!defined('AUVORECHNUNGSIMPORT_TRACE_ID_LENGTH')) define('AUVORECHNUNGSIMPORT_TRACE_ID_LENGTH', 255);

/**
 * A trace ID as stored: line breaks and surrounding space removed, cut to the column length.
 * Nothing else is changed.
 *
 * @param string $value
 * @return string
 */
function auvorechnungsimport_trace_id_clean($value)
{
	$value = trim((string) preg_replace('/[\r\n\t]+/', '', (string) $value));
	return function_exists('mb_substr') ? mb_substr($value, 0, AUVORECHNUNGSIMPORT_TRACE_ID_LENGTH) : substr($value, 0, AUVORECHNUNGSIMPORT_TRACE_ID_LENGTH);
}

/**
 * Search text for a trace ID: without angle brackets, so "<abc@x>" and "abc@x" both find it.
 *
 * @param string $value
 * @return string
 */
function auvorechnungsimport_trace_id_search($value)
{
	return trim(str_replace(array('<', '>'), '', auvorechnungsimport_trace_id_clean($value)));
}

/**
 * Whether the import table has the trace_id column (update_005.sql); checked once per request.
 *
 * @param DoliDB $db
 * @return bool
 */
function auvorechnungsimport_has_trace_id_column($db)
{
	static $hasColumn = null;
	if ($hasColumn === null) {
		$resql = $db->DDLDescTable(MAIN_DB_PREFIX.'auvorechnungsimport_importedinvoice', 'trace_id');
		$hasColumn = $resql && $db->num_rows($resql) > 0;
	}
	return $hasColumn;
}

