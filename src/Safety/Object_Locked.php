<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A write or undo refused before anything was changed because another WPMCP
 * request held the object's mutation lock past the wait (Object_Lock). A
 * Post_Write_Refused, so the tools report it with its own code
 * (object_lock_timeout) exactly as they report an edit lock.
 */
final class Object_Locked extends Post_Write_Refused
{
}
