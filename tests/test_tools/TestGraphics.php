<?php

/**
 * What the tests ask of the graphics libraries, which are suggested and not required.
 *
 * A test that draws a fixture with GD is skipped where it makes the call, by the stand-ins
 * below.  A test that reaches the library's own raster path without drawing anything first
 * says so itself, with one of these, and is skipped where neither library is loaded
 * instead of ending in the library's refusal.
 */
class TestGraphics
{
	/** Skips the running test unless GD or ImageMagick is loaded. */
	public static function requireLibrary(): void
	{
		if (!\Prado\IO\Image\TImageGraphics::hasGd() && !\Prado\IO\Image\TImageGraphics::hasImagick()) {
			\PHPUnit\Framework\Assert::markTestSkipped('No graphics library is loaded.');
		}
	}

	/** Skips the running test unless GD is loaded. */
	public static function requireGd(): void
	{
		if (!\Prado\IO\Image\TImageGraphics::hasGd()) {
			\PHPUnit\Framework\Assert::markTestSkipped('ext-gd is not loaded.');
		}
	}
}

/**
 * Stand-ins for the GD functions the tests call, for an installation without ext-gd.
 *
 * The extension is suggested, not required, and the tests draw their raster fixtures with
 * it.  Without it each of those calls is an undefined function, and a test that makes one
 * ends in an error.  With these the same call marks the test as skipped, at the point
 * where it turns out to need GD, so the tests that never draw a picture still run.
 *
 * Nothing here is defined where the functions exist.
 */
if (!function_exists('imagecreatetruecolor')) {
	/**
	 * Marks the running test as skipped.  A fixture is often drawn into an output buffer
	 * the test opened for it, so those are closed first, down to the one the test runner
	 * itself holds: a buffer left open would have the test reported as risky instead.
	 */
	function skipForWantOfGd(): never
	{
		while (ob_get_level() > 1) {
			ob_end_clean();
		}
		\PHPUnit\Framework\Assert::markTestSkipped('ext-gd is not loaded.');
	}

	function imagecolorallocate(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagecolorat(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagecolorset(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagecolorsforindex(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagecolortransparent(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagecreate(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagecreatefromstring(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagecreatetruecolor(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagedestroy(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagefilledrectangle(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagegif(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagejpeg(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagepng(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagesetpixel(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagesx(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagesy(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}

	function imagewebp(mixed ...$arguments): never
	{
		skipForWantOfGd();
	}
}
