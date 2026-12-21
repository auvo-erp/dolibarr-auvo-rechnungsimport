<?php
/* Statuses and actions of an import (AuvoRechnungsimportImportStatusRules). Standalone, no Dolibarr needed. */
require_once __DIR__.'/../class/service/importstatus.service.php';

$failed = 0;
function check($condition, $label)
{
	global $failed;
	if (!$condition) {
		$failed++;
		echo 'FAIL: '.$label."\n";
	}
}

// The numbers are those of ImportedInvoice::STATUS_*.
$source = (string) file_get_contents(__DIR__.'/../class/importedinvoice.class.php');
preg_match_all('/const STATUS_([A-Z_]+) = (\d+);/', $source, $matches, PREG_SET_ORDER);
$expectedNames = array('PROCESSING', 'NEEDS_REVIEW', 'IMPORTED', 'MATCHED', 'QUEUED', 'SPAM_REVIEW', 'DUPLICATE', 'SPAM_CONFIRMED', 'REJECTED', 'ERROR');
$seen = array();
foreach ($matches as $match) {
	if (!in_array($match[1], $expectedNames, true)) continue;
	$seen[] = $match[1];
	check(constant('AuvoRechnungsimportImportStatusRules::'.$match[1]) === (int) $match[2], 'status '.$match[1].' has the number of ImportedInvoice');
}
check(count($seen) === count($expectedNames), 'every status of the rules is in ImportedInvoice');
check(preg_match_all('/const STATUS_[A-Z_]+ = \d+;/', $source) === count($expectedNames), 'ImportedInvoice has no status the rules do not know');

$R = 'AuvoRechnungsimportImportStatusRules';
// Same decisions the card made with its own status lists before.
$reprocessBefore = array(0, 1, 3, 4, 9); // everything except IMPORTED, DUPLICATE, SPAM_REVIEW, SPAM_CONFIRMED, REJECTED
$rejectBefore = array(5, 1, 3, 9);
for ($s = 0; $s <= 9; $s++) {
	check($R::allows('reprocess', $s) === in_array($s, $reprocessBefore, true), 'reprocess in status '.$s);
	check($R::allows('reject', $s) === in_array($s, $rejectBefore, true), 'reject in status '.$s);
	check($R::allows('confirmspam', $s) === ($s === 5) && $R::allows('releasespam', $s) === ($s === 5), 'spam actions only in review of spam, status '.$s);
	check($R::allows('confirmduplicate', $s) === in_array($s, array(1, 3, 9), true), 'confirm duplicate in status '.$s);
	check($R::allows('forward', $s) === in_array($s, array(1, 3, 9), true), 'forward in status '.$s);
	check($R::isSpamDuplicateOrRejected($s) === in_array($s, array(5, 6, 7, 8), true), 'spam or duplicate: status '.$s);
}
check(!$R::allows('unknown', 1), 'an unknown action is never possible');

check(!$R::canSaveReview(4, 0) && !$R::canSaveReview(0, 0), 'no saving while queued or processing');
check(!$R::canSaveReview(2, 17), 'no saving once linked to a supplier invoice');
check($R::canSaveReview(2, 0), 'an imported import without an invoice can be saved (as before)');
check(!$R::canSaveReview(5, 0) && !$R::canSaveReview(6, 0) && !$R::canSaveReview(7, 0) && !$R::canSaveReview(8, 0), 'no saving for spam, duplicate or rejected imports');
check($R::canSaveReview(1, 0) && $R::canSaveReview(3, 0) && $R::canSaveReview(9, 0), 'saving while it can be reviewed');

check($R::hasStatusPanel(2, true) && !$R::hasStatusPanel(2, false), 'imported shows the panel only with its result');
check($R::hasStatusPanel(4, false) && $R::hasStatusPanel(0, false) && $R::hasStatusPanel(5, false) && $R::hasStatusPanel(6, false) && $R::hasStatusPanel(7, false) && $R::hasStatusPanel(8, false), 'panel for queued, spam, duplicate, rejected');
check(!$R::hasStatusPanel(1, false) && !$R::hasStatusPanel(3, false) && !$R::hasStatusPanel(9, false), 'no panel while it can be reviewed');

if ($failed > 0) {
	echo "status-rules-tests: $failed checks failed\n";
	exit(1);
}
echo "status-rules-tests: all checks passed\n";
