<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/** What a statement reaches cannot be told. The message says why, and what helps. */
final class Unclear_Sql extends \RuntimeException
{
}
