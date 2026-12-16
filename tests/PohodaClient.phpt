<?php declare(strict_types=1);

use DG\Pohoda\PohodaClient;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function buildFilterData(string $agenda, array $filter): array
{
	return Assert::with(PohodaClient::class, fn() => self::buildFilterData($agenda, $filter));
}


test('address book has company and ico directly in the filter', function () {
	Assert::same(
		['ftr:company' => 'Firma', 'ftr:ico' => '12345678'],
		buildFilterData('addressbook', ['company' => 'Firma', 'ico' => '12345678']),
	);
});


test('documents wrap company and ico', function () {
	Assert::same(
		[
			'ftr:selectedCompanys' => ['ftr:company' => 'Firma'],
			'ftr:selectedIco' => ['ftr:ico' => '12345678'],
		],
		buildFilterData('invoice', ['company' => 'Firma', 'ico' => '12345678']),
	);
});


test('inline partner carries ico and dic', function () {
	Assert::same(
		['typ:address' => ['typ:company' => 'Firma', 'typ:ico' => '12345678', 'typ:dic' => 'CZ12345678']],
		Assert::with(PohodaClient::class, fn() => self::buildPartnerIdentity([
			'partnerName' => 'Firma',
			'partnerIco' => '12345678',
			'partnerDic' => 'CZ12345678',
			'partnerStreet' => '',
		])),
	);
});


test('vat classification is given by its ids, or only by its type', function () {
	$build = fn(string $value) => Assert::with(PohodaClient::class, fn() => self::buildClassificationVAT($value));
	Assert::same(['typ:ids' => 'UD'], $build('UD'));
	Assert::same(['typ:classificationVATType' => 'inland'], $build('inland'));
	Assert::null($build(''));
});


test('an unknown invoice type is refused instead of creating an invoice', function () {
	$client = new PohodaClient('http://127.0.0.1:9', '12345678', 'Admin', '');
	Assert::exception(
		fn() => $client->createInvoice(['type' => 'creditNote']),
		InvalidArgumentException::class,
		'Unknown invoice type: creditNote.%a%',
	);
});
