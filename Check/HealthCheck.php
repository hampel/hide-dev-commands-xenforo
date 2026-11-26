<?php namespace Hampel\HideDevCommands\Check;

use Hampel\HideDevCommands\CommandHider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use XF\App;
use XF\Cli\Runner;

/**
 * What hide-dev-commands:validate reports, kept apart from the command so that it is one caller of
 * these checks and not the only one.
 *
 * **Each public method returns rows of `[outcome, label, detail]`**, where the outcome is ok, warn,
 * fail or skip - the lines the command prints. The other caller is the Admin API add-on, which
 * runs the checks `Listener::adminApiValidate()` declares and returns only the outcomes.
 *
 * **The two callers see different consoles.** The command passes the one this add-on captured
 * while cmd.php registered its commands, so every check is about the run in progress. A web
 * request has no console and never fires app_cli_start_end, so without one this class builds its
 * own, registered the way XF\Cli\Runner does it, and applies the hiding to it. That proves the
 * families are still found on this XenForo and the hide list matches its commands, under this
 * forum's config.php; it cannot prove the capture or the listener, which are therefore declared
 * as not safe for the API, and are only ever called by the command.
 *
 * Nothing here writes or sends. A check that throws is the caller's to report.
 */
class HealthCheck
{
	public const OK = 'ok';
	public const WARN = 'warn';
	public const FAIL = 'fail';
	public const SKIP = 'skip';

	/** @var App */
	protected $app;

	/** @var Application|null */
	protected $console;

	public function __construct(App $app, ?Application $console = null)
	{
		$this->app = $app;
		$this->console = $console;
	}

	/**
	 * @return array<int, array{string, string, string}> rows of outcome, label and detail
	 */
	public function capture(): array
	{
		return [CommandHider::console() === null
			? [self::FAIL, 'console captured', 'not passed to setApplication() - has Symfony\'s Application::add() changed?']
			: [self::OK, 'console captured', 'through setApplication()']];
	}

	/**
	 * @return array<int, array{string, string, string}> rows of outcome, label and detail
	 */
	public function listener(): array
	{
		return [CommandHider::applied()
			? [self::OK, 'listener ran', 'app_cli_start_end']
			: [self::FAIL, 'listener ran', 'app_cli_start_end did not reach this add-on - is the listener enabled, and is the event still fired?']];
	}

	/**
	 * One row per family: core's three namespaces, then the add-on commands using a guard trait.
	 *
	 * @return array<int, array{string, string, string}> rows of outcome, label and detail
	 */
	public function families(): array
	{
		$rows = [];
		foreach (CommandHider::families($this->console()) AS $prefix => $commands)
		{
			$rows[] = $this->family($prefix, $commands);
		}

		return $rows;
	}

	/**
	 * Every command hidden because its mode is off also runs the refusal in place of its own
	 * execute(). This is read from the command, not proved by running it: on XenForo 2.2 the only
	 * development command with no guard of its own is xf-dev:metadata-fix, which rewrites a file
	 * if the block has failed.
	 *
	 * @return array<int, array{string, string, string}> rows of outcome, label and detail
	 */
	public function blocked(): array
	{
		$total = 0;
		$open = [];

		foreach (CommandHider::families($this->console()) AS $prefix => $commands)
		{
			if (CommandHider::modeEnabled(CommandHider::group($prefix)['mode']))
			{
				continue;
			}

			foreach ($commands AS $name => $command)
			{
				$total++;
				if (!CommandHider::isBlocked($command))
				{
					$open[] = $name;
				}
			}
		}

		if ($total === 0)
		{
			return [[self::SKIP, 'blocked', 'every mode is on, so nothing is blocked']];
		}

		if (!$open)
		{
			return [[self::OK, 'blocked', "{$total} refuse in place of their own code"]];
		}

		return [[self::FAIL, 'blocked', count($open) . " of {$total} would run their own code, such as {$open[0]}"]];
	}

	/**
	 * xf-dev:info is one of the two development commands with no guard of its own, so it is the one
	 * that shows whether the block works. It only reads and prints, so running it is harmless even
	 * if the block has failed, and its output goes to a buffer that is thrown away. It still runs a
	 * command, so it is not declared safe for the API.
	 *
	 * @return array<int, array{string, string, string}> rows of outcome, label and detail
	 */
	public function refusesByName(): array
	{
		if (CommandHider::modeEnabled('development'))
		{
			return [[self::SKIP, 'xf-dev:info', 'development mode is on, so nothing is blocked']];
		}

		$console = $this->console();
		if (!$console->has('xf-dev:info'))
		{
			return [[self::SKIP, 'xf-dev:info', 'not registered on this XenForo']];
		}

		$buffer = new BufferedOutput();
		$code = $console->get('xf-dev:info')->run(new ArrayInput(['command' => 'xf-dev:info']), $buffer);

		if ($code === 1 && strpos($buffer->fetch(), 'Development mode is not enabled') !== false)
		{
			return [[self::OK, 'xf-dev:info', 'refuses when named exactly']];
		}

		return [[self::FAIL, 'xf-dev:info', "ran when named exactly, exit {$code}"]];
	}

	/**
	 * The commands config.php lists are hidden, and every entry matches something - a pattern that
	 * matches nothing is usually a typo, and would otherwise do nothing without a word.
	 *
	 * @return array<int, array{string, string, string}> rows of outcome, label and detail
	 */
	public function hideList(): array
	{
		$raw = CommandHider::configuredRaw();
		if ($raw === null)
		{
			return [[self::SKIP, 'hide list', 'nothing listed in config.php']];
		}

		$key = "\$config['" . CommandHider::CONFIG_KEY . "']['hide']";
		$valid = is_string($raw) || (is_array($raw) && count(array_filter($raw, 'is_string')) === count($raw));
		if (!$valid)
		{
			return [[self::WARN, 'hide list', "{$key} should be a list of command names or patterns"]];
		}

		$configured = CommandHider::configured($this->console());
		if (!$configured)
		{
			return [[self::WARN, 'hide list', "{$key} is empty"]];
		}

		$running = CommandHider::running();
		$listed = [];
		foreach ($configured AS $commands)
		{
			$listed += $commands;
		}
		$shown = array_keys(array_filter($listed, function (Command $command) use ($running)
		{
			return !$command->isHidden() && $command !== $running;
		}));

		if ($shown)
		{
			return [[self::FAIL, 'hide list', count($shown) . ' of ' . count($listed) . " listed commands are shown, such as {$shown[0]}"]];
		}

		$unmatched = array_keys(array_filter($configured, function (array $commands)
		{
			return !$commands;
		}));
		if ($unmatched)
		{
			return [[self::WARN, 'hide list', 'matches no command: ' . implode(', ', $unmatched)]];
		}

		return [[self::OK, 'hide list', count($listed) . ' hidden by ' . count($configured) . ' '
			. (count($configured) === 1 ? 'entry' : 'entries') . ' in config.php']];
	}

	/**
	 * @param array<string, Command> $commands
	 *
	 * @return array{string, string, string}
	 */
	protected function family(string $prefix, array $commands): array
	{
		$label = CommandHider::group($prefix)['label'];
		$mode = CommandHider::group($prefix)['mode'];
		$total = count($commands);

		if ($total === 0)
		{
			if (isset(CommandHider::GUARDS[$prefix]))
			{
				return [self::SKIP, $label, 'no add-on command uses ' . basename(str_replace('\\', '/', $prefix))];
			}
			if (is_dir(CommandHider::familyDirectory($prefix)))
			{
				return [self::WARN, $label, "nothing registered under {$prefix} - has XenForo moved these commands?"];
			}

			return [self::SKIP, $label, 'not in XenForo ' . CommandHider::xenForoVersion()];
		}

		if (CommandHider::modeEnabled($mode))
		{
			return [self::OK, $label, "{$total} shown, {$mode} mode is on"];
		}

		$hidden = count(array_filter($commands, function (Command $command)
		{
			return $command->isHidden();
		}));

		if ($hidden === $total)
		{
			return [self::OK, $label, "{$total} hidden, {$mode} mode is off"];
		}

		return [self::FAIL, $label, "{$hidden} of {$total} hidden, although {$mode} mode is off"];
	}

	/**
	 * The console given, or one built and hidden the way cmd.php would, for a caller that has none.
	 */
	protected function console(): Application
	{
		if ($this->console === null)
		{
			$console = new Application('XenForo', CommandHider::xenForoVersion());
			$console->setAutoExit(false);

			$runner = new class extends Runner
			{
				public function register(Application $console): void
				{
					$this->registerCommands($console);
				}
			};
			$runner->register($console);
			CommandHider::apply($console);

			$this->console = $console;
		}

		return $this->console;
	}
}
