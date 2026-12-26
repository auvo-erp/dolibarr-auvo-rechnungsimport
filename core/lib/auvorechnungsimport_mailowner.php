<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Email Collector (#29): which employee a mailed receipt belongs to. Pure functions without Dolibarr, so the tests can
 * load them; the user lookup is passed in.
 *
 * Rule: the addresses in To first (mail sent to an employee's address or forwarded to them), then the sender (an
 * employee mails their receipt to a shared address). Cc does not count: a colleague in copy of a supplier invoice must
 * not take it out of the invoice review. Exactly one employee in a step wins; several or none in To
 * go on to the sender; several or none there leave the import an invoice.
 */

/**
 * Raw mail headers with folded lines joined (RFC 5322).
 *
 * @param string $headers
 * @return string
 */
function auvorechnungsimport_mail_unfold_headers($headers)
{
	return (string) preg_replace("/\r?\n[ \t]+/", ' ', (string) $headers);
}

/**
 * Email addresses in one header field (To, Cc, From, ...) of raw mail headers, lower case, without duplicates.
 * Folded lines, display names and quoted names with commas are handled. MIME-encoded display names are not decoded:
 * an "@" in them stays encoded (=40), so an address hidden in a name is never taken.
 *
 * @param string $headers Raw mail headers
 * @param string $field   Header name, e.g. "To"
 * @return array<int,string>
 */
function auvorechnungsimport_mail_header_addresses($headers, $field)
{
	// Every line of this field, folded lines joined.
	$unfolded = auvorechnungsimport_mail_unfold_headers($headers);
	if (!preg_match_all('/^'.preg_quote($field, '/').':[ \t]*(.*)$/im', $unfolded, $matches)) return array();
	$addresses = array();
	foreach ($matches[1] as $value) {
		// Quoted display names may hold commas or "@": drop them before looking for addresses.
		$value = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '', $value);
		// Comments in parentheses are no recipients: "alex@firma.de (office@firma.de)".
		do {
			$value = preg_replace('/\\((?:[^()\\\\]|\\\\.)*\\)/', '', (string) $value, -1, $removed);
		} while ($removed);
		if (!preg_match_all('/[A-Z0-9._%+\'-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', (string) $value, $found)) continue;
		foreach ($found[0] as $address) $addresses[] = strtolower($address);
	}
	return array_values(array_unique($addresses));
}

/**
 * The Message-ID of raw mail headers as it is written there (angle brackets kept, a folded line joined), '' for none.
 * Used as trace ID of the import, so it can be pasted into the mail server's message trace.
 *
 * @param string $headers Raw mail headers
 * @return string
 */
function auvorechnungsimport_mail_message_id($headers)
{
	$unfolded = auvorechnungsimport_mail_unfold_headers($headers);
	if (!preg_match('/^Message-ID:[ \t]*(.*?)[ \t]*\r?$/im', $unfolded, $m)) return '';
	return trim($m[1]);
}

/**
 * The addresses to look up for one mail address: itself and, for a plus address ("volker+belege@club.de"), the address
 * without the tag ("volker@club.de").
 *
 * @param string $address Lower case address
 * @return array<int,string>
 */
function auvorechnungsimport_mail_address_variants($address)
{
	$variants = array((string) $address);
	if (preg_match('/^([^+@]+)\+[^@]*(@.+)$/', (string) $address, $m)) $variants[] = $m[1].$m[2];
	return $variants;
}

/**
 * Public mail providers: an address there says nothing about a company, so the "same domain" rule does not apply to them.
 *
 * @return string[]
 */
function auvorechnungsimport_public_mail_domains()
{
	static $domains = array('gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'yahoo.com', 'icloud.com', 'gmx.de', 'gmx.net', 'web.de', 't-online.de', 'freenet.de', 'proton.me', 'protonmail.com');
	return $domains;
}

/** Domain of a lower case address (the part after the last @), '' for none. */
function auvorechnungsimport_mail_domain($address)
{
	$at = strrchr((string) $address, '@');
	return $at === false ? '' : substr($at, 1);
}

/**
 * The employee a mail belongs to, 0 for none (see the rule above). Also 0 when To holds another recipient of the employee's
 * domain: such a mail is probably not private.
 *
 * @param string   $headers Raw mail headers
 * @param callable $lookup  function (string $address): array<int,int> ids of active users with that email who may have
 *                          own expense receipts
 * @param bool     $bySender Also try the sender (From) when To names no single employee
 * @return int
 */
function auvorechnungsimport_mail_receipt_owner($headers, callable $lookup, $bySender = false)
{
	$steps = array('To' => auvorechnungsimport_mail_header_addresses($headers, 'To'));
	if ($bySender) $steps['From'] = auvorechnungsimport_mail_header_addresses($headers, 'From');
	foreach ($steps as $field => $addresses) {
		$owners = array();     // user id => true
		$ownAddress = array(); // address => true, for every address that belongs to an employee
		foreach ($addresses as $address) {
			foreach (auvorechnungsimport_mail_address_variants($address) as $variant) {
				foreach ((array) $lookup($variant) as $userId) {
					if ((int) $userId > 0) {
						$owners[(int) $userId] = true;
						$ownAddress[$address] = true;
					}
				}
			}
		}
		if (count($owners) !== 1) continue;
		if ($field === 'To') {
			// Another recipient from the company of the employee means the mail is probably not private (it goes to
			// accounting, not to "my receipts"). Recipients of other domains and of public mail providers do not matter.
			$ownDomains = array_map('auvorechnungsimport_mail_domain', array_keys($ownAddress));
			foreach ($addresses as $address) {
				$domain = auvorechnungsimport_mail_domain($address);
				if (!isset($ownAddress[$address]) && in_array($domain, $ownDomains, true) && !in_array($domain, auvorechnungsimport_public_mail_domains(), true)) return 0;
			}
		}
		return (int) array_key_first($owners);
	}
	return 0;
}

/** Name of the user parameter (llx_user_param) that holds an employee's choice not to get receipts by email. */
if (!defined('AUVORECHNUNGSIMPORT_MAIL_OPT_OUT_PARAM')) define('AUVORECHNUNGSIMPORT_MAIL_OPT_OUT_PARAM', 'AUVORECHNUNGSIMPORT_MAIL_RECEIPTS_OFF');

/**
 * Whether an employee has opted out of receipts by email (#49). The stored value is the time of the acknowledgement of the duty
 * to upload receipts (UTC), so it can be shown later; an empty value means "on". It reads the table directly (not
 * $user->conf): the collector asks for the employee a mail belongs to, not for the logged in user, and a User object per mail
 * would cost more than this one query.
 *
 * @param DoliDB $db
 * @param int    $userId Employee (Dolibarr user)
 * @param int    $entity Entity of the user parameter
 * @return bool|null null when the choice could not be read (a database error): the caller must not guess
 */
function auvorechnungsimport_user_mail_opt_out($db, $userId, $entity)
{
	if ((int) $userId <= 0) return false;
	$resql = $db->query("SELECT value FROM ".MAIN_DB_PREFIX."user_param WHERE fk_user = ".((int) $userId)." AND entity = ".((int) $entity)
		." AND param = '".$db->escape(AUVORECHNUNGSIMPORT_MAIL_OPT_OUT_PARAM)."'");
	if (!$resql) return null;
	$obj = $db->fetch_object($resql);
	return $obj && trim((string) $obj->value) !== '';
}

/**
 * Whether a mail is not imported because the employee it is addressed to (To, never the sender) has opted out. The sender
 * fallback of auvorechnungsimport_mail_receipt_owner() is left out on purpose: an employee who sends something to the collector
 * themselves wants it imported.
 *
 * @param string   $headers Raw mail headers
 * @param callable $lookup  see auvorechnungsimport_mail_receipt_owner()
 * @param callable $optOut  function (int $userId): ?bool the choice of the employee, null when it could not be read
 * @return bool|null null when the choice could not be read
 */
function auvorechnungsimport_mail_opted_out($headers, callable $lookup, callable $optOut)
{
	$owner = auvorechnungsimport_mail_receipt_owner($headers, $lookup, false);
	if ($owner <= 0) return false;
	return $optOut($owner);
}

/**
 * Save an employee's choice (the own receipts page) with Dolibarr's own helper for user parameters. The value is the time of
 * the acknowledgement of the duty to upload (UTC); switching it off removes the parameter. An empty value always means "on".
 *
 * @param DoliDB $db
 * @param Conf   $conf
 * @param User   $user   The employee (also the one who is logged in: the page only changes the own choice)
 * @param bool   $optOut True: no receipts by email
 * @return bool
 */
function auvorechnungsimport_set_user_mail_opt_out($db, $conf, $user, $optOut)
{
	if ((int) $user->id <= 0) return false;
	// Not part of main.inc.php; the tests define their own stub.
	if (!function_exists('dol_set_user_param')) require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
	return dol_set_user_param($db, $conf, $user, array(AUVORECHNUNGSIMPORT_MAIL_OPT_OUT_PARAM => $optOut ? gmdate('Y-m-d H:i:s') : '')) > 0;
}
