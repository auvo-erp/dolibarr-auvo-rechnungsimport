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

require_once dirname(__DIR__, 2).'/class/service/schemacheck.service.php';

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
	return AuvoRechnungsimportSchemaCheck::hasColumn($db, 'trace_id');
}

/**
 * Id of an import that already carries this trace ID (Message-ID) in the current entity, 0 for none. The same mail can reach
 * the collector more than once, for example as the message in the mailboxes of two recipients. A hit means the mail was
 * imported completely: the import rows of a mail that failed are rolled back with the collector's transaction. With or
 * without angle brackets finds it, and a value cut at the column length too (it may have lost its closing bracket). The column has no index: one scan per employee mail.
 *
 * @param DoliDB $db
 * @param string $traceId As stored (see auvorechnungsimport_trace_id_clean())
 * @return int|null null when the lookup failed: the caller treats the mail as new (the file hash check still applies)
 */
function auvorechnungsimport_find_import_by_trace_id($db, $traceId)
{
	$bare = auvorechnungsimport_trace_id_search($traceId);
	if ($bare === '' || !auvorechnungsimport_has_trace_id_column($db)) return 0;
	$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE trace_id IN ('".implode("', '", array_map(array($db, 'escape'), array_unique(array($bare, '<'.$bare.'>', $traceId))))."')"
		." AND entity IN (".getEntity('importedinvoice').")".$db->plimit(1));
	if (!$resql) return null;
	$obj = $db->fetch_object($resql);
	return $obj ? (int) $obj->rowid : 0;
}
