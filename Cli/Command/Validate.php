<?php namespace Hampel\HideDevCommands\Cli\Command;

use Hampel\HideDevCommands\Check\HealthCheck;
use Hampel\HideDevCommands\Cli\CapturesConsole;
use Hampel\HideDevCommands\Cli\RendersReport;
use Hampel\HideDevCommands\CommandHider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Whether the hiding still works on this XenForo. It depends on internals no XenForo release
 * promises to keep - commands registered before the app starts, Symfony calling setApplication()
 * from add(), the app_cli_start_end event, and core keeping its commands in the namespaces this
 * matches - so this is the command to run after every XenForo upgrade.
 *
 * It also checks the commands config.php lists are hidden, and that every entry matches one.
 *
 * The checks are Check\HealthCheck's, which the Admin API add-on also runs; this command passes them
 * the console captured from this run.
 *
 * It sends nothing and writes nothing, so --unattended is accepted, for the command line a monitor
 * runs against every add-on, and changes nothing.
 *
 * Exit code: 1 if any check failed, 0 otherwise - a warning does not fail. --strict makes a warning
 * exit 2 and changes nothing else.
 */
class Validate extends Command
{
	use CapturesConsole;
	use RendersReport;

	/**
	 * @return void
	 */
	protected function configure()
	{
		$this
			->setName('hide-dev-commands:validate')
			->setDescription('Check that development commands are hidden and blocked when their mode is off')
			->addOption('unattended', null, InputOption::VALUE_NONE,
				'Accepted for a monitor\'s command line; this command sends nothing, so it changes nothing')
			->addOption('strict', null, InputOption::VALUE_NONE,
				'Exit 2 when there are warnings and no failures, instead of 0');
	}

	protected function errorLogPrefix(): string
	{
		return 'HideDevCommands: ';
	}

	protected function execute(InputInterface $input, OutputInterface $output)
	{
		$this->report = $output;
		$console = CommandHider::console();
		$checks = new HealthCheck(\XF::app(), $console);

		$this->checkSection('Mechanism');
		$this->rows('console captured', [$checks, 'capture']);
		$this->rows('listener ran', [$checks, 'listener']);

		// without the captured console the checks would build one of their own, which is right for
		// the Admin API and wrong here: this command is about the run in progress
		$this->checkSection('Commands');
		$this->rowsOrSkip($console, 'families', [$checks, 'families']);

		$this->checkSection('Blocking');
		$this->rowsOrSkip($console, 'blocked', [$checks, 'blocked']);
		$this->rowsOrSkip($console, 'xf-dev:info', [$checks, 'refusesByName']);

		$this->checkSection('Configured');
		$this->rowsOrSkip($console, 'hide list', [$checks, 'hideList']);

		$this->report->writeln('');

		return $this->checkExitCode((bool) $input->getOption('strict'));
	}

	private function rowsOrSkip(?Application $console, string $label, callable $check): void
	{
		if ($console === null)
		{
			$this->checkSkip($label, 'no console application to inspect');

			return;
		}

		$this->rows($label, $check);
	}

	/**
	 * Renders what one check returned, each row through the marker its outcome names. A check that
	 * throws is logged and printed as a failure under the label given here, by probe().
	 */
	private function rows(string $label, callable $check): void
	{
		$rows = $this->probe($label, $check);

		foreach (is_array($rows) ? $rows : [] AS $row)
		{
			$row = is_array($row) ? array_values($row) : [];
			$outcome = $row[0] ?? null;
			$rowLabel = $row[1] ?? null;
			$detail = $row[2] ?? null;
			if (count($row) !== 3 || !is_string($outcome) || !is_string($rowLabel) || !is_string($detail))
			{
				$this->checkFail($label, 'returned a row that is not three strings: outcome, label, detail');

				continue;
			}

			switch ($outcome)
			{
				case HealthCheck::OK: $this->checkOk($rowLabel, $detail); break;
				case HealthCheck::WARN: $this->checkWarn($rowLabel, $detail); break;
				case HealthCheck::FAIL: $this->checkFail($rowLabel, $detail); break;
				default: $this->checkSkip($rowLabel, $detail);
			}
		}
	}
}
