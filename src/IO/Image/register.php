<?php

/**
 * Registers PRADO's streams with php-image.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

use Belisoful\Image\Stream\StreamIO;
use Prado\IO\IResource;
use Prado\IO\Stream\TCachingStream;
use Prado\IO\Stream\TStreamDecorator;
use Prado\IO\TStreamResourceWrapper;

// Tells php-image what PRADO's streams wrap, so that a file read lazily is never written over
// its own source through one of them.  Composer loads this with its autoloader, since the
// picture has to be safe in a script with no application as well.  Only names are given: no
// class of the framework is loaded here.
StreamIO::registerDecorator(TStreamDecorator::class, static fn (TStreamDecorator $stream): mixed => $stream->getStream());
StreamIO::registerDecorator(TCachingStream::class, static fn (TCachingStream $stream): mixed => $stream->getRemote());
StreamIO::registerDecorator(IResource::class, static fn (IResource $stream): mixed => $stream->getResource());
StreamIO::registerDecorator(
	TStreamResourceWrapper::class,
	static fn (TStreamResourceWrapper $wrapper): mixed => stream_context_get_options($wrapper->context)[TStreamResourceWrapper::PROTOCOL]['stream'] ?? null
);
