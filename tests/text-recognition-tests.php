<?php
/*
 * Recognition of invoice header values in the text layer (synthetic snippets, no real invoices).
 * Loads the module library against Dolibarr's core functions (like own-company-tests.php), no database needed.
 * Not part of CI because it needs the Dolibarr core next to the module.
 * Run with: php tests/text-recognition-tests.php
 */

if (PHP_SAPI !== 'cli') exit(1);

$coreRoot = realpath(__DIR__.'/../../../');
if ($coreRoot === false || !is_file($coreRoot.'/core/lib/functions.lib.php')) {
	fwrite(STDERR, "SKIP: Dolibarr core not found next to the module.\n");
	exit(0);
}
define('DOL_DOCUMENT_ROOT', $coreRoot);

$conf = new stdClass();
$conf->global = new stdClass();
$mysoc = new stdClass();

require_once __DIR__.'/../core/lib/auvorechnungsimport.lib.php';

$checks = 0;
/**
 * @param bool $condition
 * @param string $label
 * @return void
 */
function check($condition, $label)
{
	global $checks;
	if (!$condition) {
		fwrite(STDERR, "FAIL: $label\n");
		exit(1);
	}
	$checks++;
}

/**
 * @param string $text
 * @return array<string,mixed>
 */
function parse($text)
{
	return auvorechnungsimport_parse_fields($text);
}

// Invoice number printed as the document title, without a label such as "Nr."
check(parse("Rechnung RE2026-0042\n\nRechnungsdatum : 23.11.2026\n")['invoice_ref'] === 'RE2026-0042', 'title "Rechnung RE2026-0042" is the invoice number');
check(parse("      Rechnung RE-2026/118   \nDatum 01.02.2026\n")['invoice_ref'] === 'RE-2026/118', 'indented title with slash and trailing spaces');
check(parse("Rechnung Nr. 4711\nDatum 01.02.2026\n")['invoice_ref'] === '4711', 'a labelled number still wins');
check(parse("Rechnung an Max Mustermann\n")['invoice_ref'] === '', 'a heading without a digit is not a number');
check(parse("Rechnung 2026\n")['invoice_ref'] === '', 'a bare year is not a number');
check(parse("Rechnung 12\n")['invoice_ref'] === '', 'too short to be a number');
check(parse("Rechnung (PROV238) -\n")['invoice_ref'] === '', 'a draft reference in parentheses is not taken');
check(parse("Rechnung RE2026-0042 vom 23.11.2026\n")['invoice_ref'] === '', 'a title line with more text is left alone');
// Label in running text: "Rechnungsnummer innerhalb von 10" is no number; the title line is used instead.
check(parse("Rechnungsnummer\nRechnung 2.607.739\nWir bitten Sie, den Rechnungsbetrag unter Angabe der Rechnungsnummer innerhalb von 10 \nTagen zu überweisen.\n")['invoice_ref'] === '2.607.739', 'label in running text is skipped, title number taken');
check(parse("Rechnung Beleg-Nr.: 115-IN01201597 vom 27.11.2026\tSeite 2 von 2\n")['invoice_ref'] === '115-IN01201597', 'number stops before "vom <date>" and page info');
check(parse("Rechnungsnummer: 1234 5678 9012\n")['invoice_ref'] === '1234 5678 9012', 'number grouped by spaces is kept');
check(parse("Rechnungs-Nr. RE 2026 0042\n")['invoice_ref'] === 'RE 2026 0042', 'short letter prefix with groups is kept');
check(parse("Rechnungsnr. vom 12.11.2026\n")['invoice_ref'] === '', 'a date after "vom" is not a number');
check(parse("Rechnung\u{00A0}2.607.739\n")['invoice_ref'] === '2.607.739', 'no-break space between words counts as a space');
check(parse("Beleg-Nr. 115-IN01201597\nKunden-Nr.:     11143377\n")['customer_number'] === '11143377', 'customer number after "Kunden-Nr.:"');
check(parse("Kundennummer                      1.670\n")['customer_number'] === '1.670', 'customer number after "Kundennummer"');
check(parse("Kundennr 108377 Rechnungsnr 381214R\n")['customer_number'] === '108377', 'customer number without punctuation');
check(parse("Kundenservice: Mo-Fr\n")['customer_number'] === '', 'no number after "Kundenservice"');

// Net total from the VAT summary when several groups are printed and one base is negative (credit line at 0 %).
$groups = parse("Zwischensumme EUR 45,28 SC\nincl. MwSt. mit Steuercode 0 0,00 % von -154,72 0,00\nincl. MwSt. mit Steuercode 502 7,00 % von 186,92 13,08\nEndsumme EUR 45,28\n");
check(abs($groups['amount_ht'] - 32.20) < 0.001 && abs($groups['amount_ttc'] - 45.28) < 0.001, 'net total is the sum of all VAT group bases, a negative base included');
check(abs(parse("MwSt 7 % von 121,50 8,50\nMwSt 19 % auf 100,00 19,00\nGesamtbetrag 249,00\n")['amount_ht'] - 221.50) < 0.001, 'positive bases still add up');

// Gross total labelled "Bruttosumme"
check(abs((float) parse("Nettosumme 48,00\nBruttosumme 48,00\n")['amount_ttc'] - 48.0) < 0.005, 'Bruttosumme is the gross total');
check(abs((float) parse("Summe brutto 119,00 EUR\n")['amount_ttc'] - 119.0) < 0.005, 'Summe brutto is the gross total');

// Due date after a label, on the same line
check(parse("Rechnung RE2026-0042\nRechnungsdatum : 23.11.2026\nFälligkeitsdatum : 24.11.2026\n")['due_date'] === '2026-11-24', 'Fälligkeitsdatum is taken');
check(parse("Rechnungsdatum 01.03.2026\nZahlbar bis 15.03.2026\n")['due_date'] === '2026-03-15', 'Zahlbar bis is taken');
check(parse("Invoice date 01.03.2026\nDue date: 2026-03-31\n")['due_date'] === '2026-03-31', 'ISO date after Due date is taken');
check(parse("Rechnungsdatum 01.03.2026\nFälligkeit 14 Tage netto\n")['due_date'] === '', 'a term without a date gives no due date');
check(parse("Rechnungsdatum 10.03.2026\nFälligkeitsdatum : 01.03.2026\n")['due_date'] === '', 'a due date before the invoice date is dropped');
check(parse("Rechnungsdatum 01.03.2026\nFälligkeitsdatum : 31.02.2026\n")['due_date'] === '', 'an impossible date is dropped');
// Payment type announced by the wording
check(parse("Zahlung per Überweisung bitte auf folgendes Konto:\n")['payment_means_hint'] === 'transfer', 'Überweisung gives transfer');
check(parse("Zahlung erfolgt durch Einzugsermächtigung des Kunden\n")['payment_means_hint'] === 'debit', 'Einzugsermächtigung gives debit');
check(parse("Wir buchen den Betrag per SEPA-Lastschrift ab.\n")['payment_means_hint'] === 'debit', 'SEPA-Lastschrift gives debit');
check(parse("Zahlbar per Überweisung oder Lastschrift\n")['payment_means_hint'] === 'both', 'both words give both');
check(parse("Zahlbar innerhalb von 14 Tagen netto\n")['payment_means_hint'] === '', 'no payment wording gives nothing');
// Dolibarr's own names for the payment types are used as well (German "Banküberweisung", French "Virement bancaire")
check(parse("Zahlung per Banküberweisung\n")['payment_means_hint'] === 'transfer', 'Dolibarr label Banküberweisung gives transfer');
check(parse("Paiement par virement bancaire\n")['payment_means_hint'] === 'transfer', 'Dolibarr label Virement bancaire gives transfer');
check(parse("Please pay by direct debit\n")['payment_means_hint'] === 'debit', 'English direct debit gives debit');
// Bundle sub-positions with a nested position number and a 0.00 price are lines of their own
$bundle = auvorechnungsimport_parse_text_lines(
	"1    1                     as-       [BUNDLE] Ballset Jugendball League 290     199,00                   199,00\n"
	."                           877699    inkl. Ballsack\n"
	."1.1  10                         as-  [-] Jugendball Bundesliga Torfabrik  0,00                     0,00\n"
	."                           875838    League 290\n"
);
check(count($bundle) === 2, 'bundle row and its 1.1 sub-position are both recognized');
check(strpos($bundle[0]['label'], '875838') === false, 'the sub-position does not end up in the bundle label');
check(($bundle[1]['label'] ?? '') === 'Jugendball Bundesliga Torfabrik League 290' && ($bundle[1]['ref_supplier'] ?? '') === '875838' && (float) $bundle[1]['qty'] === 10.0 && (float) $bundle[1]['total'] === 0.0, 'sub-position 1.1 keeps label, qty 10 and total 0');
// Rows without a unit price: quantity, label, VAT rate, line total (telecom layout)
$table = "                                            USt.-Satz      netto in EUR\n"
	."Basispreis (monatlich)\n"
	."             7 Tarif Alpha mit                      19 %           518,0000\n"
	."               Telefon\n"
	."             3 Tarif Beta                           19 %           100,0000\n"
	."             8 Zusatzvolumen (+100 GB)              19 %             0,0000\n"
	."                                                                   618,0000\n"
	."Zu Ihren Gunsten\n"
	."              Aktion: Rabatt Tarif                  19 %          - 98,0000\n"
	."              L\n"
	."                                                                  - 98,0000\n"
	."Nettorechnungsbetrag                                19 %           520,0000\n";
$rows = auvorechnungsimport_parse_text_lines($table);
check(count($rows) === 4, 'rows with VAT rate and line total only are recognized');
check($rows[0]['label'] === 'Tarif Alpha mit Telefon' && $rows[0]['qty'] === 7.0 && $rows[0]['price'] === 74.0 && $rows[0]['vat_rate'] === 19.0, 'qty, unit price, VAT and wrapped label');
check($rows[1]['qty'] === 1.0 && $rows[1]['price'] === 100.0 && $rows[1]['label'] === '3 Tarif Beta', 'a total that does not divide evenly keeps qty 1 and the printed count');
check($rows[2]['qty'] === 8.0 && $rows[2]['total'] === 0.0, 'a 0.00 row is a line');
check($rows[3]['label'] === 'Aktion: Rabatt Tarif L' && $rows[3]['price'] === -98.0 && $rows[3]['qty'] === 1.0, 'discount row is negative, one-letter wrap kept');
check(auvorechnungsimport_parse_text_lines(str_replace('520,0000', '999,0000', $table)) === array(), 'without a matching total on the invoice nothing is taken');
check(abs((float) parse($table)['amount_ht'] - 520.0) < 0.005, 'Nettorechnungsbetrag with the VAT rate before the amount');
check(parse("Rechnungs-Nummer:   122780000001\n")['invoice_ref'] === '122780000001', 'hyphenated "Rechnungs-Nummer"');
$netFirst = parse("Nettorechnungsbetrag            778,6400  19 %\nDen zu zahlenden Betrag in H\u{00F6}he von 926,58 EUR\n");
check(abs((float) $netFirst['amount_ttc'] - 926.58) < 0.005, 'Nettorechnungsbetrag is not the gross total');
$two = static function ($a, $b, $total, $extra = '') {
	return auvorechnungsimport_parse_text_lines($a."\n".$b."\n".$extra."Total due   ".$total."\n");
};
$r = $two('Tariff A    19 %   40,00', 'Tariff B    19 %   60,00', '119,00', "VAT    19 %   19,00\n");
check($r === array() || count($r) === 2, 'a VAT summary row is not a position');
check(count($two('Netto    19 %   100,00', 'Tariff A    19 %   40,00', '40,00')) === 0, 'a net summary row is not a position');
check(count($two('Grundpreis August    19 %   40,00', 'Option    19 %   10,00', '50,00')) === 2, '"August" is not the VAT keyword "USt"');
$r = $two('1 Tarif Alpha    19 %   40,00', '2 Tarif Beta    19 %   60,00', '100,00');
check(count($r) === 2 && $r[1]['qty'] === 1.0 && $r[1]['price'] === 60.0 && $r[1]['label'] === 'Tarif Beta', 'position numbers are not quantities');
$r = $two('100 GB Zusatz    19 %   10,00', 'Option    19 %   10,00', '20,00');
check(($r[0]['qty'] ?? 0) === 1.0 && ($r[0]['label'] ?? '') === '100 GB Zusatz', 'a number before a unit stays in the label');
check(count($two('Rabatt A    19 %   - 40,00', 'Rabatt B    19 %   - 60,00', '- 100,00')) === 2, 'spaced minus in the printed total');
$r = $two('Tarif A    19 %   40,00', 'Tarif B    19 %   60,00', '100,00', "                              Seite 1 von 3\n");
check(($r[1]['label'] ?? '') === 'Tarif B', 'a page footer is not a wrapped label');
check(count($two('Tarif A    19 %   1234,00', 'Tarif B    19 %   60,00', '1294,00')) === 2, 'thousands without separator');
foreach (array('Netto-Rechnungsbetrag 778,64', 'Netto Rechnungsbetrag 778,64', 'Nettorechnungsbetrag: 778,64', 'Nettorechnungsbetrag in EUR 778,64') as $s) {
	$p = parse($s."\n");
	check(abs((float) $p['amount_ht'] - 778.64) < 0.005 && abs((float) $p['amount_ttc'] - 778.64) > 0.005, 'net total: '.$s);
}
echo "OK: ".$checks." text recognition checks passed.\n";
