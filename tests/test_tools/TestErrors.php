<?php

/**
 * Runs a test the way an application whose error handler throws runs the library: every
 * warning, notice and deprecation that was not silenced with `@` becomes an exception.
 *
 * Such a handler asks `error_reporting()` whether a message was silenced, as PHP documents.
 * PHPUnit 10.5 lowers `error_reporting()` to the fatal levels for as long as a test runs (it
 * collects the other messages itself), so inside a test that question answers "silenced"
 * for every warning, and a handler that asks it throws for none: the test passed whatever
 * the library raised.  {@see throwOnWarnings()} raises the level to `E_ALL` with the handler
 * and {@see restore()} puts both back, so the handler tells what `@` silenced from what it
 * did not as it would outside a test.  The two nest.
 */
class TestErrors
{
	/** @var int[] The error levels in force before each handler still installed. */
	private static array $levels = [];

	/** Installs the throwing handler and raises the error level to `E_ALL`. */
	public static function throwOnWarnings(): void
	{
		self::$levels[] = error_reporting(E_ALL);
		set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
			if ((error_reporting() & $level) === 0) {
				return false;   // silenced with @, which such a handler is documented to respect
			}
			throw new \ErrorException($message, 0, $level, $file, $line);
		});
	}

	/** Removes the handler {@see throwOnWarnings()} installed and puts its error level back. */
	public static function restore(): void
	{
		restore_error_handler();
		error_reporting(array_pop(self::$levels) ?? E_ALL);
	}

	/**
	 * Runs a callable with the throwing handler installed.
	 * @param callable(): mixed $test The test.
	 * @return mixed What the callable answers.
	 */
	public static function during(callable $test): mixed
	{
		self::throwOnWarnings();
		try {
			return $test();
		} finally {
			self::restore();
		}
	}
}
