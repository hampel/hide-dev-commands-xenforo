<?php namespace Hampel\HideDevCommands;

use Symfony\Component\Console\Input\ArgvInput;

class Listener
{
	/**
	 * By the time this fires every command is registered and none has run, so it is the one point
	 * at which a listener can change what `list` shows and what a named command does. The console
	 * application is not passed to the event; this add-on's own commands captured it during
	 * registration. The command name is read from argv the way XF\Cli\Runner reads it.
	 */
	public static function appCliStartEnd(\XF\Cli\App $app): void
	{
		CommandHider::apply(null, (new ArgvInput())->getFirstArgument());
	}

	/**
	 * Tells the Admin API add-on which of this add-on's settings are secrets, so it can show the
	 * rest. None is: the add-on has no options, and its one config.php key lists command names.
	 * The key is still claimed, because claiming it is what lets the Admin API show it. Core's
	 * `development` and `designer` keys, which it also reads, are XenForo's to declare.
	 *
	 * The event exists only where that add-on is installed; elsewhere this is never called.
	 *
	 * @param array<string, array<string, mixed>> $declarations
	 */
	public static function adminApiRedaction(array &$declarations): void
	{
		$declarations['Hampel/HideDevCommands'] = [
			'config' => [CommandHider::CONFIG_KEY => []],
		];
	}

	/**
	 * Tells the Admin API add-on which of hide-dev-commands:validate's checks it may run over HTTP.
	 * A web request has no console, so Check\HealthCheck builds one the way cmd.php does: families,
	 * blocked and the hide list mean the same there. The capture and the listener exist only in a
	 * cmd.php run, and xf-dev:info runs a command, so those three are declared and not run.
	 *
	 * The event exists only where that add-on is installed; elsewhere this is never called.
	 *
	 * @param array<string, array<string, mixed>> $validators
	 */
	public static function adminApiValidate(array &$validators): void
	{
		$validators['Hampel/HideDevCommands'] = [
			'class' => Check\HealthCheck::class,
			'checks' => [
				'capture' => ['label' => 'Console captured in cmd.php', 'method' => 'capture'],
				'listener' => ['label' => 'CLI start listener ran', 'method' => 'listener'],
				'families' => ['label' => 'Command families hidden by mode', 'method' => 'families', 'api' => true],
				'blocked' => ['label' => 'Hidden commands refuse to run', 'method' => 'blocked', 'api' => true],
				'refuses_by_name' => ['label' => 'xf-dev:info refuses by name', 'method' => 'refusesByName'],
				'hide_list' => ['label' => 'config.php hide list', 'method' => 'hideList', 'api' => true],
			],
		];
	}
}
