<?php

use Belisoful\Image\ImageFile;
use Belisoful\Image\ImageGraphics;
use Belisoful\Image\Limits;
use Belisoful\Image\PNGImage;
use PHPUnit\Framework\TestCase;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\TImageModule;
use Prado\Prado;
use Prado\TApplication;

class TImageModuleTest extends TestCase
{
	private ?TApplication $_before;

	protected function setUp(): void
	{
		$this->_before = Prado::getApplication();
	}

	protected function tearDown(): void
	{
		ImageFile::setLimitsResolver(null);
		Prado::setApplication($this->_before);
	}

	private static function application(): TApplication
	{
		return (new ReflectionClass(TApplication::class))->newInstanceWithoutConstructor();
	}

	public function testEveryPropertyReachesTheLimits(): void
	{
		$module = new TImageModule();
		foreach (['MemoryBudget' => ['32M', 32 << 20], 'MaxFileSize' => ['64M', 64 << 20], 'MaxParts' => ['5000', 5000], 'MaxInflatedSize' => ['2 k', 2048], 'MaxPixels' => [' 70 ', 70], 'MaxDecodedPixels' => [90, 90], 'GraphicsMode' => ['GD', 'GD']] as $name => [$given, $expected]) {
			$module->$name = $given;
			self::assertSame($expected, $module->$name, $name);
			self::assertSame($expected, $module->getLimits()->{'get' . $name}(), $name);
		}
	}

	public function testAnEmptyValueFollowsTheBudget(): void
	{
		$module = new TImageModule();
		$module->setMemoryBudget('64M');
		foreach (['MaxFileSize', 'MaxParts', 'MaxInflatedSize', 'MaxPixels', 'MaxDecodedPixels'] as $name) {
			$followed = $module->$name;
			$module->$name = 7;
			self::assertSame(7, $module->$name);
			$module->$name = '';
			self::assertSame($followed, $module->$name, $name);
		}
		$module->setGraphicsMode('GD');
		$module->setGraphicsMode('');
		self::assertNull($module->getGraphicsMode());
	}

	public function testAValueThatIsNotOneIsRefusedAndTheOneSetIsKept(): void
	{
		$module = new TImageModule();
		$module->setMaxFileSize('3M');
		foreach ([['MaxFileSize', '64MB'], ['MaxFileSize', '-1'], ['MaxFileSize', '9999999999999G'], ['MaxFileSize', '99999999999999999999K'], ['MaxParts', '5K'], ['MaxParts', '1.5'], ['MemoryBudget', '150%'], ['MemoryBudget', 'lots'], ['GraphicsMode', 'Paint']] as [$name, $value]) {
			try {
				$module->$name = $value;
				self::fail("$name took $value");
			} catch (TInvalidDataValueException $e) {
				self::assertStringContainsString("TImageModule.$name does not take '$value'", $e->getMessage());
			}
		}
		self::assertSame(3 << 20, $module->getMaxFileSize());
	}

	public function testTheFrameworksReserveIsLeftOutOfAShare(): void
	{
		$module = new TImageModule();
		self::assertSame(TImageModule::Reserve, $module->getLimits()->getReserve());
		self::assertGreaterThan(ImageFile::BudgetReserve, TImageModule::Reserve);
	}

	public function testEachApplicationHasItsOwnLimits(): void
	{
		[$one, $two, $none] = [self::application(), self::application(), self::application()];
		$default = ImageFile::getMaxParts();
		foreach ([[$one, 111], [$two, 222]] as [$application, $parts]) {
			Prado::setApplication($application);
			$module = new TImageModule();
			$module->setMaxParts($parts);
			$module->init(null);
		}
		Prado::setApplication($one);
		self::assertSame(111, ImageFile::getMaxParts());
		ImageFile::setMaxParts(112);            // an application's own call is its own alone
		PNGImage::setMaxInflatedSize(5);
		ImageGraphics::setMaxPixels(6);
		self::assertSame(112, ImageFile::getMaxParts());
		Prado::setApplication($two);
		self::assertSame(222, ImageFile::getMaxParts());
		self::assertNotSame(5, PNGImage::getMaxInflatedSize());
		self::assertNotSame(6, ImageGraphics::getMaxPixels());
		self::assertSame(112, TImageModule::getApplicationLimits($one)?->getMaxParts());
		foreach ([$none, null] as $application) {
			Prado::setApplication($application);
			self::assertNull(TImageModule::getApplicationLimits());
			self::assertSame($default, ImageFile::getMaxParts());
		}
	}

	public function testTheResolverOfAHostIsAskedFirst(): void
	{
		$host = new Limits();
		$host->setMaxParts(5);
		$answers = true;
		ImageFile::setLimitsResolver(function () use (&$answers, $host): ?Limits {
			return $answers ? $host : null;
		});
		foreach ([111, 222] as $parts) {
			Prado::setApplication(self::application());
			$module = new TImageModule();
			$module->setMaxParts($parts);
			$module->init(null);
			$resolver ??= ImageFile::getLimitsResolver();
			self::assertSame($resolver, ImageFile::getLimitsResolver(), 'one asks for every module');
			$answers = true;
			self::assertSame(5, ImageFile::getMaxParts());
			$answers = false;
			self::assertSame($parts, ImageFile::getMaxParts());
		}
	}

	public function testACopyHasLimitsOfItsOwn(): void
	{
		$module = new TImageModule();
		self::assertNotSame((clone $module)->getLimits(), $module->getLimits());
		$module->setMaxParts(111);
		$copy = clone $module;
		self::assertSame([111, TImageModule::Reserve], [$copy->getMaxParts(), $copy->getLimits()->getReserve()]);
		$copy->setMaxParts(222);
		self::assertSame(111, $module->getMaxParts());
	}

	public function testAnApplicationThatIsGoneIsNotHeld(): void
	{
		Prado::setApplication($application = self::application());
		(new TImageModule())->init(null);
		$held = WeakReference::create($application);
		Prado::setApplication(null);
		unset($application);
		self::assertNull($held->get());
	}

	public function testASubclassNamesItsOwnLimits(): void
	{
		$module = new class () extends TImageModule {
			public const Reserve = 1;
			public const LimitsClass = TImageModuleTestLimits::class;
		};
		self::assertInstanceOf(TImageModuleTestLimits::class, $module->getLimits());
		self::assertSame(1, $module->getLimits()->getReserve());
	}
}

class TImageModuleTestLimits extends Limits
{
}
