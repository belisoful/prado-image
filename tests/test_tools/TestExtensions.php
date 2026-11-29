<?php

/**
 * What the tests ask of the extensions that are suggested and not required, beside the
 * graphics libraries {@see TestGraphics} answers for.
 *
 * The library degrades without them: a read gives no text or no chunk, and a write that
 * needs one is refused.  A test of what the extension itself does -- text converted from
 * another character set, a chunk inflated -- says so with one of these, and is skipped
 * where the extension is missing instead of failing on the degraded answer.
 */
class TestExtensions
{
	/** Skips the running test unless the iconv functions are there. */
	public static function requireIconv(): void
	{
		if (!function_exists('iconv')) {
			\PHPUnit\Framework\Assert::markTestSkipped('ext-iconv is not loaded.');
		}
	}

	/** Skips the running test unless the zlib functions are there. */
	public static function requireZlib(): void
	{
		if (!function_exists('gzcompress') || !function_exists('gzuncompress')) {
			\PHPUnit\Framework\Assert::markTestSkipped('ext-zlib is not loaded.');
		}
	}
}
