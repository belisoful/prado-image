<?php

/**
 * Minimal, valid bytes for the containers whose fixtures more than one test needs.
 *
 * A test about one format's own layout still builds its own bytes, because there the layout
 * is the point.  These are for the tests that need *a file of this format* rather than a file
 * of a particular shape: the carrier matrix and the privacy scrub.
 *
 * The structures are spelled out as format literals rather than as the constants of the
 * classes under test, so a fixture cannot agree with a typo in one of those constants.
 */
class ContainerFixtures
{
	/** A RIFF chunk, padded to an even length as the format requires. */
	public static function chunk(string $id, string $payload): string
	{
		return $id . pack('V', strlen($payload)) . $payload . ((strlen($payload) & 1) ? "\0" : '');
	}

	/** An ISO base media box. */
	public static function box(string $type, string $payload = ''): string
	{
		return pack('N', 8 + strlen($payload)) . $type . $payload;
	}

	/** A FullBox: a box whose payload opens with a version byte and three flag bytes. */
	public static function fullBox(string $type, string $payload, int $version = 0): string
	{
		return self::box($type, chr($version) . "\x00\x00\x00" . $payload);
	}

	/**
	 * A minimal AVI: the header list, any extra chunks, the media list, then the index --
	 * one entry naming the frame, at an offset measured from neither the media list nor
	 * the file, so that nothing shows the media may be moved.
	 * @param string[] $extra
	 */
	public static function avi(string ...$extra): string
	{
		$body = 'AVI '
			. self::chunk('LIST', 'hdrl' . self::chunk(
				'avih',
				pack('VVVVVVVVVVVVVV', 40000, 0, 0, 0x10, 12, 0, 1, 0, 320, 240, 0, 0, 0, 0),
			))
			. implode('', $extra)
			. self::chunk('LIST', 'movi' . self::chunk('00dc', str_repeat("\x11", 64)))
			. self::chunk('idx1', '00dc' . str_repeat("\x22", 12));
		return 'RIFF' . pack('V', strlen($body)) . $body;
	}

	/**
	 * A minimal WAVE file of sixteen-bit sound: the format, any extra chunks, then the sound.
	 * @param string[] $extra
	 */
	public static function wave(string ...$extra): string
	{
		$body = 'WAVE'
			. self::chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16))
			. implode('', $extra)
			. self::chunk('data', str_repeat("\x11", 32));
		return 'RIFF' . pack('V', strlen($body)) . $body;
	}

	/**
	 * A HEIF still shaped the way libheif writes one: a picture item whose bytes sit in a
	 * trailing `mdat` addressed by the `iloc` **base** offset, and an `iprp` property tree
	 * for an ICC profile to land in.
	 */
	public static function heif(): string
	{
		$data = 'picture bytes';
		$iprp = self::box(
			'iprp',
			self::box('ipco', self::fullBox('ispe', pack('NN', 6, 4)))
				. self::box('ipma', "\x00\x00\x00\x00" . pack('N', 1) . pack('n', 1) . chr(1) . chr(1)),
		);
		$ftyp = self::box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
		$meta = fn (int $base): string => self::fullBox(
			'meta',
			self::box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
				. self::fullBox('iinf', pack('n', 1)
					. self::fullBox('infe', pack('n', 1) . pack('n', 0) . 'hvc1' . "image\0", 2))
				. self::fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1) . pack('n', 1) . pack('n', 0)
					. pack('N', $base) . pack('n', 1) . pack('N', 0) . pack('N', strlen($data)))
				. self::fullBox('pitm', pack('n', 1))
				. $iprp,
		);
		return $ftyp . $meta(strlen($ftyp) + strlen($meta(0)) + 8) . self::box('mdat', $data);
	}

	/**
	 * An MP4 movie with the media ahead of `moov`, which is the ordering that lets `moov`
	 * grow: nothing addressed by an offset follows it.
	 * @param string[] $userData
	 */
	public static function movie(string ...$userData): string
	{
		return self::box('ftyp', 'isom' . pack('N', 0) . 'isommp41')
			. self::box('mdat', str_repeat("\x11", 32))
			. self::box('moov', self::box('mvhd', str_repeat("\0", 100))
				. ($userData ? self::box('udta', implode('', $userData)) : ''));
	}

	/** The description of a track's samples: its format, the fields every description has, and whatever follows them. */
	public static function sampleEntry(string $format, string $more = ''): string
	{
		return self::box($format, str_repeat("\0", 6) . pack('n', 1) . $more);
	}

	/**
	 * The tables that say where a track's samples lie: a run for each chunk, the size of
	 * every sample, and where each chunk begins.
	 * @param array<int, int[]> $chunks The sizes of the samples of each chunk, by the offset of the chunk in the file.
	 */
	public static function sampleTables(array $chunks): string
	{
		$runs = '';
		$sizes = '';
		$offsets = '';
		foreach ($chunks as $offset => $samples) {
			$runs .= pack('NNN', strlen($offsets) / 4 + 1, count($samples), 1);
			$sizes .= implode('', array_map(static fn (int $size): string => pack('N', $size), $samples));
			$offsets .= pack('N', $offset);
		}
		return self::fullBox('stsc', pack('N', count($chunks)) . $runs)
			. self::fullBox('stsz', pack('NN', 0, strlen($sizes) / 4) . $sizes)
			. self::fullBox('stco', pack('N', count($chunks)) . $offsets);
	}

	/**
	 * A track of a movie, with no more boxes than say what it is and where its samples
	 * lie: a header that states its id, any boxes of its own, and its media -- a handler,
	 * a data reference where one is given, the description of its samples and the tables
	 * that say where they lie.
	 * @param int $id
	 * @param string $handler
	 * @param string $description
	 * @param string $tables
	 * @param string $more
	 * @param ?string $reference The entry of its data reference, flags first: `"\0\0\0\1"` says the media is in this file. Null for a track with no data reference.
	 * @param int $version The version of its header: in version 1 the two times ahead of the id are of eight bytes each.
	 */
	public static function track(int $id, string $handler, string $description, string $tables = '', string $more = '', ?string $reference = null, int $version = 0): string
	{
		$references = $reference === null ? '' : self::box('dinf', self::fullBox('dref', pack('N', 1) . self::box('url ', $reference)));
		return self::box('trak', self::fullBox('tkhd', str_repeat("\0", $version === 1 ? 16 : 8) . pack('N', $id) . str_repeat("\0", $version === 1 ? 72 : 68), $version) . $more
			. self::box('mdia', self::fullBox('hdlr', str_repeat("\0", 4) . $handler . str_repeat("\0", 13))
				. self::box('minf', $references . self::box('stbl', self::fullBox('stsd', pack('N', 1) . $description) . $tables))));
	}

	/**
	 * A movie of tracks with the media ahead of the movie box.  The samples of each track
	 * are one chunk of the media data, in the order of the tracks, and the id of a track
	 * is its place counted from one.
	 * @param array<int, array{0: string, 1: string, 2: string[], 3?: string, 4?: string}> $tracks
	 *   For each track: its handler, the description of its samples, the samples, any
	 *   further boxes of the track, and the entry of its data reference where it has one.
	 * @param string[] $after
	 */
	public static function movieOfTracks(array $tracks, string ...$after): string
	{
		$ftyp = self::box('ftyp', 'isom' . pack('N', 0) . 'isommp41');
		$media = '';
		$traks = '';
		foreach (array_values($tracks) as $index => $track) {
			$tables = self::sampleTables([strlen($ftyp) + 8 + strlen($media) => array_map('strlen', $track[2])]);
			$traks .= self::track($index + 1, $track[0], $track[1], $tables, $track[3] ?? '', $track[4] ?? null);
			$media .= implode('', $track[2]);
		}
		return $ftyp . self::box('mdat', $media) . self::box('moov', self::fullBox('mvhd', str_repeat("\0", 96)) . $traks) . implode('', $after);
	}

	/** A QuickTime user-data text atom: a length, a language, then the text. */
	public static function userDataAtom(string $type, string $text): string
	{
		return self::box($type, pack('n', strlen($text)) . pack('n', 0) . $text);
	}

	/**
	 * A JPEG XL container: the signature and file-type boxes, any extra boxes, then a real
	 * `cjxl` codestream whose size header states 64x48.
	 * @param string[] $extra
	 */
	public static function jxl(string ...$extra): string
	{
		return "\x00\x00\x00\x0CJXL \x0D\x0A\x87\x0A"
			. self::box('ftyp', 'jxl ' . pack('N', 0) . 'jxl ')
			. implode('', $extra)
			. self::box('jxlc', (string) hex2bin('ff0acb060013880200f000b5'));
	}

	/**
	 * A little-endian TIFF laid out from named parts, in the order given after the header,
	 * the first part being the first directory.  A directory is `['ifd', fields, next]`,
	 * each field `[tag, type, value]`: the value is its bytes, or `['@', name, ...]` for
	 * the places of other parts, four bytes each; a value of more than four bytes follows
	 * its directory.  `next` names the directory the chain goes on to, where there is one.
	 * Raw bytes are `['raw', bytes]`.  Every part begins on an even offset, and
	 * the last ends where it ends.
	 * @param array<string, array> $parts
	 */
	public static function tiff(array $parts): string
	{
		$sizes = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 6 => 1, 7 => 1, 8 => 2, 9 => 4, 10 => 8, 11 => 4, 12 => 8, 13 => 4];
		$length = static fn (array|string $value): int => is_array($value) ? 4 * (count($value) - 1) : strlen($value);
		$places = [];
		$at = 8;
		foreach ($parts as $name => $part) {
			$places[$name] = $at;
			if ($part[0] === 'raw') {
				$at += strlen($part[1]);
			} else {
				$at += 6 + 12 * count($part[1]);
				foreach ($part[1] as [, , $value]) {
					$at += $length($value) > 4 ? $length($value) + ($length($value) & 1) : 0;
				}
			}
			$at += $at & 1;
		}
		$bytes = "II*\0" . pack('V', $places[array_key_first($parts)]);
		foreach ($parts as $name => $part) {
			$out = $part[1];
			if ($part[0] === 'ifd') {
				$out = pack('v', count($part[1]));
				$values = '';
				$valueAt = $places[$name] + 6 + 12 * count($part[1]);
				foreach ($part[1] as [$tag, $type, $value]) {
					$data = is_array($value) ? implode('', array_map(static fn (string $to): string => pack('V', $places[$to]), array_slice($value, 1))) : $value;
					$out .= pack('vvV', $tag, $type, intdiv(strlen($data), $sizes[$type]));
					if (strlen($data) > 4) {
						$out .= pack('V', $valueAt + strlen($values));
						$values .= $data . (strlen($data) & 1 ? "\0" : '');
					} else {
						$out .= str_pad($data, 4, "\0");
					}
				}
				$out .= pack('V', isset($part[2]) ? $places[$part[2]] : 0) . $values;
			}
			$bytes .= $out . (strlen($out) & 1 && $name !== array_key_last($parts) ? "\0" : '');
		}
		return $bytes;
	}
}
