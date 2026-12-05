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
 * Rule: the addresses in To and Cc first (mail sent to an employee's address or forwarded to them), then the sender
 * (an employee mails their receipt to a shared address). Exactly one employee in a step wins; several or none in To/Cc
 * go on to the sender; several or none there leave the import an invoice.
 */

/**
 * Email addresses in one header field (To, Cc, From, ...) of raw mail headers, lower case, without duplicates.
 * Folded lines, display names, quoted names with commas and MIME-encoded words are handled.
 *
 * @param string $headers Raw mail headers
 * @param string $field   Header name, e.g. "To"
 * @return array<int,string>
 */
function auvorechnungsimport_mail_header_addresses($headers, $field)
{
	// Unfold continuation lines (RFC 5322), then take every line of this field.
	$unfolded = preg_replace("/\r?\n[ \t]+/", ' ', (string) $headers);
	if (!preg_match_all('/^'.preg_quote($field, '/').':[ \t]*(.*)$/im', (string) $unfolded, $matches)) return array();
	$addresses = array();
	foreach ($matches[1] as $value) {
		// Encoded display names ("=?UTF-8?Q?M=C3=BCller?=") do not hide addresses, but decode for names with commas.
		if (function_exists('iconv_mime_decode')) {
			$decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
			if (is_string($decoded) && $decoded !== '') $value = $decoded;
		}
		// Quoted display names may hold commas or "@": drop them before looking for addresses.
		$value = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '', $value);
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
	$unfolded = preg_replace("/\r?\n[ \t]+/", ' ', (string) $headers);
	if (!preg_match('/^Message-ID:[ \t]*(.*?)[ \t]*\r?$/im', (string) $unfolded, $m)) return '';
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
 * The employee a mail belongs to, 0 for none (see the rule above).
 *
 * @param string   $headers Raw mail headers
 * @param callable $lookup  function (string $address): array<int,int> ids of active users with that email who may have
 *                          own expense receipts
 * @return int
 */
function auvorechnungsimport_mail_receipt_owner($headers, callable $lookup)
{
	$steps = array(
		array_merge(auvorechnungsimport_mail_header_addresses($headers, 'To'), auvorechnungsimport_mail_header_addresses($headers, 'Cc')),
		auvorechnungsimport_mail_header_addresses($headers, 'From'),
	);
	foreach ($steps as $addresses) {
		$owners = array();
		foreach ($addresses as $address) {
			foreach (auvorechnungsimport_mail_address_variants($address) as $variant) {
				foreach ((array) $lookup($variant) as $userId) {
					if ((int) $userId > 0) $owners[(int) $userId] = true;
				}
			}
		}
		if (count($owners) === 1) return (int) array_key_first($owners);
	}
	return 0;
}
