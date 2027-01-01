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
 * CLI test: one supplier article number on several articles (recurring invoices: same number, other description).
 * The real number stays traceable in the supplier description, a replacement reference is never read as a supplier number,
 * and a shared number proposes an article only through the learned description. Needs no Dolibarr:
 * php tests/supplier-ref-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_newproduct.php';

$checks = 0;
function check($condition, $message)
{
	global $checks;
	$checks++;
	if (!$condition) {
		fwrite(STDERR, "FAIL: $message\n");
		exit(1);
	}
}

$A = 101;
$B = 102;
$N = AUVORECHNUNGSIMPORT_SUPPLIER_REF_NOTE;

// --- The note in the supplier description ---
check(auvorechnungsimport_supplier_ref_from_note('') === '', 'no description, no number');
check(auvorechnungsimport_supplier_ref_from_note('Hetzner; '.$N.'TESTSSD_RECURRING') === 'TESTSSD_RECURRING', 'number read from a longer description');
check(auvorechnungsimport_supplier_ref_note_apply('', 'TESTSSD_RECURRING', 'S0013') === $N.'TESTSSD_RECURRING', 'replacement stored: the real number is noted');
check(auvorechnungsimport_supplier_ref_note_apply('', 'TESTSSD_RECURRING', 'TESTSSD_RECURRING') === '', 'real number stored: no note');
check(auvorechnungsimport_supplier_ref_note_apply('', 'testssd_recurring', 'TESTSSD_RECURRING') === '', 'same number in other case: no note');
check(auvorechnungsimport_supplier_ref_note_apply('Hetzner', 'X1', 'S0013') === 'Hetzner; '.$N.'X1', 'other text of the description stays');
check(auvorechnungsimport_supplier_ref_note_apply('Hetzner; '.$N.'OLD', 'X1', 'S0013') === 'Hetzner; '.$N.'X1', 'an older note is replaced, not doubled');
check(auvorechnungsimport_supplier_ref_note_apply('Hetzner; '.$N.'X1', 'X1', 'X1') === 'Hetzner', 'the number is stored itself: the note goes, the text stays');
check(auvorechnungsimport_supplier_ref_note_apply($N.'X1', '', 'S0013') === $N.'X1', 'a line without a number leaves the note alone');
check(auvorechnungsimport_supplier_ref_from_note(auvorechnungsimport_supplier_ref_note_apply('', 'AB;1', 'S1')) === 'AB;1', 'a number with a semicolon is read back whole');
check(auvorechnungsimport_supplier_ref_note_apply('Gehaeuse;', 'X1', 'X1') === 'Gehaeuse;', 'no note to handle: the description is not touched');
check(auvorechnungsimport_supplier_ref_note_apply("Geh\xE4use", 'X1', 'S0013') === "Geh\xE4use; ".$N.'X1', 'not valid UTF-8 without a note: the text stays, the note is added');
check(auvorechnungsimport_supplier_ref_note_apply("Geh\xE4use; ".$N.'X0', 'X1', 'S0013') === "Geh\xE4use; ".$N.'X0', 'not valid UTF-8 with an old note: the description is left as it is');
// Renamed internal reference later: the note names the real number, the old replacement in ref_fourn is not read as one.
$row = array('desc' => $N.'TESTSSD_RECURRING', 'ref_fourn' => 'S0080');
check(auvorechnungsimport_supplier_ref_from_note($row['desc']) === 'TESTSSD_RECURRING', 'after the internal reference changed, the real number is still known');

// --- Which article a line gets ---
$pick = function (array $byRef, $byLabel, $shared) {
	$d = auvorechnungsimport_pick_by_supplier_ref($byRef, $byLabel, $shared);
	return $d['product'].($d['hold'] ? '!' : '');
};
// Shared number (two articles carry it, or it was learned for several): only the learned description decides.
check($pick(array($A, $B), $B, true) === $B.'!', 'shared: the learned description of B decides');
check($pick(array($A, $B), $A, true) === $A.'!', 'shared: the learned description of A decides');
check($pick(array($A, $B), 0, true) === '0!', 'shared, description not learned: no proposal, weak paths closed');
check($pick(array($A, $B), 0, false) === '0!', 'two articles carry the number, nothing learned: no proposal');
check($pick(array($A), $B, true) === $B.'!', 'marked shared, only A carries it: the learned description of B decides');
check($pick(array($A), 0, true) === '0!', 'marked shared, nothing learned: no proposal although only A carries it');
// Unique number.
check($pick(array($A), 0, false) === (string) $A, 'unique number, nothing else known: that article');
check($pick(array($A), $A, false) === (string) $A, 'unique number, learned description agrees');
check($pick(array($A, $A), 0, false) === (string) $A, 'the same article twice is one article');
check($pick(array($A), $B, false) === '0!', 'unique number, learned description names another article: contradiction, no proposal, left to the user');
// Number unknown: the other steps decide as before.
check($pick(array(), 0, false) === '0', 'number unknown: nothing, the later steps go on');
check($pick(array(), $B, false) === '0', 'number unknown, description learned: the later learned-description step decides');

// --- Recurring invoices (description learned per article, number shared) ---
$labelMap = array('server a' => $A, 'server b' => $B);
$prices = array(array('id' => $A, 'ref_fourn' => 'TESTSSD_RECURRING', 'desc' => ''), array('id' => $B, 'ref_fourn' => 'S0013', 'desc' => $N.'TESTSSD_RECURRING'));
$byRef = function ($ref) use ($prices) {
	$ids = array();
	foreach ($prices as $p) {
		$noted = auvorechnungsimport_supplier_ref_from_note($p['desc']);
		if ($noted !== '' ? strcasecmp($noted, $ref) === 0 : strcasecmp($p['ref_fourn'], $ref) === 0) $ids[] = $p['id'];
	}
	return $ids;
};
foreach (array('server a' => $A, 'server b' => $B, 'server c' => 0) as $label => $expected) {
	check($pick($byRef('TESTSSD_RECURRING'), $labelMap[$label] ?? 0, true) === $expected.'!', "recurring invoice, line '$label'");
}
check($byRef('S0013') === array(), 'the internal replacement of B is not a supplier number');

echo "OK: $checks supplier ref checks passed.\n";
