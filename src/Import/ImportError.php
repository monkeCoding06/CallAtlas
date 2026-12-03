<?php

declare(strict_types=1);

namespace CallAtlas\Import;

/** A source file, download or build step failed; the active dataset stays untouched. */
final class ImportError extends \RuntimeException
{
}
