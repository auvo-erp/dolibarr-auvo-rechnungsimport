<?php
/**
 * Email Collector (#29): which employee a mailed receipt belongs to. Needs no Dolibarr and no database.
 * Run: php tests/mail-owner-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_mailowner.php';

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

// Users who may have own expense receipts, by email (as auvorechnungsimport_expense_users_by_email() would answer).
$users = array(
	'volker@club.de' => array(11),
	'thomas@club.de' => array(14),
	'twice@club.de' => array(20, 21),
);
$lookup = function ($address) use ($users) {
	return $users[$address] ?? array();
};
$owner = function ($headers) use ($lookup) {
	return auvorechnungsimport_mail_receipt_owner($headers, $lookup);
};

// Header parsing
$headers = "Return-Path: <x@y.de>\r\nFrom: \"Müller, Hans\" <Hans.Mueller@Shop.de>\r\nTo: belege@club.de,\r\n \"Volker Happ\" <Volker@Club.de>\r\nCc: =?UTF-8?Q?J=C3=BCrgen?= <juergen@club.de>\r\nSubject: Bon\r\n";
check(auvorechnungsimport_mail_header_addresses($headers, 'To') === array('belege@club.de', 'volker@club.de'), 'To over a folded line, lower case');
check(auvorechnungsimport_mail_header_addresses($headers, 'From') === array('hans.mueller@shop.de'), 'quoted name with a comma');
check(auvorechnungsimport_mail_header_addresses($headers, 'Cc') === array('juergen@club.de'), 'encoded display name');
check(auvorechnungsimport_mail_header_addresses($headers, 'Bcc') === array(), 'missing field');
check(auvorechnungsimport_mail_header_addresses("Return-Path: <a@b.de>\r\n", 'Path') === array(), 'field name must start the line');
check(auvorechnungsimport_mail_address_variants('volker+belege@club.de') === array('volker+belege@club.de', 'volker@club.de'), 'plus address also without tag');
check(auvorechnungsimport_mail_address_variants('volker@club.de') === array('volker@club.de'), 'plain address once');

// Rule: To/Cc first, then From
check($owner("From: shop@x.de\r\nTo: volker@club.de\r\n") === 11, 'mail to an employee');
check($owner("From: shop@x.de\r\nTo: belege@club.de\r\nCc: volker@club.de\r\n") === 11, 'employee in Cc');
check($owner("From: Volker <volker@club.de>\r\nTo: belege@club.de\r\n") === 11, 'employee sends to the shared address');
check($owner("From: thomas@club.de\r\nTo: volker@club.de\r\n") === 11, 'To wins over From');
check($owner("From: thomas@club.de\r\nTo: volker@club.de, thomas@club.de\r\n") === 14, 'two employees in To: the sender decides');
check($owner("From: shop@x.de\r\nTo: volker@club.de, thomas@club.de\r\n") === 0, 'two employees in To, sender unknown: invoice');
check($owner("From: volker@club.de\r\nTo: thomas@club.de, twice@club.de\r\n") === 11, 'ambiguous To, the sender decides');
check($owner("From: twice@club.de\r\nTo: belege@club.de\r\n") === 0, 'one address of two users: invoice');
check($owner("From: shop@x.de\r\nTo: volker+belege@club.de\r\n") === 11, 'plus address of an employee');
check($owner("From: shop@x.de\r\nTo: belege@club.de\r\n") === 0, 'no employee: invoice');
check($owner('') === 0, 'no headers');

if ($failures) {
	echo "mail-owner-tests: $failures of $checks checks FAILED\n";
	exit(1);
}
echo "mail-owner-tests: $checks checks passed\n";
