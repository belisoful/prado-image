<?php

/**
 * TKonicaMinoltaMakernote class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta\Makernote;

/**
 * TKonicaMinoltaMakernote class.
 *
 * The Konica/Minolta makernote: the header-less form decodes as a standard IFD sharing
 * the Olympus tag group (and its embedded thumbnail tags); the legacy `MLY`, `KC`,
 * `+M+M+M+M`, and `MINOL` signatures are recognized but carry no decodable IFD.
 * {@see getCameraSettings()} expands the packed camera-settings block (tag
 * 0x0001/0x0003, one unsigned long per setting) through
 * {@see TMakernoteTables::MinoltaCameraSettings} — exposure/flash/white-balance modes,
 * sizes, drive modes, and the APEX-derived values.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TKonicaMinoltaMakernote extends TMakernote
{
	/** The standard camera-settings block tag. */
	public const CameraSettingsTag = 0x0001;

	/** The 7Hi camera-settings block tag. */
	public const CameraSettings7HiTag = 0x0003;

	/**
	 * Expands the packed camera-settings block to name => text.
	 * @return array<string, string> The decoded settings.
	 */
	public function getCameraSettings(): array
	{
		$tag = $this->getIfd()?->getTag(self::CameraSettingsTag)
			?? $this->getIfd()?->getTag(self::CameraSettings7HiTag);
		if ($tag === null) {
			return [];
		}
		$values = $tag->getValues();
		// Some models store the block as Undefined bytes: 4-byte big-endian words.  Any
		// other block is read as whole numbers, which one stored as rationals or floats
		// does not hold.  Only as many as the table names are read: what follows them is
		// no setting, and a block as long as the file unpacked whole was a number of
		// eighty bytes and more for each of its words.
		$count = array_key_last(TMakernoteTables::MinoltaCameraSettings) + 1;
		$values = is_string($values)
			? array_values(unpack('N*', substr($values, 0, min($count, intdiv(strlen($values), 4)) * 4)))
			: array_slice($tag->getIntegers(), 0, $count);
		$settings = [];
		foreach ($values as $index => $value) {
			$def = TMakernoteTables::MinoltaCameraSettings[$index] ?? null;
			if ($def === null) {
				continue;
			}
			if (isset($def['lookup'])) {
				$settings[$def['name']] = $def['lookup'][$value] ?? "Unknown ($value)";
			} else {
				$settings[$def['name']] = (string) $value;
			}
		}
		return $settings;
	}
}
