<?php namespace Tests\Feature;

use Hampel\HideDevCommands\Check\HealthCheck;
use Hampel\HideDevCommands\CommandHider;
use Hampel\HideDevCommands\Listener;
use Tests\TestCase;

/**
 * The checks declared to the Admin API add-on: the declaration matches Check\HealthCheck and the
 * command, it meets the endpoint's contract, and the checks marked safe for the API work with no
 * console, as they must in a web request.
 */
class AdminApiValidateTest extends TestCase
{
	private const API_SAFE = ['blocked', 'families', 'hide_list'];

	public function test_it_declares_this_add_on_only_with_its_own_class(): void
	{
		$declaration = $this->declaration();

		$this->assertSame(HealthCheck::class, $declaration['class']);
		$this->assertStringStartsWith('Hampel\\HideDevCommands\\', $declaration['class']);
	}

	public function test_every_public_check_is_declared_and_every_declared_check_exists(): void
	{
		$class = new \ReflectionClass(HealthCheck::class);
		$methods = [];
		foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) AS $method)
		{
			if ($method->getDeclaringClass()->getName() === HealthCheck::class && !$method->isConstructor())
			{
				$methods[] = $method->getName();
			}
		}

		$this->assertNotEmpty($methods);
		$this->assertEqualsCanonicalizing($methods, array_column($this->checks(), 'method'));
	}

	public function test_every_id_and_label_meets_the_endpoint_contract(): void
	{
		$bad = [];
		foreach ($this->checks() AS $id => $check)
		{
			$label = $check['label'];
			if (!preg_match('/^[a-z0-9_]{1,50}$/', $id) || strlen($label) < 1 || strlen($label) > 100)
			{
				$bad[] = $id;
			}
		}

		$this->assertCount(6, $this->checks());
		$this->assertSame([], $bad);
	}

	public function test_only_the_checks_that_mean_the_same_in_a_web_request_are_marked_safe(): void
	{
		$safe = array_keys(array_filter($this->checks(), function (array $check)
		{
			return !empty($check['api']);
		}));
		sort($safe);

		$this->assertSame(self::API_SAFE, $safe);
	}

	public function test_the_command_renders_every_declared_check(): void
	{
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/Cli/Command/Validate.php');
		$missing = [];
		foreach ($this->checks() AS $id => $check)
		{
			if (strpos($source, "[\$checks, '{$check['method']}']") === false)
			{
				$missing[] = $id;
			}
		}

		$this->assertNotEmpty($this->checks());
		$this->assertSame([], $missing);
	}

	public function test_the_listener_is_registered_for_the_event(): void
	{
		$registered = [];
		foreach (glob(dirname(__DIR__, 2) . '/_output/code_event_listeners/*.json') ?: [] AS $file)
		{
			$contents = file_get_contents($file);
			$listener = $contents === false ? null : json_decode($contents, true);
			if (is_array($listener) && is_string($listener['event_id'] ?? null) && is_string($listener['callback_method'] ?? null))
			{
				$registered[] = $listener['event_id'] . ' ' . $listener['callback_method'];
			}
		}

		$this->assertContains('hampel_admin_api_validate adminApiValidate', $registered);
	}

	/**
	 * What the endpoint does in a web request: the class constructed with the app alone, so it
	 * builds and hides a console of its own.
	 */
	public function test_the_api_safe_checks_build_their_own_console_and_pass_with_the_modes_off(): void
	{
		$this->setModes(false, false);
		$this->setConfig(CommandHider::CONFIG_KEY, ['hide' => ['xf-rebuild:*']]);
		$checks = new HealthCheck($this->app());

		$outcomes = [
			'blocked' => array_column($checks->blocked(), 0),
			'families' => array_column($checks->families(), 0),
			'hide_list' => array_column($checks->hideList(), 0),
		];

		$this->assertSame(self::API_SAFE, array_keys($outcomes));
		$this->assertNotNull(CommandHider::console(), 'the checks built no console');
		$this->assertSame([HealthCheck::OK], $outcomes['blocked']);
		$this->assertSame([HealthCheck::OK], $outcomes['hide_list']);
		$this->assertNotContains(HealthCheck::FAIL, $outcomes['families']);
		$this->assertNotContains(HealthCheck::WARN, $outcomes['families']);
		$this->assertContains(HealthCheck::OK, $outcomes['families']);
	}

	public function test_a_built_console_fails_the_hide_list_check_for_nothing_it_was_given(): void
	{
		$this->setConfig(CommandHider::CONFIG_KEY, ['hide' => ['xf-rebuild:*', 'xf:no-such']]);

		$rows = (new HealthCheck($this->app()))->hideList();

		$this->assertSame(HealthCheck::WARN, $rows[0][0]);
		$this->assertStringContainsString('matches no command: xf:no-such', $rows[0][2]);
	}

	/**
	 * @return array{class: string, checks: array<string, array{label: string, method: string, api?: bool}>}
	 */
	private function declaration(): array
	{
		$validators = [];
		Listener::adminApiValidate($validators);

		$this->assertSame(['Hampel/HideDevCommands'], array_keys($validators));

		/** @var array{class: string, checks: array<string, array{label: string, method: string, api?: bool}>} $declaration */
		$declaration = $validators['Hampel/HideDevCommands'];

		return $declaration;
	}

	/**
	 * @return array<string, array{label: string, method: string, api?: bool}>
	 */
	private function checks(): array
	{
		return $this->declaration()['checks'];
	}
}
