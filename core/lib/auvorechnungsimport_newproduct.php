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
 * Standalone helpers for the entries of a new article created from a line: the reference and the purchase accounting account
 * ("Buchungskonto (Einkauf)") (no Dolibarr needed, so the CLI tests can load them).
 *
 * The setting AUVORECHNUNGSIMPORT_NEW_PRODUCT_BUY_ACCOUNT decides how the review page treats the field next to
 * reference, label and type when an article is created from a line:
 *  - hide:     no field (the article gets no account, as before)
 *  - show:     the field is there and may stay empty
 *  - required: the field is there and must be filled before the invoice can be created
 * The value is stored in the article's accountancy_code_buy.
 */

/**
 * A valid mode (hide, show, required); anything else counts as "hide".
 *
 * @param string $mode Setting value
 * @return string
 */
function auvorechnungsimport_buy_account_mode($mode)
{
	$mode = strtolower(trim((string) $mode));
	return in_array($mode, array('hide', 'show', 'required'), true) ? $mode : 'hide';
}

/**
 * The entered account without Dolibarr's empty marker: its account list posts "-1" for the empty entry, which is "no account".
 *
 * @param string $account What was posted
 * @return string
 */
function auvorechnungsimport_buy_account_clean($account)
{
	$account = trim((string) $account);
	return $account === '-1' ? '' : $account;
}

/**
 * Whether a required account is missing for a line that creates a new article.
 *
 * @param string $mode Mode, see auvorechnungsimport_buy_account_mode()
 * @param bool $createsProduct The line creates a new article
 * @param string $account What was entered
 * @return bool
 */
function auvorechnungsimport_buy_account_missing($mode, $createsProduct, $account)
{
	return auvorechnungsimport_buy_account_mode($mode) === 'required' && $createsProduct && auvorechnungsimport_buy_account_clean($account) === '';
}

/**
 * The account to store with the new article: the entered value, cut to the database length, or '' when the field is hidden.
 *
 * @param string $mode Mode, see auvorechnungsimport_buy_account_mode()
 * @param string $account What was entered
 * @return string
 */
function auvorechnungsimport_buy_account_value($mode, $account)
{
	if (auvorechnungsimport_buy_account_mode($mode) === 'hide') return '';
	return substr(auvorechnungsimport_buy_account_clean($account), 0, 32);
}

/**
 * Whether the reference of a new article is missing. The reference is only a required entry when the admin setting says so, or
 * when Dolibarr's numbering cannot assign one itself (for example "Leopard"); otherwise an empty reference is fine and gets
 * the next number from the numbering mask when the article is created.
 *
 * @param bool $required The reference is required (setting, or no automatic numbering)
 * @param bool $createsProduct The line creates a new article
 * @param string $ref What was entered
 * @return bool
 */
function auvorechnungsimport_new_product_ref_missing($required, $createsProduct, $ref)
{
	return $required && $createsProduct && trim((string) $ref) === '';
}

/**
 * The key under which the references of new articles are compared: two lines of one invoice that ask for the same new
 * reference are one article (Dolibarr compares references case-insensitively and without the surrounding blanks).
 *
 * @param string $ref What was entered
 * @return string Empty if no reference was entered
 */
function auvorechnungsimport_new_product_ref_key($ref)
{
	return mb_strtolower(trim((string) $ref), 'UTF-8');
}

/**
 * The mode of the setting AUVORECHNUNGSIMPORT_NEW_PRODUCT_REF_MODE, anything else is the default.
 *
 * @param string $mode Mode as entered
 * @return string 'supplier', 'scheme_one' or 'scheme_split'
 */
function auvorechnungsimport_new_product_ref_mode($mode)
{
	$mode = strtolower(trim((string) $mode));
	return in_array($mode, array('supplier', 'scheme_one', 'scheme_split'), true) ? $mode : 'supplier';
}

/**
 * Which lines of one invoice are one new article, by the setting AUVORECHNUNGSIMPORT_NEW_PRODUCT_REF_MODE: lines with the
 * same key are one article. Mirrored in js/auvorechnungsimport_review.js (articleKey()).
 *
 * @param string $mode 'supplier', 'scheme_one' or 'scheme_split'
 * @param string $supplierRef Supplier article number of the line
 * @param string $label Description of the line
 * @return string Empty if the line is not grouped with others
 */
function auvorechnungsimport_new_product_group_key($mode, $supplierRef, $label)
{
	$key = auvorechnungsimport_new_product_ref_key($supplierRef);
	if ($key === '') {
		return '';
	}
	if ($mode === 'scheme_split') {
		$key .= "\n".mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $label)), 'UTF-8');
	}
	return $key;
}

/**
 * Whether the label (Bezeichnung) of a new article is missing. Dolibarr always requires a label for an article, so it is
 * required whenever a line creates one.
 *
 * @param bool $createsProduct The line creates a new article
 * @param string $label What was entered
 * @return bool
 */
function auvorechnungsimport_new_product_label_missing($createsProduct, $label)
{
	return $createsProduct && trim((string) $label) === '';
}

/**
 * A valid default-type mode (auto, product, service); anything else counts as "auto".
 *
 * @param string $mode Setting value
 * @return string
 */
function auvorechnungsimport_new_product_type_mode($mode)
{
	$mode = strtolower(trim((string) $mode));
	return in_array($mode, array('auto', 'product', 'service'), true) ? $mode : 'auto';
}

/**
 * The type preselected for a new article (the user can still change it): 0 product, 1 service. "auto" picks a service for a line
 * counted in time units (hour, day, minute, week, month, year) and a product otherwise.
 *
 * @param string $mode Mode, see auvorechnungsimport_new_product_type_mode()
 * @param bool $timeUnit The line's unit is a unit of time
 * @return int
 */
function auvorechnungsimport_new_product_default_type($mode, $timeUnit)
{
	switch (auvorechnungsimport_new_product_type_mode($mode)) {
		case 'product':
			return 0;
		case 'service':
			return 1;
		default:
			return $timeUnit ? 1 : 0;
	}
}


/**
 * Whether a line writes the supplier purchase price of its article. A price needs a price and a quantity (a line with quantity 0
 * is billed by use and carries no price). Of several lines booked on one article that this invoice created, the first one with a
 * usable price writes it and later ones leave it alone; a first line without a usable price does not block them.
 *
 * @param bool  $updateSetting     The purchase price is updated for existing articles (setting)
 * @param bool  $createdHere       This line created the article
 * @param bool  $reusesCreated     This line books on an article an earlier line of the invoice created
 * @param bool  $priceAlreadyWritten An earlier line of this invoice already wrote the price of the article
 * @param float $price             Unit price of the line
 * @param float $qty               Quantity of the line
 * @return bool
 */
function auvorechnungsimport_should_write_buyprice($updateSetting, $createdHere, $reusesCreated, $priceAlreadyWritten, $price, $qty)
{
	if (!($price > 0) || (float) $qty == 0.0) {
		return false;
	}
	if ($reusesCreated && $priceAlreadyWritten) {
		return false;
	}
	return $updateSetting || $createdHere || $reusesCreated;
}
