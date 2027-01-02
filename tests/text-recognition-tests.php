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
// Gross and net totals with weaker labels (wide tables, "Gesamt" alone, VAT summary rows)
check(parse('Rechnungsbetrag'.str_repeat(' ', 90)."17.669,12\n")['amount_ttc'] === 17669.12, 'a wide gap between label and gross total');
check(parse("ZW.-SUMME 6.270,00 €\nMWST. 19 % 1.191,30 €\nGESAMT 7.461,30 €\n")['amount_ttc'] === 7461.3, '"GESAMT" as a row of its own is the gross total');
check(parse("ZW.-SUMME 6.270,00 €\nMWST. 19 % 1.191,30 €\nGESAMT 7.461,30 €\n")['amount_ht'] === 6270.0, '"ZW.-SUMME" is the net total next to a plausible gross');
check(parse("Gesamt Brutto\n254,36 EUR\n")['amount_ttc'] === 254.36, '"Gesamt Brutto" with the amount on the next line');
check(parse("Summe  329,17 €  62,54 €  391,71 €\n")['amount_ttc'] === 391.71, 'sum row of net, VAT and gross');
check(parse("Summe  2,00  2,38  2,00  0,38\n")['amount_ttc'] === null, 'a sum row that does not add up is left alone');
check(parse("Summe 14.848,00\nzzgl. 19% MWST 2.821,12\nRechnungsbetrag 17.669,12\n")['amount_ht'] === 14848.0, '"Summe" alone is the net total next to a plausible gross');
check(parse("Summe 5.000,00\nRechnungsbetrag 17.669,12\n")['amount_ht'] === null, 'a "Summe" far below the gross is not taken as net');
check(parse("Nettoberechnungspreis:   100,00€\nBruttorechnungspreis   107,00€\n")['amount_ttc'] === 107.0, '"Bruttorechnungspreis" is the gross total');
// VAT IDs: the recipient's and the own company's are not the supplier's
check(parse("Hosting Beispiel GmbH\nIhre USt-IdNr.: DE111111111\nUnsere USt-IdNr.: DE222222222\n")['supplier_vat'] === 'DE222222222', '"Unsere" USt-IdNr. wins over "Ihre"');
check(parse("Kunden USt-Idnr.: DE111111111\nSteuernr.: 040 225 51597   USt-IdNr.: DE222222222\n")['supplier_vat'] === 'DE222222222', '"Kunden USt-Idnr." is skipped');
check(parse("Firma Muster  Ihre USt-IdNr: DE111111111\n...\nUSt-IdNr.:  DE222222222  BIC: X\n")['supplier_vat'] === 'DE222222222', '"Ihre USt-IdNr" in the recipient block is skipped');
check(parse("USt-IdNr.: DE111111111\n")['supplier_vat'] === 'DE111111111', 'a single unlabelled USt-IdNr. is still the supplier\'s');
check(parse("Ihre USt-IdNr.: DE111111111\n")['supplier_vat'] === '', 'only the recipient\'s number: no supplier number');
$conf->global->MAIN_INFO_TVAINTRA = 'DE111111111';
check(parse("USt-IdNr.: DE111111111\nBeispiel Hosting GmbH\nUSt-IdNr. DE222222222\n")['supplier_vat'] === 'DE222222222', 'the own USt-IdNr. is skipped');
check(parse("USt-IdNr.: DE111111111\n")['supplier_vat'] === '', 'only the own USt-IdNr.: no supplier number');
unset($conf->global->MAIN_INFO_TVAINTRA);

// Supplier name: the own company (name of the company data or an alias) is the recipient, a legal form alone is no name
$conf->global->MAIN_INFO_SOCIETE_NOM = 'OWN GmbH';
$conf->global->AUVORECHNUNGSIMPORT_OWN_COMPANY_ALIASES = 'OWN';
check(parse("Hotel Beispielhof\nOWN GmbH\nAlter Bahnhof 3\n12345 Hamburg\nRechnung Nr. 2026-1\n")['supplier_name'] === 'Hotel Beispielhof', 'the own company with a legal form is not the supplier');
check(parse("Muster Beratung | Weg 1 | 12345 Stadt\nOWN GmbH\nAlter Bahnhof 3\n")['supplier_name'] === 'Muster Beratung', 'a sender line is used, the own company below it is not');
check(parse("OWN GmbH, Alter Weg 1, 12345 Stadt\nK1consult\nRechnung Nr. 2026-1\n")['supplier_name'] === 'K1consult', 'an own-company sender line is skipped');
check(parse("Firmenname:\nMuster Kunde\nGmbH\n")['supplier_name'] !== 'GmbH', 'a legal form alone on a line is no supplier name');
check(parse("Beispiel Hosting SE · Testweg 57 · 56410 Musterstadt\nOWN GmbH\n")['supplier_name'] === 'Beispiel Hosting SE', 'a sender line with middle dots');
check(parse("Erika Beispiel, Musterweg 1, 12345 Musterstadt\nMuster Kunde GmbH\nMusterstr. 3\n")['supplier_name'] === 'Erika Beispiel', 'a sender line with commas near the top (no legal form)');
unset($conf->global->MAIN_INFO_SOCIETE_NOM, $conf->global->AUVORECHNUNGSIMPORT_OWN_COMPANY_ALIASES);
// Invoice date after its label, IBAN over two lines
check(parse("Leistungszeitraum: 01.10.2026 bis 31.10.2026\nRechnungsdatum: 05.11.2026\n")['invoice_date'] === '2026-11-05', '"Rechnungsdatum" wins over an earlier service period');
check(parse("Rechnungsdatum\n05.11.2026\nLeistung 01.10.2026\n")['invoice_date'] === '2026-11-05', 'the first date is the fallback when the label has no date on its line');
check(parse("IBAN: DE89 3704 0044\n0532 0130 00\n")['iban'] === 'DE89370400440532013000', 'an IBAN broken over two lines');
check(parse("IBAN: DE89 3704 0044\n0532 0130 01\n")['iban'] === '', 'a broken IBAN with a wrong checksum is dropped');
// Invoice lines: ".-" after decimals, a price without decimals, hours and days
$l = auvorechnungsimport_parse_text_lines("1   KI-Entwicklung   96,5   20,00.-   1.930,00.-\n");
check(count($l) === 1 && $l[0]['qty'] == 96.5 && $l[0]['price'] == 20.0 && $l[0]['total'] == 1930.0, 'amounts written as 1.930,00.-');
$l = auvorechnungsimport_parse_text_lines("Beispiel 07/2026 17,5 Tage à Euro 840          14.700,00\n");
check(count($l) === 1 && $l[0]['qty'] == 17.5 && $l[0]['price'] == 840.0 && $l[0]['total'] == 14700.0 && $l[0]['unit_code'] === 'DAY', 'a price without decimals in running text, days');
check(count($l) === 1 && $l[0]['label'] === 'Beispiel 07/2026', 'the "à Euro" words are not part of the label');
$l = auvorechnungsimport_parse_text_lines("Beratung Beispiel, Erika   12,75   Tage   840,00   10.710,00\nBeratung Beispiel, Max   120,00   Std   116,00   13.920,00\n");
check(array_column($l, 'unit_code') === array('DAY', 'HUR'), 'days and hours are told apart');
check(count(auvorechnungsimport_parse_text_lines("Musterstr. 12 3 Tage Hamburg 12345   12.345,00\n")) === 0, 'an address row with a large number is no line');
check(count(auvorechnungsimport_parse_text_lines("Summe 17,5 Tage x 840   14.700,00\n")) === 0, 'a total row is no line');
// Review findings: rows that must not be misread
check(parse("Gesamt 329,17 € 62,54 € 391,71 €\n")['amount_ttc'] === 391.71, '"Gesamt" row of a VAT table: the gross of net + VAT = gross');
check(parse("Gesamt 100,00 19,00 50,00\n")['amount_ttc'] === null, '"Gesamt" row with several amounts that do not add up is left alone');
check(parse("Nettobetrag USt Bruttobetrag\n100,00 19,00 119,00\n")['amount_ttc'] === null, 'a column header "Bruttobetrag" does not take the first amount of the next row');
check(parse("Zu zahlen ohne Abzug innerhalb von zehn Tagen, danach Verzugszinsen in Höhe von ".str_repeat('x ', 30)."5,00 EUR\n")['amount_ttc'] === null, 'a far amount after an ambiguous label is not the total');
check(parse("Rechnungsnr. SE-2026-15\nHotel Beispiel GmbH\n")['supplier_name'] === 'Hotel Beispiel GmbH', '"SE" inside a reference is no legal form');
$p = parse("Beispiel Mobility GmbH, Teststr. 32, DE-10178 Berlin\nRechnung\n");
check($p['supplier_name'] === 'Beispiel Mobility GmbH' && $p['supplier_address']['postcode'] === '10178' && $p['supplier_address']['city'] === 'Berlin' && $p['supplier_country'] === 'DE', 'a country code in front of the postcode of the sender line');
check(parse("Beispiel Mobility GmbH | Teststr. 32 | 10178 Berlin\n")['supplier_country'] === '', 'no country code printed: no country is taken');
$p = parse("Muster Autotechnik Bergdorfer Mühlenweg 25-27 12345 Hamburg\nRechnung\n");
check($p['supplier_name'] === 'Muster Autotechnik' && $p['supplier_address']['line1'] === 'Bergdorfer Mühlenweg 25-27' && $p['supplier_address']['postcode'] === '12345' && $p['supplier_address']['city'] === 'Hamburg', 'name and address in one line without a separator');
check(parse("Muster Bau Hamburger Straße 12a 20095 Hamburg\n")['supplier_name'] === 'Muster Bau', 'separator-less sender line with a street name');
check(parse("Frau Meier Hauptstraße 5 10115 Berlin\n")['supplier_address'] === array(), 'separator-less line starting with a salutation is no sender');
check(parse("Rechnung Nr. 5 vom 3 Hauptstraße 5 10115 Berlin\n")['supplier_name'] === '', 'separator-less line with a document title and digits is no sender');
// Country from the VAT ID prefix when no country is printed
check(auvorechnungsimport_country_from_vat('DE123456789', array('DE', 'FR')) === 'DE', 'VAT ID prefix DE gives DE');
check(auvorechnungsimport_country_from_vat('EL123456789', array('GR', 'DE')) === 'GR', 'Greek prefix EL gives GR');
check(auvorechnungsimport_country_from_vat('FR12345678901', array('DE')) === '', 'a prefix of a country Dolibarr does not have gives nothing');
check(auvorechnungsimport_country_from_vat('12345678901', array('DE')) === '' && auvorechnungsimport_country_from_vat('', array('DE')) === '', 'no prefix, no country');
// Review findings: dates in totals, item rows with a gross price, recipient lines, country codes
check(parse("Zu zahlen zur Fälligkeit am 15.05.2026 2.963,01\n")['amount_ttc'] === 2963.01, 'a date between label and amount is no amount');
check(parse("u zahlen zur Fälligkeit am 15.05.2026 2.963,01\n")['amount_ttc'] === 2963.01, 'OCR lost the Z of "Zu zahlen"');
check(parse("Zu zahlen bis 15.05.2026\n")['amount_ttc'] === null, 'a date alone is no total');
check(parse("Schraube Bruttopreis 1,19\nBruttopreis 11,90\nBruttopreis pro Stück 0,99\n")['amount_ttc'] === 11.90, 'of several weak gross labels the largest amount is the total');
check(parse("Herrn Max Mustermann, Musterweg 1, 12345 Musterstadt\nRechnung Nr. 1\n")['supplier_name'] !== 'Herrn Max Mustermann', 'a recipient line with commas and a salutation is no sender');
check(parse("Muster GmbH | Weg 5 | zu 12345 Stadt\n")['supplier_country'] === '', 'lowercase words in front of the postcode are no country code');
check(parse("Muster GmbH | Weg 5 | DE 12345 Stadt\n")['supplier_country'] === 'DE', 'an upper-case country code in front of the postcode is taken');
check(parse("Muster Autotechnik Bergdorfer Mühlenweg 25—27 12345 Hamburg\n")['supplier_address']['line1'] === 'Bergdorfer Mühlenweg 25—27', 'OCR reads the hyphen of a house number range as a dash');
check(parse("Netto 325,58 MwSt 61,86 Rechnungssumme 387,44 EUR\n")['amount_ttc'] === 387.44, '"Rechnungssumme" is a gross total label');
check(parse("Hotel Beispielhof . Teststr. 28 . 12345 Musterstadt\nRechnung\n")['supplier_name'] === 'Hotel Beispielhof', 'a dot with blanks around it separates a sender line');
check(parse("Hotel Beispielhof . Teststr. 28 . 12345 Musterstadt\nRechnung\n")['supplier_address']['line1'] === 'Teststr. 28', 'the dot of an abbreviated street name is no separator');
// Second review round: labels with a net qualifier, unit prices, sender guards, net total evidence, amounts without thousands separator
check(parse("Rechnungssumme netto 100,00 EUR\nUSt 19,00 EUR\nZahlbetrag 119,00 EUR\n")['amount_ttc'] === 119.0, 'a net qualifier after "Rechnungssumme" makes it no gross label');
check(parse("Bruttopreis je Stück 59,50 EUR\nGesamt 119,00 EUR\n")['amount_ttc'] === 119.0, 'a unit price is no gross total, the "Gesamt" row is');
check(parse("Bruttopreis 59,50 EUR\nSumme 100,00 19,00 119,00\n")['amount_ttc'] === 119.0, 'a sum row net + VAT = gross wins over a weak gross price');
check(parse("Alpha GmbH\nMax Müller, Hauptstr. 1, 12345 Berlin\n")['supplier_name'] === 'Alpha GmbH', 'a comma line of a person does not replace the company with a legal form');
check(parse("Alpha GmbH\nLieferadresse . Hauptstr. 1 . 12345 Berlin\n")['supplier_name'] === 'Alpha GmbH', '"Lieferadresse" is no sender name');
check(parse("Alpha GmbH\nRechnung an . Hauptstraße 2 . 12345 Berlin\n")['supplier_name'] === 'Alpha GmbH', '"Rechnung an" is no sender name');
check(parse("Zwischensumme 110,00\nRabatt 10,00\nMwSt 19,00\nZahlbetrag 119,00\n")['amount_ht'] === null, 'a subtotal before a discount is no net total: net + VAT does not give the gross');
check(parse("Zwischensumme 100,00\nMwSt 19,00\nZahlbetrag 119,00\n")['amount_ht'] === 100.0, 'a subtotal that fits net + VAT = gross is the net total');
check(parse("Rechnungssumme 1190,00 EUR\n")['amount_ttc'] === 1190.0, 'a four-digit amount without thousands separator');
check(parse("Gesamtbetrag 12345,67 EUR\n")['amount_ttc'] === 12345.67, 'a five-digit amount without thousands separator');
check(parse("Gesamtbetrag 15.05.2026 1190,00\n")['amount_ttc'] === 1190.0, 'a date in front of an amount without thousands separator is skipped');
check(parse("Rechnungssumme: netto 100,00\nZahlbetrag 119,00\n")['amount_ttc'] === 119.0, 'a colon between "Rechnungssumme" and "netto" does not hide the net qualifier');
check(parse("Bruttopreis 59,50 EUR\nGesamt 119,00 EUR\n")['amount_ttc'] === 119.0, 'a "Gesamt" row wins over a plain "Bruttopreis"');
check(parse("Alpha GmbH\nMax Müller . Hauptstr. 1 . 12345 Berlin\n")['supplier_name'] === 'Alpha GmbH', 'a dot-separated line of a person does not replace the company with a legal form');
check(parse("Reiseziel: Beispiel AG Logistik\nHotel Beispielhof, Teststr. 28, 12345 Musterstadt\n")['supplier_name'] === 'Hotel Beispielhof', 'a legal form behind a label ("Reiseziel:") does not replace a sender line');
check(parse("Alpha2 GmbH\nMax Müller . Hauptstr. 1 . 12345 Berlin\n")['supplier_name'] === 'Alpha2 GmbH', 'a company name with a digit is still a company above a person line');
check(parse("50Hertz Transmission GmbH\nMax Müller, Hauptstr. 1, 12345 Berlin\n")['supplier_name'] === '50Hertz Transmission GmbH', 'a company name that starts with digits is still a company');
check(parse("1&1 Telecom GmbH\nMax Müller . Hauptstr. 1 . 12345 Berlin\n")['supplier_name'] === '1&1 Telecom GmbH', '"1&1" is still a company');
check(strpos(parse("jemand@example.com\nAcme Hosting\nInvoice 2026-1\n")['supplier_name'], '@') === false, 'an e-mail address is no supplier name');
check(parse("Rechnung IN2611-0077\nAcme Hosting\nNr. 5\n")['supplier_name'] === 'Acme Hosting', 'a document title is no supplier name');
check(is_array(parse("Rechnung\n\xE4\xF6\xFC Gesamt 1,00\n")), 'text that is not valid UTF-8 does not break the header parse');
$l = auvorechnungsimport_parse_text_lines("Lizenz Plan A   2   10,00   20,00\n");
check(count($l) === 1 && $l[0]['label'] === 'Lizenz Plan A', 'a trailing single letter of a label stays');
check(count(auvorechnungsimport_parse_text_lines("Angebot 4 a 5 Tage Laufzeit   20,00\n")) === 0, 'a coincidental product without a price word is no line');
$l = auvorechnungsimport_parse_text_lines("Beispiel 07/2026 17,5 Tage à 840          14.700,00\n");
check(count($l) === 1 && $l[0]['price'] == 840.0, 'a price right after "à"');
echo "OK: ".$checks." text recognition checks passed.\n";
