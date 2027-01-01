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
 * The real auvorechnungsimport_match_lines() and auvorechnungsimport_learn_line() against a throw-away MySQL database (created
 * for the run and dropped afterwards; no Dolibarr installation and none of its data is touched). Covers one supplier article
 * number on several articles, the three import modes (supplier, scheme_one, scheme_split) and variants.
 * Not part of CI: needs the Dolibarr core next to the module (or DOLIBARR_HTDOCS) and a MySQL/MariaDB server
 * (AUVO_TEST_MYSQL_HOST, default localhost; AUVO_TEST_MYSQL_USER, default root; AUVO_TEST_MYSQL_PW, default empty).
 * Run with: php tests/match-lines-tests.php
 */

if (PHP_SAPI !== 'cli') exit(1);

$coreRoot = realpath(getenv('DOLIBARR_HTDOCS') ?: __DIR__.'/../../../');
if ($coreRoot === false || !is_file($coreRoot.'/core/lib/functions.lib.php') || !class_exists('mysqli')) {
	fwrite(STDERR, "SKIP: Dolibarr core or mysqli not available.\n");
	exit(0);
}
mysqli_report(MYSQLI_REPORT_OFF);
$server = @new mysqli(getenv('AUVO_TEST_MYSQL_HOST') ?: 'localhost', getenv('AUVO_TEST_MYSQL_USER') ?: 'root', (string) getenv('AUVO_TEST_MYSQL_PW'));
if ($server->connect_errno) {
	fwrite(STDERR, "SKIP: no MySQL server reachable for the scratch database.\n");
	exit(0);
}
// A name no other run or database has: the database is only dropped when this run created it (CREATE fails if it exists).
$dbName = 'auvo_matchtest_'.bin2hex(random_bytes(6));
if (!$server->query("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4")) {
	fwrite(STDERR, "SKIP: could not create the scratch database: ".$server->error."\n");
	exit(0);
}
register_shutdown_function(function () use ($server, $dbName) {
	$server->query("DROP DATABASE `$dbName`");
});
$server->select_db($dbName);

define('DOL_DOCUMENT_ROOT', $coreRoot);
define('MAIN_DB_PREFIX', 'llx_');

/** The few DoliDB methods the matching uses, on the scratch database. */
class ScratchDb
{
	public $db;
	public function __construct(mysqli $m)
	{
		$this->db = $m;
	}
	public function query($sql)
	{
		$r = $this->db->query($sql);
		if ($r === false) fwrite(STDERR, "SQL error: ".$this->db->error."\n".$sql."\n");
		return $r;
	}
	public function fetch_object($r)
	{
		return $r->fetch_object() ?: false;
	}
	public function num_rows($r)
	{
		return $r->num_rows;
	}
	public function escape($s)
	{
		return $this->db->real_escape_string((string) $s);
	}
	public function escapeforlike($s)
	{
		return str_replace(array('\\', '_', '%'), array('\\\\', '\_', '\%'), (string) $s);
	}
	public function plimit($limit = 0, $offset = 0)
	{
		return ' LIMIT '.((int) $limit).($offset > 0 ? ' OFFSET '.((int) $offset) : '').' ';
	}
	public function idate($t)
	{
		return date('Y-m-d H:i:s', (int) $t);
	}
	public function lasterror()
	{
		return $this->db->error;
	}
	public function last_insert_id()
	{
		return $this->db->insert_id;
	}
}

$conf = new stdClass();
$conf->global = new stdClass();
$conf->entity = 1;
$conf->entities = array();
$conf->modules = array('variants' => 'variants');
$conf->variants = new stdClass();
$conf->variants->enabled = 1;
$langs = new class {
	public function trans($k)
	{
		return $k;
	}
	public function load($f)
	{
	}
	public function loadLangs($f)
	{
	}
	public function transnoentities($k)
	{
		return $k;
	}
};
$mysoc = new stdClass();
$user = new stdClass();
$user->id = 1;

require_once __DIR__.'/../core/lib/auvorechnungsimport.lib.php';

$db = new ScratchDb($server);
foreach (explode(';', file_get_contents(__DIR__.'/../sql/llx_auvorechnungsimport_linemap.sql')) as $ddl) {
	if (trim(preg_replace('/^--.*$/m', '', $ddl)) !== '') $db->query($ddl);
}
foreach (array(
	"CREATE TABLE llx_product (rowid integer AUTO_INCREMENT PRIMARY KEY, ref varchar(128), entity integer DEFAULT 1, label varchar(255), barcode varchar(180) NULL, fk_product_type integer DEFAULT 0)",
	"CREATE TABLE llx_product_fournisseur_price (rowid integer AUTO_INCREMENT PRIMARY KEY, entity integer DEFAULT 1, fk_product integer, fk_soc integer, ref_fourn varchar(128), desc_fourn text NULL, barcode varchar(180) NULL, quantity double DEFAULT 1)",
	"CREATE TABLE llx_product_attribute (rowid integer AUTO_INCREMENT PRIMARY KEY, label varchar(255), position integer DEFAULT 0)",
	"CREATE TABLE llx_product_attribute_value (rowid integer AUTO_INCREMENT PRIMARY KEY, fk_product_attribute integer, ref varchar(180), value varchar(255), position integer DEFAULT 0)",
	"CREATE TABLE llx_product_attribute_combination (rowid integer AUTO_INCREMENT PRIMARY KEY, fk_product_parent integer, fk_product_child integer, entity integer DEFAULT 1)",
	"CREATE TABLE llx_product_attribute_combination2val (rowid integer AUTO_INCREMENT PRIMARY KEY, fk_prod_combination integer, fk_prod_attr integer, fk_prod_attr_val integer)",
) as $ddl) {
	$db->query($ddl);
}

$failures = 0;
$checks = 0;
function check($condition, $label)
{
	global $failures, $checks;
	$checks++;
	if (!$condition) {
		$failures++;
		echo "FAIL: $label\n";
	}
}
function add_product($ref, $label, $barcode = null)
{
	global $db;
	$db->query("INSERT INTO llx_product (ref, label, barcode) VALUES ('".$db->escape($ref)."', '".$db->escape($label)."', ".($barcode === null ? 'NULL' : "'".$db->escape($barcode)."'").")");
	return (int) $db->last_insert_id();
}
function add_price($pid, $soc, $refFourn, $desc = '')
{
	global $db;
	$db->query("INSERT INTO llx_product_fournisseur_price (fk_product, fk_soc, ref_fourn, desc_fourn) VALUES ($pid, $soc, '".$db->escape($refFourn)."', '".$db->escape($desc)."')");
}
function mk_line($ref, $label, array $more = array())
{
	return array_merge(array('ref_supplier' => $ref, 'label' => $label, 'qty' => 1, 'price' => 10), $more);
}
/** fk_product of the matching result for one line (0 = no proposal). */
function match_one($soc, array $line)
{
	global $db;
	$m = auvorechnungsimport_match_lines($db, $soc, array($line));
	return (int) $m[0]['fk_product'];
}
function learn($soc, array $line, $pid)
{
	global $db, $user;
	return auvorechnungsimport_learn_line($db, $user, $soc, $line, $pid);
}
$NOTE = AUVORECHNUNGSIMPORT_SUPPLIER_REF_NOTE;

// 1. scheme_split: same supplier number, different description (recurring invoices).
$soc = 1;
$A = add_product('S0012', 'SSD Server A');
$B = add_product('S0013', 'SSD Server B');
add_price($A, $soc, 'TESTSSD_RECURRING');
add_price($B, $soc, 'S0013', $NOTE.'TESTSSD_RECURRING');
$lineA = mk_line('TESTSSD_RECURRING', 'SSD Server A - April');
$lineB = mk_line('TESTSSD_RECURRING', 'SSD Server B - April');
$lineC = mk_line('TESTSSD_RECURRING', 'SSD Server C - April');
check(match_one($soc, $lineA) === 0 && match_one($soc, $lineB) === 0, 'split: nothing learned, the shared number proposes nothing');
check(learn($soc, $lineA, $A) >= 0, 'split: learn A');
check(match_one($soc, $lineA) === $A, 'split: A after learning A only');
check(match_one($soc, $lineB) === 0, 'split: B is not given A although the number is found on A');
check(learn($soc, $lineB, $B) >= 0, 'split: learn B (the number becomes shared)');
check(match_one($soc, $lineA) === $A, 'split: recurring invoice, line A gets A');
check(match_one($soc, $lineB) === $B, 'split: recurring invoice, line B gets B');
check(match_one($soc, $lineC) === 0, 'split: an unknown third description gets nothing');
check(auvorechnungsimport_products_by_supplier_ref($db, $soc, 'S0013') === array(), 'split: the internal replacement S0013 is not a supplier number');
check(auvorechnungsimport_products_by_supplier_ref($db, $soc, 'TESTSSD_RECURRING') === array($A, $B), 'split: both articles carry the real number (A in the field, B in the note)');
// Weak paths do not lift the doubt: this description equals the label of article B exactly, but was never learned.
check(match_one($soc, mk_line('TESTSSD_RECURRING', 'SSD Server B')) === 0, 'split: shared number, description equal to the article label but not learned: no proposal');
$other = add_product('X1', 'Unlearned label');
check(match_one($soc, mk_line('TESTSSD_RECURRING', 'Unlearned label')) === 0, 'split: shared number, label equal to an article label (never learned): no proposal');
// Strong, unique hints stay allowed.
$G = add_product('G1', 'Gtin article', '4006381333931');
check(match_one($soc, mk_line('TESTSSD_RECURRING', 'new words', array('gtin' => '4006381333931'))) === $G, 'split: a unique GTIN still decides');
$BR = add_product('OWN-77', 'Buyer ref article');
check(match_one($soc, mk_line('TESTSSD_RECURRING', 'new words', array('buyer_item_id' => 'OWN-77'))) === $BR, 'split: the buyer article number still decides');
// Renumbering the internal reference later changes nothing.
$db->query("UPDATE llx_product SET ref = 'S0099' WHERE rowid = $B");
check(match_one($soc, $lineB) === $B && match_one($soc, $lineA) === $A, 'split: after the internal reference of B changed, both lines still match');
check(auvorechnungsimport_products_by_supplier_ref($db, $soc, 'S0013') === array() && auvorechnungsimport_products_by_supplier_ref($db, $soc, 'S0099') === array(), 'split: neither the old nor the new internal reference is a supplier number');

// 2. Different supplier numbers, identical description: the numbers decide, a contradiction is left to the user.
$soc = 2;
$P = add_product('P0001', 'Hosting');
$Q = add_product('P0002', 'Hosting plus');
add_price($P, $soc, 'N-100');
add_price($Q, $soc, 'N-200');
check(match_one($soc, mk_line('N-100', 'Hosting')) === $P && match_one($soc, mk_line('N-200', 'Hosting')) === $Q, 'numbers: unique numbers decide, the same description does not matter');
learn($soc, mk_line('N-200', 'Hosting'), $Q); // the description "Hosting" is now learned for Q
check(match_one($soc, mk_line('N-200', 'Hosting')) === $Q, 'numbers: number and learned description agree');
check(match_one($soc, mk_line('N-100', 'Hosting')) === 0, 'numbers: unique number says P, learned description says Q: no proposal');
check(match_one($soc, mk_line('N-100', 'Hosting - other text')) === $P, 'numbers: without a learned description the unique number decides');

// 3. Import mode "supplier": the article's own reference is the supplier number, on purpose.
$soc = 3;
$S = add_product('ART-500', 'Screws');
add_price($S, $soc, 'ART-500');
check(match_one($soc, mk_line('ART-500', 'Screws 5x50')) === $S, 'supplier mode: the supplier number equal to the reference is a real number');
check(match_one($soc, mk_line('ART-500', 'Screws 5x50 (new description)')) === $S, 'supplier mode: another description of the same number is the same article');

// 4. Import mode "scheme_one": one article per supplier number with an internal number.
$soc = 4;
$O = add_product('S0020', 'Storage box');
add_price($O, $soc, 'BX41');
check(match_one($soc, mk_line('BX41', 'Storage box BX41 - April')) === $O && match_one($soc, mk_line('BX41', 'Storage box BX41 - May')) === $O, 'scheme_one: every description of the number is the one article');

// 5. Variants.
$soc = 5;
$parent = add_product('J4233', 'Shirt');
$red = add_product('J4233-R', 'Shirt red');
$blue = add_product('J4233-B', 'Shirt blue');
$db->query("INSERT INTO llx_product_attribute (label) VALUES ('Color')");
$attr = (int) $db->last_insert_id();
foreach (array(array('red', $red), array('blue', $blue)) as $pair) {
	$db->query("INSERT INTO llx_product_attribute_value (fk_product_attribute, ref, value) VALUES ($attr, '".$pair[0]."', '".$pair[0]."')");
	$val = (int) $db->last_insert_id();
	$db->query("INSERT INTO llx_product_attribute_combination (fk_product_parent, fk_product_child) VALUES ($parent, ".$pair[1].")");
	$comb = (int) $db->last_insert_id();
	$db->query("INSERT INTO llx_product_attribute_combination2val (fk_prod_combination, fk_prod_attr, fk_prod_attr_val) VALUES ($comb, $attr, $val)");
}
add_price($red, $soc, 'J4233-R');
add_price($blue, $soc, 'J4233-B');
check(match_one($soc, mk_line('4233K', 'Shirt red')) === $red, 'variants: the variant named by the description');
check(match_one($soc, mk_line('4233K', 'Shirt blue')) === $blue, 'variants: the other variant');
check(match_one($soc, mk_line('J4233-R', 'Shirt')) === $red, 'variants: the unique number of a variant');
learn($soc, mk_line('4233K', 'Shirt red'), $red);
learn($soc, mk_line('4233K', 'Shirt blue'), $blue); // the model number is now shared by both
check(match_one($soc, mk_line('4233K', 'Shirt red')) === $red && match_one($soc, mk_line('4233K', 'Shirt blue')) === $blue, 'variants: after the model number became shared, each line still finds its variant');
check(match_one($soc, mk_line('4233K', 'Shirt green')) === 0, 'variants: an unknown variant gets nothing');

// 6. A variant family on a model number without digits (no parent recognition by number): parent price, number shared by the variants.
$soc = 6;
$parent2 = add_product('SHIRT-A', 'Shirt A');
$v1 = add_product('SHIRT-A-R', 'Shirt A red');
$v2 = add_product('SHIRT-A-B', 'Shirt A blue');
$db->query("INSERT INTO llx_product_attribute (label) VALUES ('Color A')");
$attr2 = (int) $db->last_insert_id();
foreach (array(array('red2', $v1), array('blue2', $v2)) as $pair) {
	$db->query("INSERT INTO llx_product_attribute_value (fk_product_attribute, ref, value) VALUES ($attr2, '".$pair[0]."', '".substr($pair[0], 0, -1)."')");
	$val = (int) $db->last_insert_id();
	$db->query("INSERT INTO llx_product_attribute_combination (fk_product_parent, fk_product_child) VALUES ($parent2, ".$pair[1].")");
	$comb = (int) $db->last_insert_id();
	$db->query("INSERT INTO llx_product_attribute_combination2val (fk_prod_combination, fk_prod_attr, fk_prod_attr_val) VALUES ($comb, $attr2, $val)");
}
add_price($parent2, $soc, 'SHIRT-A');
add_price($v1, $soc, 'SHIRT-A-R', $NOTE.'SHIRT-A');
add_price($v2, $soc, 'SHIRT-A-B', $NOTE.'SHIRT-A');
learn($soc, mk_line('SHIRT-A', 'Shirt A red'), $v1);
learn($soc, mk_line('SHIRT-A', 'Shirt A blue'), $v2); // the number is marked as shared
check(match_one($soc, mk_line('SHIRT-A', 'Shirt A red')) === $v1 && match_one($soc, mk_line('SHIRT-A', 'Shirt A blue')) === $v2, 'family: learned lines find their variant');
check(match_one($soc, mk_line('SHIRT-A', 'Shirt A blue March')) === $v2, 'family: a new description naming a variant still resolves it (the parent price, as before)');
check(match_one($soc, mk_line('SHIRT-A', 'Shirt A green')) === 0, 'family: an unknown variant gets nothing');
// A learned description on a product with variants is kept (chosen by hand).
$kit = add_product('KIT-1', 'Kit complete');
$db->query("INSERT INTO llx_product_attribute_combination (fk_product_parent, fk_product_child) VALUES ($kit, $v1)");
add_price($kit, 6, 'KIT-X');
add_price($v2, 6, 'V2X', $NOTE.'KIT-X');
learn(6, mk_line('KIT-X', 'Kit complete'), $kit);
learn(6, mk_line('KIT-X', 'Kit other'), $v2);
check(match_one(6, mk_line('KIT-X', 'Kit complete')) === $kit, 'shared number: a learned description chosen by hand stays, also on a product with variants');

// 7. A variant and an independent article share one number: that is a shared number, not a family.
$soc = 7;
$p3 = add_product('FAM-P', 'Family parent');
$c1 = add_product('FAM-C1', 'Family child');
$ind = add_product('IND-1', 'Independent article');
$db->query("INSERT INTO llx_product_attribute_combination (fk_product_parent, fk_product_child) VALUES ($p3, $c1)");
add_price($c1, $soc, 'MIX-1');
add_price($ind, $soc, 'IND-1', $NOTE.'MIX-1');
check(match_one($soc, mk_line('MIX-1', 'Independent article')) === 0, 'mixed: variant and independent article share a number, label equal to the article but not learned: no proposal');
learn($soc, mk_line('MIX-1', 'Independent article'), $ind);
check(match_one($soc, mk_line('MIX-1', 'Independent article')) === $ind, 'mixed: the learned description decides');

echo "match-lines-tests: $checks checks, $failures failed\n";
exit($failures ? 1 : 0);
