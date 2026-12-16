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


test('request for mServer with ANSI 1252 carries Windows-1250 bytes declared as Windows-1252', function () {
	$encode = fn(string $xml) => Assert::with(PohodaClient::class, fn() => self::encodeAnsi1252($xml));
	$bytes = iconv('UTF-8', 'Windows-1250', 'Příšerný ťuhýk Źź & Windows-1250');
	$expected = '<?xml version="1.0" encoding="Windows-1252"?>' . "\n<a>" . str_replace('&', '&amp;', $bytes) . "</a>\n";

	Assert::same($expected, $encode('<?xml version="1.0" encoding="UTF-8"?><a>Příšerný ťuhýk Źź &amp; Windows-1250</a>'));
	Assert::same($expected, $encode('<?xml version="1.0" encoding="UTF-8"?><a>P&#345;íšerný ťuhýk Źź &amp; Windows-1250</a>'));
	Assert::same($expected, $encode('<?xml version="1.0" encoding="Windows-1250"?><a>' . str_replace('&', '&amp;', $bytes) . '</a>'));
	Assert::same('<a>invalid', $encode('<a>invalid'));
});


test('response of mServer with ANSI 1252 gets the characters back from references', function () {
	$decode = fn(string $xml) => Assert::with(PohodaClient::class, fn() => self::decodeAnsi1252($xml));
	Assert::same(
		iconv('UTF-8', 'Windows-1250', 'Příšerný ťŤ Źź śŚ'),
		$decode(iconv('UTF-8', 'Windows-1250', 'P&#248;íšerný &#157;&#141; &#143;&#376; &#339;&#338;')),
	);
	Assert::same('&#038; &#144; &#402; &#1234;', $decode('&#038; &#144; &#402; &#1234;')); // not from Windows-1250
});


test('an unknown invoice type is refused instead of creating an invoice', function () {
	$client = new PohodaClient('http://127.0.0.1:9', '12345678', 'Admin', '');
	Assert::exception(
		fn() => $client->createInvoice(['type' => 'creditNote']),
		InvalidArgumentException::class,
		'Unknown invoice type: creditNote.%a%',
	);
});
