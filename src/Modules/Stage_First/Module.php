<?php

declare(strict_types=1);

namespace WPMCP\Modules\Stage_First;

use WPMCP\Api\V1\Attribute\Module as Module_Declaration;
use WPMCP\Api\V1\Value\Tier;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Stage-first editing (wpmcp-pro#238, #840): module declaration only. It
 * declares the switch (Opt_In); WPMCP\Tools\Content\Stage_First reads it and
 * the Elementor write paths refuse a published page while it is on. A second
 * switch (Opt_In_Posts, wordpress-mcp#1907) covers every write to a published
 * post or page. Both are off by default (owner decision 2026-12-16).
 */
#[Module_Declaration(
    id: 'stage-first',
    order: 9000,
    tier: Tier::Free,
)]
final class Module
{
}
