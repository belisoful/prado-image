<?php

use Prado\Exceptions\TException;

/**
 * The framework formats a message a file defines as an ICU MessageFormat pattern, where a
 * single quote before a brace turns the placeholder into literal text: `'{0}'` prints
 * `{0}` and the argument is lost.  Every message of the extension is rendered here with
 * its arguments, so one written that way is caught.
 */
class TErrorMessagesTest extends PHPUnit\Framework\TestCase
{
	/** @return array<string, string> The messages of the extension, by error code. */
	private function messages(): array
	{
		$messages = [];
		foreach (file(__DIR__ . '/../../../../config/errorMessages.txt', FILE_IGNORE_NEW_LINES) as $line) {
			if (preg_match('/^(\w+)\s*=\s*(.+)$/', $line, $match) === 1) {
				$messages[$match[1]] = $match[2];
			}
		}
		return $messages;
	}

	public function testEveryMessageShowsTheArgumentsItIsGiven()
	{
		$messages = $this->messages();
		self::assertGreaterThan(5, count($messages));

		foreach ($messages as $code => $pattern) {
			preg_match_all('/\{(\d)\}/', $pattern, $found);
			$arguments = [];
			foreach (array_unique($found[1]) as $index) {
				$arguments[(int) $index] = "<argument $index>";
			}
			ksort($arguments);

			$message = (new TException($code, ...$arguments))->getMessage();
			self::assertDoesNotMatchRegularExpression('/\{\d\}/', $message, "$code leaves a placeholder unfilled");
			foreach ($arguments as $argument) {
				self::assertStringContainsString($argument, $message, "$code drops an argument");
			}
		}
	}

	public function testAQuotedArgumentKeepsItsQuotes()
	{
		self::assertSame("TImageModule.MaxParts does not take '5K'. No.", (new TException('imagemodule_property_invalid', 'MaxParts', '5K', 'No.'))->getMessage());
	}
}
