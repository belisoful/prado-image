<?php

/**
 * TBMFFFileBox class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\BMFF;

/**
 * TBMFFFileBox class.
 *
 * A box of an ISO base media *file* — an MP4, a QuickTime movie, a HEIF or an AVIF — which
 * is {@see TBMFFBox}'s grammar plus the one thing the grammar cannot know: which types hold
 * children.  The lists here are what the format defines, not a guess; they were checked
 * against files written by ffmpeg and libheif.
 *
 * `meta` is the trap the whole format hinges on.  It is a **FullBox**, so four bytes of
 * version and flags sit between its header and its first child; a walker that treats it as
 * a plain container reads those bytes as a box length and desynchronizes everything after
 * it.  {@see FullBoxContainers} is what stops that.  QuickTime writes the same box with
 * nothing before its children, which is how Apple's keyed metadata lies in a movie; the two
 * are told apart by where the handler box, which either form begins with, is found.
 *
 * `ilst` is listed but the metadata keys inside it (`\xA9nam`, `covr`, `trkn`, …) are not:
 * their four-character codes are open-ended, so a key box stays opaque and its `data` boxes
 * are read from its payload on demand.
 *
 * `iinf` is deliberately **not** listed.  It is a FullBox container too, but the count
 * between its flags and its children is two bytes in version 0 and four in version 1, so
 * its prefix is not a constant — {@see \Prado\IO\Image\TBMFF} reads its entries itself.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TBMFFFileBox extends TBMFFBox
{
	/** The box types whose payload is a sequence of child boxes. */
	public const ContainerTypes = [
		'moov', 'trak', 'edts', 'mdia', 'minf', 'dinf', 'stbl', 'udta',
		'mvex', 'moof', 'traf', 'mfra', 'meta', 'iprp', 'ipco', 'grpl',
		'sinf', 'schi', 'ipro', 'paen', 'strk', 'ilst', 'iref',
		'trgr', 'tapt', 'gmhd', 'clip', 'matt', 'rmra', 'rmda',
	];

	/** The container types that are FullBoxes, and the bytes of version and flags they carry. */
	public const FullBoxContainers = ['meta' => 4, 'iref' => 4];

	/** The box a `meta` box begins with, in either of the two forms it is written in. */
	public const HandlerBox = 'hdlr';

	/**
	 * Returns how many bytes of version and flags precede the children of one container as
	 * it lies in the data: none for a `meta` box written the QuickTime way, whose first
	 * child, the handler, begins where its payload does.
	 * @param string $type The four-character type.
	 * @param string $bytes The data the box lies in.
	 * @param int $at Where the payload of the box begins.
	 * @param int $end Where the box ends.
	 * @return int The prefix length.
	 */
	protected static function fullBoxHeaderLengthIn(string $type, string $bytes, int $at, int $end): int
	{
		if ($type === 'meta' && $end - $at >= 8 && substr($bytes, $at + 4, 4) === self::HandlerBox) {
			return 0;
		}
		return parent::fullBoxHeaderLengthIn($type, $bytes, $at, $end);
	}
}
