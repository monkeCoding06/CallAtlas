<?php

declare(strict_types=1);

namespace CallAtlas;

/** No usable lookup database: nothing built yet, a bad pointer, or a file that can't be opened. */
final class DatasetUnavailable extends \RuntimeException
{
}
