<?php

/**
 * TRIFFTags class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

/**
 * TRIFFTags class.
 *
 * What a scrub makes of the tags of a RIFF list of tags: the `INFO` list the RIFF
 * specification defines, which an AVI and a WAVE file both carry, and the `exif` list of an
 * Exif audio file, whose fields a camera writes into a movie as well.  Each tag is one of
 * three things: removed by the {@see TPrivacyCategory} it identifies someone under, kept
 * because it describes the picture or the sound, or of no known purpose.  A kept tag is
 * held to its definition: the ones whose definition is a number or a measurement keep only
 * text of that form, since a field that takes anything is a field anything can be written
 * in.  The INFO tags whose definition is text of any form (the cropping, lightness and
 * sharpness of the digitizer, "the format of this information depends on hardware used")
 * are free text, and go with the descriptions.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.loc.gov/preservation/digital/formats/fdd/fdd000025.shtml
 */
class TRIFFTags
{
	/**
	 * The INFO tags each {@see TPrivacyCategory} removes.  Only identifying fields are
	 * listed, and the ones that hold text of any form: what the file says about the picture
	 * in a form of its own (dimensions, resolution, language, palette) is kept.
	 */
	public const PrivacyInfoTags = [
		TPrivacyCategory::Location => ['IARL'],   // where the original is archived
		TPrivacyCategory::Author => [
			'IART', 'ICOP', 'IENG', 'ITCH', 'ISRC', 'IPRD',
			'ICMS',   // who commissioned it
		],
		TPrivacyCategory::Description => [
			'INAM', 'ICMT', 'IKEY', 'ISBJ', 'IGNR',
			'IMED', 'ISRF',   // the medium and the form of the original
			'ICRP', 'ILGT', 'ISHP',   // the cropping, lightness and sharpness, as text of any form
		],
		TPrivacyCategory::Timestamp => ['ICRD', TRIFFChunkType::DigitizationTime, 'ISMP'],
		TPrivacyCategory::Software => ['ISFT'],
	];

	/**
	 * @var array<string, string> The INFO tags that describe the picture and stay through a
	 *   scrub, each with the form its text takes, the trailing NUL of the stored string
	 *   removed: the size of the original (numbers and units), the resolution of the
	 *   digitizer and the number of colors asked of it (numbers), and the language (names or
	 *   codes of languages).  Text of any other form in one is not what the tag is.
	 */
	public const KeptInfoTags = [
		'IDIM' => '/\A(?=[^\0]{1,64}\z) *+[0-9]++(?:\.[0-9]++|(?:,[0-9]++)++(?:\.[0-9]++)?+)?+(?:[ ,]*+(?:[0-9]++(?:\.[0-9]++|(?:,[0-9]++)++(?:\.[0-9]++)?+)?+|["\'*\/]|(?:inches|inch|in|cm|mm|ft|pixels|px|pt|high|h|wide|w|by|x)(?![A-Za-z])\.?+))*+ *+\z/i',
		'IDPI' => '/\A *[0-9]{1,6}(?: *[xX] *[0-9]{1,6})?(?: *(?:dpi|DPI))? *\z/',
		'ILNG' => '/\A(?=[^\0]{2,64}\z)[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*(?: *[,;] *[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)*\z/',
		'IPLT' => '/\A *[0-9]{1,6} *\z/',
	];

	/**
	 * The fields of a `LIST exif` list each {@see TPrivacyCategory} removes: the Exif
	 * fields a camera writes into a movie or a sound, each a chunk named for its field.
	 */
	public const PrivacyExifTags = [
		TPrivacyCategory::Description => ['erel', 'eucm'],   // the related image file, the user comment
		TPrivacyCategory::CameraModel => ['ecor', 'emdl'],   // the maker, the model
		TPrivacyCategory::Timestamp => ['etim'],
		TPrivacyCategory::MakerNote => ['emnt'],
	];

	/**
	 * @var array<string, string> The fields of a `LIST exif` list that stay through a
	 *   scrub, with their form: the version of Exif, four digits.  What follows them is no
	 *   part of the version.
	 */
	public const KeptExifTags = ['ever' => '/\A[0-9]{4}/'];

	/**
	 * @var array<string, array{0: array<int, string[]>, 1: array<string, string>}> The lists
	 *   of tags a scrub goes through, by list type: what each category removes of it, and
	 *   what is kept, with its form.  A tag in neither is of unknown purpose.
	 */
	public const TagLists = [
		TRIFFChunkType::InfoList => [self::PrivacyInfoTags, self::KeptInfoTags],
		TRIFFChunkType::ExifList => [self::PrivacyExifTags, self::KeptExifTags],
	];

	/** @var string What the tags of a list of tags that hold other than they are defined to are called where they are reported, after the list type. */
	public const HeldName = 'tags holding other than they are defined to';

	/**
	 * Says what a tag of a list of tags is to a scrub.
	 * @param string $listType The list type: `INFO` or `exif`.
	 * @param int|string $id The tag's four-character id.
	 * @return int 0 for a tag that is kept, the {@see TPrivacyCategory} flag that removes
	 *   it, or {@see TPrivacyCategory::UnknownBlock} for one in neither list.
	 */
	public static function category(string $listType, int|string $id): int
	{
		[$private, $kept] = self::TagLists[$listType];
		foreach ($private as $category => $ids) {
			if (in_array((string) $id, $ids, true)) {
				return $category;
			}
		}
		return isset($kept[(string) $id]) ? 0 : TPrivacyCategory::UnknownBlock;
	}

	/**
	 * Says how much of a kept tag is what the tag is defined to hold.  Its text, the NULs
	 * that end it removed, is to have the form of {@see KeptInfoTags} or
	 * {@see KeptExifTags}.  Where it has, nothing is past it; where it begins with that
	 * form and goes on, as a version followed by more does, what goes on is past it; and
	 * where it does not begin with it, none of it is the tag.
	 * @param string $listType The list type: `INFO` or `exif`.
	 * @param TImageChunk $tag The tag.
	 * @return ?int Null for a tag that holds what it is defined to, or one that is not kept;
	 *   otherwise how many of its bytes are the tag: zero where none are.
	 */
	public static function heldLength(string $listType, TImageChunk $tag): ?int
	{
		$form = self::TagLists[$listType][1][$tag->getType()] ?? null;
		if ($form === null) {
			return null;
		}
		$text = rtrim($tag->getData(), "\0");
		if (preg_match($form, $text, $found) !== 1) {
			return 0;
		}
		return $found[0] === $text ? null : strlen($found[0]);
	}
}
