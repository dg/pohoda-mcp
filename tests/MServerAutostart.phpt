<?php declare(strict_types=1);

use DG\BypassFinals;
use DG\Pohoda\{MServerController, PohodaClient};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';

BypassFinals::enable();


/** Starts the PHP built-in server in place of mServer. */
class FakeController extends MServerController
{
	public int $starts = 0;

	/** @var resource|null */
	private $process;


	public function __construct(
		private string $address,
	) {
	}


	public function start(PohodaClient $client, int $timeoutSeconds = 30): void
	{
		$this->starts++;
		$this->process = proc_open(
			[PHP_BINARY, '-S', $this->address, __DIR__ . '/fixtures/mserver.php'],
			[1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
			$pipes,
		);
		for ($i = 0; $i < 50; $i++) {
			usleep(100_000);
			try {
				$client->getStatus();
				return;
			} catch (RuntimeException) {
			}
		}
		throw new RuntimeException('Built-in server did not start.');
	}


	public function stop(): void
	{
		if ($this->process) {
			proc_terminate($this->process);
			proc_close($this->process);
			$this->process = null;
		}
	}
}


function freeAddress(): string
{
	$socket = stream_socket_server('tcp://127.0.0.1:0');
	$address = stream_socket_get_name($socket, false);
	fclose($socket);
	return $address;
}


test('mServer is started when not running, and again after someone stopped it', function () {
	$address = freeAddress();
	$controller = new FakeController($address);
	$client = new PohodaClient("http://$address", '12345678', 'Admin', '');
	$client->setController($controller);
	try {
		Assert::same(['message' => 'ok'], $client->getStatus());
		Assert::same(1, $controller->starts);

		Assert::same(['message' => 'ok'], $client->getStatus());
		Assert::same(1, $controller->starts);

		$controller->stop();
		Assert::same(['message' => 'ok'], $client->getStatus());
		Assert::same(2, $controller->starts);
	} finally {
		$controller->stop();
	}
});


test('without a controller a stopped mServer is an error', function () {
	$client = new PohodaClient('http://' . freeAddress(), '12345678', 'Admin', '');
	Assert::exception(
		fn() => $client->getStatus(),
		RuntimeException::class,
		'HTTP request failed: %a%',
	);
});
