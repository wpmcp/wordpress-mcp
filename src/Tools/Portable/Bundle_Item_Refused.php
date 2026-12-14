<?php

namespace WPMCP\Tools\Portable;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One bundle item a store refused; the import reports it and moves on.
 *
 * @api pro
 */
class Bundle_Item_Refused extends \RuntimeException
{
    /**
     * @param array<string, mixed> $data merged into the item's skipped entry (a code, what it requires)
     *
     * @api pro
     */
    public function __construct(string $message, private readonly array $data = [])
    {
        parent::__construct($message);
    }

    /**
     * @return array<string, mixed>
     *
     * @api pro
     */
    public function data(): array
    {
        return $this->data;
    }
}
